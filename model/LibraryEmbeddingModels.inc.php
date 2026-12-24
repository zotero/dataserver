<?php

/**
 * One row per library/model on the library shard. Demand, coverage and cache selection move
 * with the results, so renewal and purge can agree in one shard transaction.
 *
 * Initial desktop feed -> clientLastDemand -> request generation through the captured source head
 * Authorized search    -> indexLastDemand  -> keep the selected and preparing caches warm
 *
 * Devices and group members share demand. One client stopping sync cannot withdraw another's
 * request. Admission registers new desktop demand. Processing never renews either clock.
 */

class Zotero_LibraryEmbeddingModels {
	// Online search switches per library. Desktop uses one query model across libraries.
	public static ?Closure $upgradeOfferForLibrary = null;

	public static function upgradeTarget($libraryID) {
		if (self::$upgradeOfferForLibrary === null) return null;
		return self::advertisedTarget((self::$upgradeOfferForLibrary)($libraryID));
	}

	public static function desktopUpgradeTarget() {
		return self::advertisedTarget(Z_CONFIG::$EMBEDDING_DESKTOP_UPGRADE_TARGET ?? null);
	}

	private static function advertisedTarget($version) {
		if (!is_int($version) || !isset(Z_CONFIG::$EMBEDDING_MODELS[$version])) return null;
		return (Z_CONFIG::$EMBEDDING_MODELS[$version]['advertised'] ?? true) ? $version : null;
	}

	public static function advertisedVersions() {
		$versions = array_keys(array_filter(Z_CONFIG::$EMBEDDING_MODELS, fn($model) => $model['advertised'] ?? true));
		rsort($versions);
		return $versions;
	}

	public static function coveredVersions($rows, $current = null, $target = null) {
		// Zero is confirmed coverage. Later edits do not erase the benefit of a completed first scan.
		return array_values(array_filter(self::advertisedVersions(), static fn($version) =>
			isset($rows[$version]['coveredLibraryVersion'])
			&& ($current === null || $version <= $current || $version === $target)));
	}

	public static function searchCandidates($rows) {
		$covered = $backfills = $remaining = [];
		foreach (self::advertisedVersions() as $version) {
			$row = $rows[$version] ?? null;
			if (isset($row['coveredLibraryVersion'])) $covered[] = $version;
			elseif ($row && ($row['clientRetained'] || self::searchActive($rows, $row))) $backfills[] = $version;
			else $remaining[] = $version;
		}
		return array_merge($covered, $backfills, $remaining);
	}

	public static function generationEnabled() {
		return !empty(Z_CONFIG::$EMBEDDING_LIVE_QUEUE_URL) || !empty(Z_CONFIG::$EMBEDDING_BACKFILL_QUEUE_URL);
	}

	public static function validateQueueConfig() {
		$live = Z_CONFIG::$EMBEDDING_LIVE_QUEUE_URL ?? '';
		$backfill = Z_CONFIG::$EMBEDDING_BACKFILL_QUEUE_URL ?? '';
		$used = array_filter([Z_CONFIG::$SEMANTIC_INDEXING_QUEUE_URL ?? '', Z_CONFIG::$SDT_QUEUE_URL ?? '']);
		if (($live === '') !== ($backfill === '')) throw new Exception('Configure both generation FIFOs');
		foreach ([$live, $backfill] as $url) {
			if ($url === '') continue;
			if (!is_string($url) || !str_ends_with($url, '.fifo')) throw new Exception('Invalid generation FIFO URL');
			$used[] = $url;
		}
		if (count(array_unique($used)) !== count($used)) throw new Exception('Separate semantic FIFOs required');
	}

	// A confirmed first scan, even through version zero, makes subsequent edits live.
	public static function generationQueue($row) {
		return isset($row['coveredLibraryVersion'])
			? (Z_CONFIG::$EMBEDDING_LIVE_QUEUE_URL ?? '')
			: (Z_CONFIG::$EMBEDDING_BACKFILL_QUEUE_URL ?? '');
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
		if (!Zotero_ItemEmbeddings::isModelAvailable($modelVersion)) return null;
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

	// Opted-in desktops request their current model after sync, even without recent searches.
	// Bounded notification pulls, continuation pages and attachment downloads leave demand unchanged.
	// Coalesce only timestamp writes. Each initial GET can request work through its observed head.
	public static function request($libraryID, $modelVersion, bool $automatic = false): bool {
		if (Z_CONFIG::$READ_ONLY) return false;
		if (Zotero_DB::transactionInProgress() || Zotero_DB::isReadSnapshotActive()) throw new LogicException('Registration must own its transaction');
		Zotero_ItemEmbeddings::validateModelVersion($modelVersion);
		$previous = Zotero_DB::isReadOnly();
		Zotero_DB::readOnly(false);
		try {
			$shard = self::findShard($libraryID);
			if ($shard === false) throw new HTTPException('Library shard unavailable', 503);
			Zotero_DB::beginTransaction();
			$head = self::lockLibrary($libraryID,$shard);
			// Read after locking the library. FOR SHARE can deadlock first registrations in other libraries.
			$rows = self::rows($libraryID, $shard, checkPending: !$automatic);
			$row = $rows[$modelVersion] ?? null;
			// Only automatic upgrades coalesce work across group members. An explicit
			// request can extend a running backfill past its previously captured head.
			if ($automatic && !Zotero_EmbeddingUpgrades::needsBackfill($row,time())) {
				Zotero_DB::commit();
				return false;
			}
			if (!$row || $automatic || (int)$row['clientDemand'] <= time() - Z_CONFIG::$EMBEDDING_LEASE_REFRESH_SECONDS) {
				Zotero_DB::query('INSERT INTO libraryEmbeddingModels (libraryID,modelVersion,clientLastDemand)
					VALUES (?,?,NOW()) ON DUPLICATE KEY UPDATE clientLastDemand=NOW()', [$libraryID,$modelVersion], $shard);
			}
			if ($automatic) {
				$registered = Zotero_DB::valueQuery('SELECT clientLastDemand FROM libraryEmbeddingModels
					WHERE libraryID=? AND modelVersion=?',[$libraryID,$modelVersion],$shard);
			}
			Zotero_DB::commit();
			// A missed upload hint must be recoverable even after metadata coverage catches up.
			$covered = $row['coveredLibraryVersion'] ?? null;
			if ($covered !== null && (int)$covered >= $head && !$row['hasPending']) return false;
			$since = (int)$covered;
			$status = self::sendProcessingHint($libraryID,$modelVersion,self::generationQueue($row),$since,$head,
				deduplicationID: "desktop-$libraryID-$modelVersion-$since-$head");
			if ($automatic && $status === 'unavailable') {
				// Allow immediate renomination without revoking a running job's demand
				// or overwriting a newer request or a completed first scan.
				Zotero_DB::query('UPDATE libraryEmbeddingModels SET clientLastDemand=NOW()-INTERVAL ? SECOND
					WHERE libraryID=? AND modelVersion=? AND coveredLibraryVersion IS NULL AND clientLastDemand=?',
					[Zotero_EmbeddingUpgrades::RETRY_SECONDS,$libraryID,$modelVersion,$registered], $shard);
			}
			return $status === 'queued';
		}
		catch (Throwable $e) {
			if (Zotero_DB::transactionInProgress()) Zotero_DB::rollback();
			throw $e;
		}
		finally {
			Zotero_DB::readOnly($previous);
		}
	}

	// Returns 'queued', 'unavailable', or null when the work is no longer admitted.
	public static function sendProcessingHint($libraryID, $modelVersion, $queueURL, $sinceVersion, $upperVersion = null, $indexCacheID = null, $deduplicationID = null) {
		try {
			if (!Zotero_ItemEmbeddings::isModelAvailable($modelVersion)) return null;
			$body = ['libraryID'=>$libraryID,'modelVersion'=>$modelVersion,'sinceVersion'=>$sinceVersion];
			if ($upperVersion !== null) $body['upperVersion'] = $upperVersion;
			if ($indexCacheID !== null) $body['indexCacheID'] = $indexCacheID;
			self::validateQueueConfig();
			Z_SQS::sendFIFO($queueURL,json_encode($body,JSON_THROW_ON_ERROR),$libraryID,$deduplicationID);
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
		$sql = 'SELECT M.modelVersion,M.coveredLibraryVersion,M.indexCacheID,M.indexSelected,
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
				$wakeups[$model] = self::generationQueue($row);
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
		if (!$wakeups || !self::generationEnabled()) return;
		$head = (int)Zotero_Libraries::getUpdatedVersion($libraryID);
		foreach ($wakeups as $model => $queue) {
			self::sendProcessingHint($libraryID, $model, $queue, $head-1, $head);
		}
	}

	public static function sourceChanged($libraryID, $sinceVersion, $upperVersion = null) {
		if (empty(Z_CONFIG::$EMBEDDING_MODELS) || !self::generationEnabled()) return;
		try {
			$shard = Zotero_Shards::getByLibraryID($libraryID);
			$rows = self::rows($libraryID,$shard);
			foreach ($rows as $model => $row) {
				if (self::searchActive($rows,$row)) {
					self::sendProcessingHint($libraryID,$model,self::generationQueue($row),$sinceVersion,$upperVersion);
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
