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
	public const LIVE = 1;
	public const BACKFILL = 2;
	public const UPGRADE = 3;

	// Rollout can supply one target per library. Until then both sync and search receive no offer.
	public static ?Closure $upgradeOfferForLibrary = null;

	public static function upgradeTarget($libraryID) {
		if (self::$upgradeOfferForLibrary === null) return null;
		$version = (self::$upgradeOfferForLibrary)($libraryID);
		if (!is_int($version) || !isset(Z_CONFIG::$EMBEDDING_MODELS[$version])) return null;
		return (Z_CONFIG::$EMBEDDING_MODELS[$version]['advertised'] ?? true) ? $version : null;
	}

	public static function advertisedVersions($rows, bool $preferBackfill = false) {
		$versions = array_keys(array_filter(Z_CONFIG::$EMBEDDING_MODELS, fn($model) => $model['advertised'] ?? true));
		// Zero is confirmed coverage. Later edits do not erase the benefit of a completed first scan.
		$rank = static function ($version) use ($rows, $preferBackfill) {
			$row = $rows[$version] ?? null;
			if (isset($row['coveredLibraryVersion'])) return 2;
			return (int)($preferBackfill && self::hasActiveBackfill($rows, $row));
		};
		usort($versions, static fn($a, $b) => ($rank($b) <=> $rank($a)) ?: ($b <=> $a));
		return $versions;
	}

	public static function validateQueueConfig() {
		$queues = Z_CONFIG::$SEMANTIC_PROCESSOR_QUEUE_URLS ?? [];
		$used = array_filter([Z_CONFIG::$SEMANTIC_INDEXING_QUEUE_URL ?? '', Z_CONFIG::$SDT_QUEUE_URL ?? '']);
		if ($queues !== [] && (!is_array($queues) || count($queues) !== 3
				|| !isset($queues[self::LIVE], $queues[self::BACKFILL], $queues[self::UPGRADE]))) {
			throw new Exception('Configure all three generation FIFOs');
		}
		foreach ($queues as $url) {
			if (!is_string($url) || !str_ends_with($url, '.fifo')) throw new Exception('Invalid generation FIFO URL');
			$used[] = $url;
		}
		if (count(array_unique($used)) !== count($used)) throw new Exception('Separate semantic FIFOs required');
	}

	private static function hasActiveBackfill($rows, $row) {
		return (int)($row['generationPriority'] ?? 0) === self::BACKFILL
			&& ($row['clientRetained'] || self::searchActive($rows, $row));
	}

	// Choose under the library lock so simultaneous requests agree on the first backfill.
	public static function generationPriority($rows, $model, $servingPriority = null) {
		$row = $rows[$model] ?? null;
		if (isset($row['coveredLibraryVersion'])) return (int)($row['generationPriority'] ?? self::LIVE);
		if (self::hasActiveBackfill($rows, $row)) return self::BACKFILL;

		// The serving model can acquire demand in the same transaction that admits an upgrade.
		if (in_array($servingPriority, [self::LIVE, self::BACKFILL], true)) return self::UPGRADE;
		foreach ($rows as $other => $sibling) {
			if ($other === $model || !isset(Z_CONFIG::$EMBEDDING_MODELS[$other])) continue;
			if (!$sibling['clientRetained'] && !self::searchActive($rows, $sibling)) continue;
			if ($sibling['coveredLibraryVersion'] !== null || (int)$sibling['generationPriority'] === self::BACKFILL) {
				return self::UPGRADE;
			}
		}
		return self::BACKFILL;
	}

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

	// Only demand and upload paths need this probe. Ordinary item edits need no attachment reads.
	public static function pendingUploadsSQL() {
		return 'EXISTS (SELECT 1 FROM itemAttachmentEmbeddings E WHERE E.libraryID=M.libraryID
			AND E.modelVersion=M.modelVersion AND E.embeddingsVersion IS NULL)';
	}

	public static function rows($libraryID, $shard, $locking = false, $checkPending = false) {
		self::validateDemandConfig();
		$sql = 'SELECT M.modelVersion,UNIX_TIMESTAMP(M.clientLastDemand) AS clientDemand, '
			. ($checkPending ? 'L.version AS head,' . self::pendingUploadsSQL() . ' AS hasPending,' : '')
			. 'UNIX_TIMESTAMP(M.indexLastDemand) AS searchDemand,M.indexSelected,M.indexCacheID, '
			. 'M.indexEmbeddingsVersion,M.indexTargetVersion,M.generationPriority,M.coveredLibraryVersion,(M.coveredLibraryVersion=L.version) AS covered,'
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
			// Read after locking the library. FOR SHARE can deadlock first registrations in other libraries.
			$rows = self::rows($libraryID, $shard, checkPending: true);
			$row = $rows[$modelVersion] ?? null;
			$priority = self::generationPriority($rows, $modelVersion);
			if (!$row) {
				Zotero_DB::query('INSERT INTO libraryEmbeddingModels (libraryID,modelVersion,generationPriority,clientLastDemand)
					VALUES (?,?,?,NOW())', [$libraryID,$modelVersion,$priority], $shard);
			}
			elseif ((int)$row['clientDemand'] <= time() - Z_CONFIG::$EMBEDDING_LEASE_REFRESH_SECONDS
					|| (int)$row['generationPriority'] !== $priority) {
				Zotero_DB::query('UPDATE libraryEmbeddingModels SET clientLastDemand=NOW(),generationPriority=?
					WHERE libraryID=? AND modelVersion=?', [$priority,$libraryID,$modelVersion], $shard);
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
		// A missed upload hint must be recoverable even after metadata coverage catches up.
		$covered = $row['coveredLibraryVersion'] ?? null;
		if ($covered === null || (int)$covered < $head || $row['hasPending']) {
			$since = (int)$covered;
			self::sendProcessingHint($libraryID,$modelVersion,$priority,$since,$head,
				deduplicationID: "desktop-$libraryID-$modelVersion-$since-$head");
		}
	}

	// Existing demand rows may predate queue routing. Assign their first hint without renewing demand.
	private static function assignMissingPriority($libraryID, $model) {
		$shard = self::findShard($libraryID);
		if ($shard === false) return null;
		Zotero_DB::beginTransaction();
		try {
			self::lockLibrary($libraryID, $shard);
			$rows = self::rows($libraryID, $shard, true);
			$row = $rows[$model] ?? null;
			$priority = $row['generationPriority'] ?? null;
			if ($priority === null && $row && ($row['clientRetained'] || self::searchActive($rows, $row))) {
				$priority = self::generationPriority($rows, $model);
				Zotero_DB::query('UPDATE libraryEmbeddingModels SET generationPriority=? WHERE libraryID=? AND modelVersion=?',
					[$priority,$libraryID,$model], $shard);
			}
			Zotero_DB::commit();
			return $priority;
		}
		catch (Throwable $e) {
			if (Zotero_DB::transactionInProgress()) Zotero_DB::rollback();
			throw $e;
		}
	}

	// Returns 'queued', 'unavailable', or null when the work is no longer admitted.
	public static function sendProcessingHint($libraryID, $modelVersion, $priority, $sinceVersion, $upperVersion = null, $indexCacheID = null, $deduplicationID = null) {
		try {
			if (Zotero_ItemEmbeddings::getProcessingTarget($modelVersion) === null) return null;
			$body = ['libraryID'=>$libraryID,'modelVersion'=>$modelVersion,'sinceVersion'=>$sinceVersion];
			if ($upperVersion !== null) $body['upperVersion'] = $upperVersion;
			if ($indexCacheID !== null) $body['indexCacheID'] = $indexCacheID;
			self::validateQueueConfig();
			$priority ??= self::assignMissingPriority($libraryID, $modelVersion);
			if ($priority === null) return null;
			$url = Z_CONFIG::$SEMANTIC_PROCESSOR_QUEUE_URLS[$priority] ?? null;
			Z_SQS::sendFIFO($url,json_encode($body,JSON_THROW_ON_ERROR),$libraryID,$deduplicationID);
			return 'queued';
		}
		catch (Throwable $e) {
			Z_Core::logError("Embedding processing hint failed for library $libraryID, model $modelVersion: " . get_class($e));
			return 'unavailable';
		}
	}

	// A file can arrive after its item version is covered. Record it with the storage
	// binding, including for idle models, so resuming never requires a scan for old uploads.
	public static function registerUpload($item, $shard, $byItemVersion) {
		if (!$item->isImportedAttachment()) return [];
		$libraryID = (int)$item->libraryID;
		$sql = 'SELECT M.modelVersion,M.generationPriority,M.indexCacheID,M.indexSelected,
			UNIX_TIMESTAMP(M.indexLastDemand) AS searchDemand,B.itemID,' . self::pendingUploadsSQL() . ' AS hasPending
			FROM libraryEmbeddingModels M LEFT JOIN itemAttachmentEmbeddings B
			ON B.itemID=? AND B.modelVersion=M.modelVersion WHERE M.libraryID=?';
		$rows = Zotero_DB::query($sql, [$item->id,$libraryID], $shard) ?: [];
		$records = $wakeups = [];
		foreach ($rows as $row) {
			$model = (int)$row['modelVersion'];
			if ($row['itemID'] !== null) continue;
			// During rollout this host may not know every model already in use on the shard.
			if (!$byItemVersion) $records[] = [$item->id, $libraryID, $model];
			// An earlier wakeup drains pending uploads but its version range ends before this edit.
			if (($byItemVersion || !$row['hasPending']) && self::searchActive($rows, $row)) {
				$wakeups[$model] = $row['generationPriority'];
			}
		}
		if ($records) {
			Zotero_DB::query('INSERT INTO itemAttachmentEmbeddings (itemID,libraryID,modelVersion) VALUES '
				. implode(',',array_fill(0,count($records),'(?,?,?)')), array_merge(...$records), $shard);
		}
		return $wakeups;
	}

	// Send after the outer commit. An upload during backfill must not restart it from zero.
	public static function notifyUpload($libraryID, $wakeups) {
		if (!$wakeups || empty(Z_CONFIG::$SEMANTIC_PROCESSOR_QUEUE_URLS)) return;
		$head = (int)Zotero_Libraries::getUpdatedVersion($libraryID);
		foreach ($wakeups as $model => $priority) {
			self::sendProcessingHint($libraryID, $model, $priority, $head-1, $head);
		}
	}

	public static function sourceChanged($libraryID, $sinceVersion, $upperVersion = null) {
		if (empty(Z_CONFIG::$EMBEDDING_MODELS) || empty(Z_CONFIG::$SEMANTIC_PROCESSOR_QUEUE_URLS)) return;
		try {
			$shard = Zotero_Shards::getByLibraryID($libraryID);
			$rows = self::rows($libraryID,$shard);
			foreach ($rows as $model => $row) {
				if (self::searchActive($rows,$row)) {
					self::sendProcessingHint($libraryID,$model,$row['generationPriority'],$sinceVersion,$upperVersion);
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
					if ($deleted === $limit) Zotero_DB::query('UPDATE libraryEmbeddingModels SET coveredLibraryVersion=NULL,generationPriority=NULL WHERE libraryID=? AND modelVersion=?',[$library,$model],$shard);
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
