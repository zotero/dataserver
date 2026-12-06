<?php

/**
 * One row per library/model on the library shard. Demand, coverage and cache selection move
 * with the results, so renewal and purge can agree in one shard transaction.
 *
 * Initial desktop feed -> clientLastDemand -> request generation through the captured source head
 * Authorized search    -> indexLastDemand  -> keep the selected and preparing caches warm
 *
 * Devices and group members share demand. One client stopping sync cannot withdraw another's
 * request. Background work never extends either clock.
 */

class Zotero_LibraryEmbeddingModels {
	// Bad policy must fail before admitting work or making results eligible for deletion.
	public static function validateDemandConfig() {
		$refresh = Z_CONFIG::$EMBEDDING_LEASE_REFRESH_SECONDS;
		$warm = Z_CONFIG::$SEMANTIC_SEARCH_WARM_SECONDS;
		$es = Z_CONFIG::$SEMANTIC_SEARCH_RETENTION_SECONDS;
		$sql = Z_CONFIG::$EMBEDDING_SQL_RETENTION_SECONDS;
		foreach ([$refresh, $warm, $es, $sql] as $seconds) {
			if (!is_int($seconds) || $seconds < 1) throw new Exception('Invalid embedding demand timing');
		}
		// Allow one day of work and 14 days each in the processing and dead-letter queues.
		// Purge clears SQL coverage. Fresh continuations can still carry pre-purge confirmations.
		// For recovery after purge or restore, discard old continuations and scan from zero.
		if ($sql - $warm <= 29 * 86400 || $refresh >= $warm || $warm > $es || $es > $sql) {
			throw new Exception('Inconsistent embedding demand windows');
		}
	}

	// Lifecycle changes lock the parent first, including first use when no model row exists.
	public static function lockLibrary($libraryID, $shard) {
		$version = Zotero_DB::valueQuery('SELECT version FROM shardLibraries WHERE libraryID=? FOR UPDATE', $libraryID, $shard);
		if ($version === false) {
			throw new HTTPException('Library not on expected shard', 503);
		}
		return (int)$version;
	}

	public static function rows($libraryID, $shard, $locking = false) {
		self::validateDemandConfig();
		$sql = 'SELECT M.modelVersion,UNIX_TIMESTAMP(M.clientLastDemand) AS clientDemand, '
			. 'UNIX_TIMESTAMP(M.indexLastDemand) AS searchDemand,M.indexSelected,M.indexCacheID, '
			. 'M.indexEmbeddingsVersion,M.indexTargetVersion,M.coveredLibraryVersion,(M.coveredLibraryVersion=L.version) AS covered,'
			. '(UNIX_TIMESTAMP(M.clientLastDemand) > UNIX_TIMESTAMP() - ?) AS clientRetained FROM shardLibraries L LEFT JOIN libraryEmbeddingModels M USING (libraryID) '
			. 'WHERE L.libraryID=? ORDER BY M.modelVersion' . ($locking ? ' FOR SHARE' : '');
		$rows = Zotero_DB::query($sql, [Z_CONFIG::$EMBEDDING_SQL_RETENTION_SECONDS,$libraryID], $shard);
		if (!$rows) throw new HTTPException('Library not on expected shard', 503);
		// The outer join distinguishes an existing library with no demand from a move in progress.
		return $rows[0]['modelVersion'] === null ? [] : array_column($rows, null, 'modelVersion');
	}

	public static function selected($rows) {
		foreach ($rows as $row) if ($row['indexSelected']) return $row;
		return null;
	}

	// A queued job can outlive its library. Only master can distinguish erasure from a stale shard route.
	public static function findShard($libraryID) {
		return Zotero_DB::valueQuery('SELECT shardID FROM libraries WHERE libraryID=?', $libraryID);
	}

	public static function canProcess($libraryID, $modelVersion, $shard) {
		$rows = self::rows($libraryID, $shard, true);
		$row = $rows[$modelVersion] ?? null;
		return $row && ($row['clientRetained'] || self::searchActive($rows, $row));
	}

	// A preparing cache borrows demand from the serving cache until selection transfers it.
	public static function searchActive($rows, $row) {
		return isset(Z_CONFIG::$EMBEDDING_MODELS[$row['modelVersion']]) && $row['indexCacheID'] !== null
			&& (int)(self::selected($rows)['searchDemand'] ?? 0) > time()-Z_CONFIG::$SEMANTIC_SEARCH_WARM_SECONDS;
	}

	// Admitted work belongs to the library and model, so it can finish after the requester leaves a group.
	// Feed and search requests still check each caller's access.
	public static function getProcessingShard($libraryID, $modelVersion) {
		if (Zotero_ItemEmbeddings::getProcessingTarget($modelVersion) === null) return null;
		if (!is_int($libraryID) || $libraryID < 1) return null;
		$ownTransaction = !Zotero_DB::transactionInProgress();
		$readOnly = Zotero_DB::isReadOnly();
		if ($ownTransaction) {
			if (Zotero_DB::isReadSnapshotActive()) throw new LogicException('Lease validation requires a current primary read');
			Zotero_DB::readOnly(false);
			Zotero_DB::beginTransaction();
		}
		try {
			$shard = self::findShard($libraryID);
			if ($shard !== false && !$ownTransaction) self::lockLibrary($libraryID, $shard);
			if ($shard === false || !self::canProcess($libraryID, $modelVersion, $shard)) $shard = null;
			if ($ownTransaction) Zotero_DB::commit();
		}
		catch (Throwable $e) {
			if ($ownTransaction) Zotero_DB::rollback();
			throw $e;
		}
		finally {
			if ($ownTransaction) Zotero_DB::readOnly($readOnly);
		}
		return $shard;
	}

	// Actual searches, even offline, start or extend this device's activity window. While active,
	// one pull loop per library/model handles sync, reconnect and notifications, even with no edits.
	// With auto-sync off, wait for manual sync or an explicit online action. Disabling search
	// stops this device's pulls. Deleting its local data is a separate action.
	// Continuation pages and attachment downloads leave demand unchanged.
	// Coalesce only timestamp writes. Each initial GET can request work through its observed head.
	public static function request($libraryID, $modelVersion) {
		if (Z_CONFIG::$READ_ONLY) return;
		if (Zotero_DB::transactionInProgress() || Zotero_DB::isReadSnapshotActive()) throw new LogicException('Registration must own its transaction');
		Zotero_ItemEmbeddings::validateModelVersion($modelVersion);
		self::validateDemandConfig();
		$previous = Zotero_DB::isReadOnly();
		Zotero_DB::readOnly(false);
		try {
			$shard = self::findShard($libraryID);
			if ($shard === false) throw new HTTPException('Library shard unavailable', 503);
			Zotero_DB::beginTransaction();
			$head = self::lockLibrary($libraryID,$shard);
			$row = Zotero_DB::rowQuery('SELECT coveredLibraryVersion, '
				. '(UNIX_TIMESTAMP(clientLastDemand) > UNIX_TIMESTAMP() - ?) AS recent FROM libraryEmbeddingModels '
				. 'WHERE libraryID=? AND modelVersion=?', [Z_CONFIG::$EMBEDDING_LEASE_REFRESH_SECONDS,$libraryID,$modelVersion], $shard);
			if (!$row) {
				Zotero_DB::query('INSERT INTO libraryEmbeddingModels (libraryID,modelVersion,clientLastDemand) VALUES (?,?,NOW())', [$libraryID,$modelVersion], $shard);
			}
			elseif (!$row['recent']) {
				Zotero_DB::query('UPDATE libraryEmbeddingModels SET clientLastDemand=NOW() WHERE libraryID=? AND modelVersion=?', [$libraryID,$modelVersion], $shard);
			}
			Zotero_DB::commit();
		}
		catch (Throwable $e) {
			if (Zotero_DB::transactionInProgress()) Zotero_DB::rollback();
			throw $e;
		}
		finally {
			Zotero_DB::readOnly($previous);
		}
		// Queue failure still permits delivery of published results. Coverage stays behind, so a
		// later initial GET can retry within the same refresh interval.
		$covered = $row['coveredLibraryVersion'] ?? null;
		if ($covered === null || (int)$covered < $head) {
			$since = (int)$covered;
			self::sendProcessingHint($libraryID,$modelVersion,$since,$head,
				deduplicationID: "desktop-$libraryID-$modelVersion-$since-$head");
		}
	}

	// Returns 'queued', 'unavailable', or null for a removed model.
	public static function sendProcessingHint($libraryID, $modelVersion, $sinceVersion, $upperVersion = null, $itemKeys = null, $indexCacheID = null, $deduplicationID = null) {
		try {
			if (Zotero_ItemEmbeddings::getProcessingTarget($modelVersion) === null) return null;
			$body = ['libraryID'=>$libraryID,'modelVersion'=>$modelVersion,'sinceVersion'=>$sinceVersion];
			if ($upperVersion !== null) $body['upperVersion'] = $upperVersion;
			if ($itemKeys !== null) $body['itemKeys'] = $itemKeys;
			if ($indexCacheID !== null) $body['indexCacheID'] = $indexCacheID;
			Z_SQS::sendFIFO(Z_CONFIG::$SEMANTIC_PROCESSOR_QUEUE_URL,json_encode($body,JSON_THROW_ON_ERROR),$libraryID,$deduplicationID);
			return 'queued';
		}
		catch (Throwable $e) {
			Z_Core::logError("Embedding processing hint failed for library $libraryID, model $modelVersion: " . get_class($e));
			return 'unavailable';
		}
	}
	// A PDF uploaded today can belong to an attachment synced last year. Queue its key because
	// a scan for newer item versions would miss it. The refresh interval covers coalesced GETs and
	// may admit a slightly newer file. If the hint is lost, that file can wait for a fresh pass
	// from zero. Ordinary edits never rescan old attachments to recover it.
	public static function sourceChanged($libraryID, $sinceVersion, $upperVersion = null, $fileKey = null) {
		if (empty(Z_CONFIG::$EMBEDDING_MODELS) || (Z_CONFIG::$SEMANTIC_PROCESSOR_QUEUE_URL ?? '') === '') return;
		try {
			$shard = Zotero_Shards::getByLibraryID($libraryID);
			$rows = self::rows($libraryID,$shard);
			if (!$rows) return;
			if ($fileKey !== null) {
				$file = Zotero_DB::rowQuery('SELECT version, UNIX_TIMESTAMP(serverDateModified) AS modified '
					. 'FROM items WHERE libraryID=? AND `key`=?', [$libraryID,$fileKey], $shard);
				if (!$file) return;
				$upperVersion = (int)$file['version'];
			}
			foreach ($rows as $model => $row) {
				if (!isset(Z_CONFIG::$EMBEDDING_MODELS[$model])) continue;
				$lateUpload = $fileKey !== null && $row['clientRetained']
					&& (($row['coveredLibraryVersion'] !== null && $upperVersion <= (int)$row['coveredLibraryVersion'])
						|| $file['modified'] <= $row['clientDemand'] + Z_CONFIG::$EMBEDDING_LEASE_REFRESH_SECONDS);
				if ($lateUpload || self::searchActive($rows,$row)) {
					self::sendProcessingHint($libraryID,$model,$sinceVersion,$upperVersion,$fileKey === null ? null : [$fileKey]);
				}
			}
		}
		catch (Throwable $e) {
			Z_Core::logError('Embedding source hint failed: ' . get_class($e));
		}
	}

	// Commit between batches so ordinary edits and renewed demand can acquire the library lock.
	// A returning library keeps surviving rows and rediscovers the gaps. Shard purge preserves
	// the publication clock, desktop copies and shared artifacts used by other libraries.
	// Revoking an already downloaded result without a replacement would need a client signal.
	public static function purge($shard, $after = [0,0], $limit = 100) {
		if (!is_int($shard) || $shard < 1
				|| !is_array($after) || count($after) !== 2
				|| !is_int($after[0]) || !is_int($after[1]) || $after[0] < 0 || $after[1] < 0
				|| !is_int($limit) || $limit < 1 || $limit > 1000) {
			throw new Exception('Invalid cache sweep');
		}
		self::validateDemandConfig();
		// Scan the small control table. Only plausible expiry candidates take the ordinary library write lock.
		$configured = array_keys(Z_CONFIG::$EMBEDDING_MODELS);
		$retiredModel = $configured ? 'M.modelVersion NOT IN (' . implode(',',array_fill(0,count($configured),'?')) . ')' : '1';
		$sql = 'SELECT M.libraryID,M.modelVersion FROM libraryEmbeddingModels M '
			. 'LEFT JOIN libraryEmbeddingModels S ON S.libraryID=M.libraryID AND S.indexSelected=1 '
			. 'WHERE (M.libraryID>? OR (M.libraryID=? AND M.modelVersion>?)) AND ('
			. "(M.indexCacheID IS NOT NULL AND ($retiredModel OR S.indexLastDemand IS NULL OR S.indexLastDemand<=FROM_UNIXTIME(?))) OR "
			. '(M.indexCacheID IS NULL AND (M.clientLastDemand IS NULL OR M.clientLastDemand<=FROM_UNIXTIME(?)) '
			. 'AND (M.indexLastDemand IS NULL OR M.indexLastDemand<=FROM_UNIXTIME(?)))) '
			. 'ORDER BY M.libraryID,M.modelVersion LIMIT 1';
		// Stop at the first candidate. A large purge revisits this key without scanning the active tail each time.
		$key = Zotero_DB::rowQuery($sql, [$after[0], $after[0], $after[1], ...$configured, time() - Z_CONFIG::$SEMANTIC_SEARCH_RETENTION_SECONDS,
			time() - Z_CONFIG::$EMBEDDING_SQL_RETENTION_SECONDS, time() - Z_CONFIG::$EMBEDDING_SQL_RETENTION_SECONDS], $shard);
		if (!$key) return ['deleted'=>0,'after'=>null];
		$deleted = 0;
		$library = (int)$key['libraryID'];
		$model = (int)$key['modelVersion'];
		$retired = [];
		Zotero_DB::beginTransaction();
		try {
			self::lockLibrary($library,$shard);
			$models = self::rows($library,$shard,true);
			$row = $models[$model] ?? null;
			$selected = self::selected($models);
			if ($row) {
				$search = (int)($selected['searchDemand'] ?? 0);
				if ($row['indexCacheID'] !== null) {
					$retireAll = !$selected || !isset(Z_CONFIG::$EMBEDDING_MODELS[$selected['modelVersion']])
						|| $search <= time()-Z_CONFIG::$SEMANTIC_SEARCH_RETENTION_SECONDS;
					foreach ($models as $binding) {
						if ($binding['indexCacheID'] === null) continue;
						if (!$retireAll && isset(Z_CONFIG::$EMBEDDING_MODELS[$binding['modelVersion']])) continue;
						Zotero_SemanticSearch::detachCache($library,$binding,$search,$shard);
						$retired[$binding['modelVersion']] = $binding['indexCacheID'];
					}
				}
				$demand = max((int)$row['clientDemand'],(int)$row['searchDemand'],isset($retired[$model]) ? $search : 0);
				if (($row['indexCacheID'] === null || isset($retired[$model])) && $demand <= time()-Z_CONFIG::$EMBEDDING_SQL_RETENTION_SECONDS) {
					foreach (['itemEmbeddings','itemAttachmentEmbeddings'] as $table) {
						$deleted += Zotero_DB::query("DELETE FROM $table WHERE libraryID=? AND modelVersion=? LIMIT " . ($limit-$deleted),
							[$library,$model],$shard);
						if ($deleted === $limit) break;
					}
					if ($deleted === $limit) Zotero_DB::query('UPDATE libraryEmbeddingModels SET coveredLibraryVersion=NULL WHERE libraryID=? AND modelVersion=?',[$library,$model],$shard);
					if ($deleted < $limit) Zotero_DB::query('DELETE FROM libraryEmbeddingModels WHERE libraryID=? AND modelVersion=?',[$library,$model],$shard);
				}
			}
			Zotero_DB::commit();
		}
		catch (Throwable $e) {
			Zotero_DB::rollback();
			throw $e;
		}
		foreach ($retired as $version => $cacheID) Zotero_SemanticSearch::retireCache($library, $version, $cacheID);
		return ['deleted'=>$deleted,'after'=>[$library, $deleted === $limit ? $model-1 : $model]];
	}
}
