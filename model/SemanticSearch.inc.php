<?php

/**
 * Elasticsearch ranks candidates. PHP checks each hit against current SQL state before returning it.
 * The indexing FIFO can rebuild a cache from SQL and S3 independently of embedding generation.
 *
 * A serves -> B completes its source pass -> B's fixed publication target is visible in ES
 *          -> B can encode queries -> switch selection in SQL -> queue deletion of A's cache by ID
 */

class Zotero_SemanticSearch {
	private const MAX_RESPONSE_BYTES = 4 * 1024 * 1024;
	private const MAX_COLLECTION_KEYS = 100;
	private const MAX_SCOPE_ITEMS = 5000;
	// Covers the fixed fields and an acknowledgement with maximum uint32 counters.
	private const INDEXING_ENVELOPE_BYTES = 512;

	public static function validateIndexingConfig() {
		$retention = Z_CONFIG::$SEMANTIC_SEARCH_RETENTION_SECONDS;
		if (!is_int($retention) || $retention < 1 || $retention > 31536000) {
			throw new Exception('Invalid Search retention configuration');
		}
	}

	public static function validateQueryConfig() {
		$url = Z_CONFIG::$SEMANTIC_SEARCH_URL;
		if (!is_string($url) || !preg_match('~^https?://~D', $url)) throw new Exception('Invalid semantic search URL');
		$timeout = Z_CONFIG::$SEMANTIC_SEARCH_TIMEOUT_MS;
		if (!is_int($timeout) || $timeout < 1 || $timeout > 30000) throw new Exception('Invalid Search timeout configuration');
	}

	private static $refreshes = [];
	private static $refreshShutdownRegistered = false;

	// Deleted rows disappear from the publication feed, so tell the indexer which items to check.
	public static function queueRefresh($libraryID, $itemKeys = null) {
		if ((Z_CONFIG::$SEMANTIC_INDEXING_QUEUE_URL ?? '') === '') return;
		if (!self::$refreshShutdownRegistered) {
			self::$refreshShutdownRegistered = true;
			register_shutdown_function([__CLASS__, 'flushRefreshes']);
		}
		// Rollback may leave a redundant hint; cleanup re-reads current SQL before deleting.
		$libraryID = (int) $libraryID;
		$keys = $itemKeys === null ? true : array_combine($itemKeys, $itemKeys);
		if ((self::$refreshes[$libraryID] ?? false) === true) return;
		if ($keys === true) self::$refreshes[$libraryID] = true;
		else {
			self::$refreshes[$libraryID] = (self::$refreshes[$libraryID] ?? []) + $keys;
			// Beyond 100 keys, true tells the indexer to check the library's indexed keys against SQL
			// and delete only stale hits.
			if (count(self::$refreshes[$libraryID]) > 100) self::$refreshes[$libraryID] = true;
		}
	}

	public static function flushRefreshes() {
		if (Zotero_DB::transactionInProgress() || Zotero_DB::isReadSnapshotActive()) return;
		foreach (self::$refreshes as $id => $keys) {
			unset(self::$refreshes[$id]);
			if ((Z_CONFIG::$SEMANTIC_INDEXING_QUEUE_URL ?? '') === '') continue;
			try {
				$readOnly = Zotero_DB::isReadOnly();
				try {
					Zotero_DB::readOnly(false);
					// Only master can confirm erasure. A live library owns its search state on its shard.
					$shard = Zotero_LibraryEmbeddingModels::findShard($id);
					if ($shard === false) {
						$keys = true;
					}
					else {
						$participates = Zotero_DB::valueQuery('SELECT EXISTS(SELECT 1 FROM libraryEmbeddingModels S '
							. 'WHERE S.libraryID=L.libraryID AND S.indexCacheID IS NOT NULL) FROM shardLibraries L WHERE libraryID=?', $id, $shard);
						// During a move a missing shard row is inconclusive. Let the worker resolve it again.
						if ($participates !== false && !$participates) continue;
					}
				}
				finally {
					Zotero_DB::readOnly($readOnly);
				}
				foreach ($keys === true ? [null] : array_chunk(array_values($keys), 25) as $batch) {
					$refresh = $batch === null ? (object) [] : (object) ['itemKeys' => $batch];
					self::sendIndexing(['libraryID' => $id, 'refresh' => $refresh]);
				}
			}
			catch (Throwable $e) {
				// Cleanup is best effort. Continue with other libraries after a failed send.
				Z_Core::logError('Search refresh hint failed: ' . get_class($e));
			}
		}
	}

	private static function sendIndexing($body) {
		$url = Z_CONFIG::$SEMANTIC_INDEXING_QUEUE_URL;
		Zotero_LibraryEmbeddingModels::validateQueueConfig();
		Z_SQS::sendFIFO($url, json_encode($body, JSON_THROW_ON_ERROR), $body['libraryID']);
	}

	private static function integer($value, $min, $max) {
		if (!is_int($value) || $value < $min || $value > $max) throw new HTTPException('Invalid semantic search bounds', 400);
		return $value;
	}
	private static function state($libraryID,$model) {
		$shard = Zotero_Shards::getByLibraryID($libraryID);
		$rows = Zotero_LibraryEmbeddingModels::rows($libraryID,$shard);
		$row = $rows[$model] ?? null;
		if (!$row || !isset(Z_CONFIG::$EMBEDDING_MODELS[$model]) || !Zotero_LibraryEmbeddingModels::searchActive($rows,$row)) {
			return ['status'=>'stop'];
		}
		return ['status'=>'index','indexCacheID'=>$row['indexCacheID'],'from'=>(int)$row['indexEmbeddingsVersion'],
			'selected'=>(bool)$row['indexSelected'], 'target'=>$row['indexTargetVersion'] === null ? null : (int)$row['indexTargetVersion']];
	}

	private static function queryModelReady($model) {
		try {
			$reply = static::http(['readyModel' => $model]);
			return ($reply['readyModel'] ?? null) === $model;
		}
		catch (HTTPException $e) {
			return false;
		}
	}

	// Discovery chooses the first model. Once a cache is serving, only a library upgrade offer starts its replacement.
	public static function recordSearch($libraryID) {
		$shard = Zotero_Shards::getByLibraryID($libraryID);
		do {
			$offer = Zotero_LibraryEmbeddingModels::upgradeTarget($libraryID);
			$rows = Zotero_LibraryEmbeddingModels::rows($libraryID, $shard);
			$current = Zotero_LibraryEmbeddingModels::selected($rows);
			$candidates = [];
			$readyModel = null;
			if ($current) {
				$model = (int)$current['modelVersion'];
				$preparing = array_filter($rows, fn($r) => !$r['indexSelected'] && $r['indexCacheID'] !== null);
				$expected = $offer > $model ? [$offer] : [];
				if (isset(Z_CONFIG::$EMBEDDING_MODELS[$model]) && array_keys($preparing) === $expected
						&& (int)$current['searchDemand'] > time() - Z_CONFIG::$EMBEDDING_LEASE_REFRESH_SECONDS
						&& (int)$current['generationPriority'] === Zotero_LibraryEmbeddingModels::generationPriority($rows, $model)) {
					return ['modelVersion'=>$model, 'cacheID'=>$current['indexCacheID']];
				}
			}
			else {
				// Query readiness belongs to the worker. Never probe while holding the library lock.
				$candidates = Zotero_LibraryEmbeddingModels::advertisedVersions($rows, preferBackfill: true);
				foreach ($candidates as $version) {
					if (self::queryModelReady($version)) {
						$readyModel = $version;
						break;
					}
				}
			}
			$selection = self::activateSearch($libraryID, $shard, $offer, $candidates, $readyModel);
		} while ($selection === null);
		return $selection;
	}

	private static function activateSearch($libraryID, $shard, $offer, $candidates, $readyModel) {
		Zotero_DB::query('SET TRANSACTION ISOLATION LEVEL READ COMMITTED', false, $shard);
		Zotero_DB::beginTransaction();
		try {
			$head = Zotero_LibraryEmbeddingModels::lockLibrary($libraryID,$shard);
			$rows = Zotero_LibraryEmbeddingModels::rows($libraryID,$shard,true,checkPending: $offer !== null);
			$current = Zotero_LibraryEmbeddingModels::selected($rows);
			if (!$current && Zotero_LibraryEmbeddingModels::advertisedVersions($rows, preferBackfill: true) !== $candidates) {
				// Candidate order changed during the probes. Recheck outside this transaction.
				Zotero_DB::commit();
				return null;
			}
			$model = (int)($current['modelVersion'] ?? $readyModel);
			if (!$model || !isset(Z_CONFIG::$EMBEDDING_MODELS[$model])) throw new HTTPException('Serving model unavailable',503);
			$cache = $current['indexCacheID'] ?? bin2hex(random_bytes(16));
			$cold = !$current || !Zotero_LibraryEmbeddingModels::searchActive($rows,$current);
			$renew = (int)($current['searchDemand'] ?? 0) <= time()-Z_CONFIG::$EMBEDDING_LEASE_REFRESH_SECONDS;
			$upgrade = $offer > $model ? $offer : null;
			$retired = [];
			foreach ($rows as $version => $row) {
				if ($row['indexCacheID'] === null || $version === $model || $version === $upgrade) continue;
				self::detachCache($libraryID,$row,$current['searchDemand'] ?? null,$shard);
				$retired[$version] = $row['indexCacheID'];
				$rows[$version]['indexCacheID'] = null;
			}
			$priority = Zotero_LibraryEmbeddingModels::generationPriority($rows, $model);
			$reprioritized = (int)($rows[$model]['generationPriority'] ?? 0) === Zotero_LibraryEmbeddingModels::UPGRADE
				&& $priority === Zotero_LibraryEmbeddingModels::BACKFILL;
			if (!$current) {
				if (isset($rows[$model])) {
					Zotero_DB::query('UPDATE libraryEmbeddingModels SET indexSelected=1,indexCacheID=?,indexEmbeddingsVersion=0,indexLastDemand=NOW(),generationPriority=? WHERE libraryID=? AND modelVersion=?',[$cache,$priority,$libraryID,$model],$shard);
				}
				else {
					Zotero_DB::query('INSERT INTO libraryEmbeddingModels (libraryID,modelVersion,indexSelected,indexCacheID,indexLastDemand,generationPriority) VALUES (?,?,1,?,NOW(),?)',[$libraryID,$model,$cache,$priority],$shard);
				}
			}
			elseif ($renew || (int)$current['generationPriority'] !== $priority) {
				Zotero_DB::query('UPDATE libraryEmbeddingModels SET indexLastDemand=NOW(),generationPriority=? WHERE libraryID=? AND modelVersion=?',[$priority,$libraryID,$model],$shard);
			}
			$prepare = null;
			if ($upgrade !== null) {
				$candidate = $rows[$upgrade] ?? null;
				$preparePriority = Zotero_LibraryEmbeddingModels::generationPriority($rows, $upgrade, $priority);
				if (!isset($candidate['indexCacheID'])) {
					$id = bin2hex(random_bytes(16));
					// Metadata coverage can be current while a late upload still needs embeddings.
					$ready = !empty($candidate['covered']) && !$candidate['hasPending'];
					$target = $ready ? (int)Zotero_DB::valueQuery(
						'SELECT embeddingsVersion FROM shardLibraries WHERE libraryID=?',$libraryID,$shard) : null;
					Zotero_DB::query('INSERT INTO libraryEmbeddingModels (libraryID,modelVersion,indexCacheID,indexTargetVersion,generationPriority) VALUES (?,?,?,?,?)
						ON DUPLICATE KEY UPDATE indexCacheID=?,indexTargetVersion=?,generationPriority=?',[$libraryID,$upgrade,$id,$target,$preparePriority,$id,$target,$preparePriority],$shard);
					if ($target === null) $prepare = $id;
				}
				elseif ((int)$candidate['generationPriority'] !== $preparePriority) {
					Zotero_DB::query('UPDATE libraryEmbeddingModels SET generationPriority=? WHERE libraryID=? AND modelVersion=?',
						[$preparePriority,$libraryID,$upgrade],$shard);
					if ($candidate['indexTargetVersion'] === null) $prepare = $candidate['indexCacheID'];
				}
				elseif ($renew && $candidate['indexTargetVersion'] === null) {
					// A lost queue hint leaves the same cache available for retry at the next demand refresh.
					$prepare = $candidate['indexCacheID'];
				}
			}
			Zotero_DB::commit();
		}
		catch (Throwable $e) {
			if (Zotero_DB::transactionInProgress()) Zotero_DB::rollback();
			throw $e;
		}
		// Release the library write lock before contacting SQS so a slow send cannot block item saves.
		foreach ($retired as $version => $id) self::retireCache($libraryID,(int)$version,$id);
		// Start full scans here. The same search requests incremental work in requestIndexing().
		if (($cold || $reprioritized) && !isset($rows[$model]['coveredLibraryVersion'])
				&& Zotero_LibraryEmbeddingModels::sendProcessingHint($libraryID,$model,$priority,0,$head) === 'unavailable') {
			// A failed generation send still leaves retained hits available to search.
			$cache = $current['indexCacheID'] ?? null;
		}
		if ($prepare !== null) {
			// The upgrade pass pins its own publication target for this cache.
			Zotero_LibraryEmbeddingModels::sendProcessingHint($libraryID,$upgrade,$preparePriority,0,$head,indexCacheID: $prepare);
		}
		return ['modelVersion'=>$model,'cacheID'=>$cache];
	}

	// SQL has already detached this cache. A failed send can leave documents in ES.
	// Cleanup targets the old cache ID so a rebuilt cache survives.
	public static function retireCache($libraryID,$model,$cache) {
		try {
			self::sendIndexing(['libraryID'=>$libraryID,'modelVersion'=>$model,'retiredCacheID'=>$cache]);
		}
		catch (Throwable $e) {
			Z_Core::logError('Search cache retirement hint failed: ' . get_class($e));
		}
	}

	// Called under the library lock. Retain the real search demand this cache borrowed from A.
	public static function detachCache($libraryID,$row,$searchDemand,$shard) {
		$lastDemand = max((int)$row['searchDemand'],(int)$searchDemand);
		Zotero_DB::query('UPDATE libraryEmbeddingModels SET indexSelected=NULL,indexCacheID=NULL,indexEmbeddingsVersion=0,
			indexTargetVersion=NULL,indexLastDemand=FROM_UNIXTIME(?) WHERE libraryID=? AND modelVersion=?',
			[$lastDemand ?: null,$libraryID,$row['modelVersion']],$shard);
	}

	// The library clock advances for every model. A publication for B cannot make A partial.
	private static function pendingPublicationsSQL() {
		$pending = 'WHERE E.libraryID=M.libraryID AND E.modelVersion=M.modelVersion AND E.embeddingsVersion>M.indexEmbeddingsVersion';
		return "(EXISTS (SELECT 1 FROM itemEmbeddings E $pending)
			OR EXISTS (SELECT 1 FROM itemAttachmentEmbeddings E $pending))";
	}

	private static function cacheCaughtUp($libraryID, $model, $cache, $shard) {
		return (bool)Zotero_DB::valueQuery("SELECT M.coveredLibraryVersion IS NOT NULL
			AND NOT EXISTS (SELECT 1 FROM items I WHERE I.libraryID=M.libraryID AND I.version>M.coveredLibraryVersion)
			AND NOT " . Zotero_LibraryEmbeddingModels::pendingUploadsSQL() . "
			AND NOT " . self::pendingPublicationsSQL() . " FROM libraryEmbeddingModels M
			WHERE M.libraryID=? AND M.modelVersion=? AND M.indexCacheID=?", [$libraryID,$model,$cache], $shard);
	}

	// Wake the indexer at turn end. If publication committed but the send failed, an empty
	// replay must still wake it. A finished preparation may need promotion with no new vectors.
	public static function finishProcessingTurn($libraryID, $model) {
		if ((Z_CONFIG::$SEMANTIC_INDEXING_QUEUE_URL ?? '') === '') return;
		$shard = Zotero_LibraryEmbeddingModels::findShard($libraryID);
		if ($shard === false) return;
		$rows = Zotero_LibraryEmbeddingModels::rows($libraryID,$shard);
		$row = $rows[$model] ?? null;
		if (!$row || !Zotero_LibraryEmbeddingModels::searchActive($rows,$row)) return;
		$needed = Zotero_DB::valueQuery('SELECT (M.indexSelected IS NULL AND M.indexTargetVersion IS NOT NULL)
			OR ' . self::pendingPublicationsSQL() . ' FROM libraryEmbeddingModels M
			WHERE M.libraryID=? AND M.modelVersion=? AND M.indexCacheID=?', [$libraryID,$model,$row['indexCacheID']], $shard);
		if (!$needed) return;
		try {
			self::sendIndexing(['libraryID'=>$libraryID,'modelVersion'=>$model]);
		}
		catch (Exception $e) {
			throw new HTTPException('Search indexing queue unavailable',503,$e);
		}
	}

	private static function maybePromote($libraryID,$model,$cache) {
		if ($model !== Zotero_LibraryEmbeddingModels::upgradeTarget($libraryID)) return;
		$shard = Zotero_Shards::getByLibraryID($libraryID);
		// Query readiness is checked ahead of the library transaction. Serving hosts must share model definitions.
		if (!self::queryModelReady($model) || $model !== Zotero_LibraryEmbeddingModels::upgradeTarget($libraryID)) return;
		Zotero_DB::beginTransaction();
		try {
			Zotero_LibraryEmbeddingModels::lockLibrary($libraryID, $shard);
			$rows = Zotero_LibraryEmbeddingModels::rows($libraryID,$shard,true);
			$old = Zotero_LibraryEmbeddingModels::selected($rows);
			$new = $rows[$model] ?? null;
			if (!isset(Z_CONFIG::$EMBEDDING_MODELS[$model]) || !$old || !$new || $new['indexSelected'] || $new['indexCacheID'] !== $cache
					|| !Zotero_LibraryEmbeddingModels::searchActive($rows,$new)) { Zotero_DB::commit(); return; }
			// Use B's fixed baseline target so later edits and uploads cannot postpone the switch.
			if ($new['indexTargetVersion'] === null || (int)$new['indexEmbeddingsVersion'] < (int)$new['indexTargetVersion']) {
				Zotero_DB::commit();
				return;
			}
			Zotero_DB::query('UPDATE libraryEmbeddingModels SET indexSelected=NULL,indexCacheID=NULL,indexEmbeddingsVersion=0,indexTargetVersion=NULL WHERE libraryID=? AND modelVersion=?',[$libraryID,$old['modelVersion']],$shard);
			// Demand follows the selected cache. Switching models must not manufacture a new search.
			Zotero_DB::query('UPDATE libraryEmbeddingModels B JOIN libraryEmbeddingModels A ON A.libraryID=B.libraryID '
				. 'SET B.indexSelected=1,B.indexTargetVersion=NULL,B.indexLastDemand=A.indexLastDemand WHERE A.modelVersion=? AND B.libraryID=? AND B.modelVersion=?',
				[$old['modelVersion'], $libraryID, $model], $shard);
			Zotero_DB::commit();
		}
		catch (Throwable $e) { Zotero_DB::rollback(); throw $e; }
		self::retireCache($libraryID,(int)$old['modelVersion'],$old['indexCacheID']);
	}

	public static function requestIndexing($libraryID) {
		$queue = Z_CONFIG::$SEMANTIC_INDEXING_QUEUE_URL ?? '';
		if ($queue === '' && empty(Z_CONFIG::$SEMANTIC_PROCESSOR_QUEUE_URLS)) return;
		try {
			self::validateIndexingConfig();
			$shard = Zotero_Shards::getByLibraryID($libraryID);
			$rows = Zotero_LibraryEmbeddingModels::rows($libraryID,$shard,checkPending: true);
			$models = array_filter($rows,fn($r) => Zotero_LibraryEmbeddingModels::searchActive($rows,$r));
			if (!$models) return;
			$interval = Z_CONFIG::$SEMANTIC_SEARCH_REQUEST_INTERVAL;
			if (!is_int($interval) || $interval < 1 || $interval > 3600) throw new Exception('Invalid Indexing request interval configuration');
			// A newly attached cache needs its own first wake, even inside the old throttle window.
			$key = 'semantic-indexing:{' . $libraryID . '}:' . implode('-', array_column($models, 'indexCacheID'));
			try {
				$redis = Z_Redis::get();
				if ($redis && !$redis->set($key, 1, ['nx', 'ex' => $interval])) {
					return;
				}
			}
			catch (Throwable $e) {
				Z_Core::logError('Search indexing throttle unavailable: ' . get_class($e));
				$redis = null;
			}
			// Send catch-ups for both models before an indexing queue failure can interrupt recovery.
			foreach ($models as $target => $row) {
				$covered = $row['coveredLibraryVersion'];
				// TODO: If the initial SQS send failed, the next online search should retry from zero.
				// Coverage is also NULL during a running first scan, so coalesce retries per library and model.
				if ($covered === null || (!$row['indexSelected'] && $row['indexTargetVersion'] === null)) continue;
				if ($row['hasPending'] || (!$row['covered'] && Zotero_DB::valueQuery(
						'SELECT 1 FROM items WHERE libraryID=? AND version>? LIMIT 1',[$libraryID,$covered],$shard))) {
					Zotero_LibraryEmbeddingModels::sendProcessingHint($libraryID,$target,$row['generationPriority'],(int)$covered,(int)$row['head']);
				}
			}
			if ($queue === '') return;
			foreach ($models as $target => $row) {
				self::sendIndexing(['libraryID'=>$libraryID,'modelVersion'=>$target]);
			}
		}
		catch (Throwable $e) {
			if (isset($redis, $key)) {
				try {
					// An expired/replaced reservation can cause only an extra idempotent hint.
					$redis->del($key);
				}
				catch (Throwable $ignored) {
				}
			}
			Z_Core::logError('Search indexing request failed: ' . get_class($e));
		}
	}

	// A receipt follows visible ES writes, including all chunks of an attachment. Match both
	// cache ID and prior position so delayed acknowledgements cannot advance a rebuilt cache.
	private static function acknowledge($libraryID, $model, $receipt) {
		if (!is_object($receipt) || count((array) $receipt) !== 5
				|| array_diff(array_keys((array) $receipt), ['libraryID','modelVersion','cacheID','from','to'])
				|| ($receipt->libraryID ?? null) !== $libraryID || ($receipt->modelVersion ?? null) !== $model || !self::validCache($receipt->cacheID ?? null)) {
			throw new HTTPException('Invalid indexing acknowledgement', 400);
		}
		$from = self::integer($receipt->from ?? null, 0, 4294967295);
		$to = self::integer($receipt->to ?? null, 1, 4294967295);
		if ($to <= $from) throw new HTTPException('Nonadvancing indexing acknowledgement', 400);
		$shard = Zotero_Shards::getByLibraryID($libraryID);
		// The publication head is monotonic. Only the cache row needs a write lock for the receipt.
		$head = Zotero_DB::valueQuery('SELECT embeddingsVersion FROM shardLibraries WHERE libraryID=?', $libraryID, $shard);
		if ($head === false) throw new HTTPException('Library moving', 503);
		if ($to <= (int)$head) {
			Zotero_DB::query('UPDATE libraryEmbeddingModels SET indexEmbeddingsVersion=? WHERE libraryID=? '
				. 'AND modelVersion=? AND indexCacheID=? AND indexEmbeddingsVersion=?', [$to,$libraryID,$model,$receipt->cacheID,$from], $shard);
		}
	}
	private static function validCache($id) { return is_string($id) && preg_match('/^[0-9a-f]{32}$/D',$id); }

	private static function refresh($libraryID, $request) {
		if (!is_object($request) || array_keys((array) $request) !== ['itemKeys'] || !is_array($request->itemKeys)
				|| !$request->itemKeys || count($request->itemKeys) > 25) throw new HTTPException('Invalid refresh keys', 400);
		foreach ($request->itemKeys as $key) {
			if (!is_string($key) || !Zotero_ID::isValidKey($key)) throw new HTTPException('Invalid refresh key', 400);
		}
		if (Zotero_DB::transactionInProgress()) throw new LogicException('Refresh must own its snapshot');
		if (!Zotero_Libraries::exists($libraryID)) return ['status' => 'gone'];
		// Read surviving rows and the publication head together. Cleanup through 50 must preserve replacement 51.
		return self::snapshot($libraryID, function () use ($libraryID, $request) {
			$shard = Zotero_Shards::getByLibraryID($libraryID);
			$head = Zotero_DB::valueQuery('SELECT embeddingsVersion FROM shardLibraries WHERE libraryID=?', $libraryID, $shard);
			if ($head === false) throw new HTTPException('Library snapshot unavailable', 503);
			$items = [];
			foreach (['itemEmbeddings','itemAttachmentEmbeddings'] as $table) {
				$sql = "SELECT I.`key` AS itemKey,E.modelVersion,E.embeddingsVersion AS publicationVersion FROM $table E "
					. 'JOIN items I ON I.itemID=E.itemID AND I.libraryID=E.libraryID WHERE E.libraryID=? AND I.`key` IN ('
					. implode(',', array_fill(0, count($request->itemKeys), '?')) . ')';
				if ($table === 'itemAttachmentEmbeddings') $sql .= ' AND E.embeddingsVersion IS NOT NULL AND E.failureCode IS NULL';
				foreach (Zotero_DB::query($sql, array_merge([$libraryID], $request->itemKeys), $shard) ?: [] as $r) {
					$items[] = ['itemKey' => $r['itemKey'], 'modelVersion' => (int) $r['modelVersion'],
						'publicationVersion' => (int) $r['publicationVersion']];
				}
			}
			return ['status' => 'refresh', 'head' => (int) $head, 'items' => $items];
		});
	}

	// Accept an optional acknowledgement, then return the next bounded publication page.
	public static function indexing($libraryID, $body) {
		if (is_object($body) && property_exists($body, 'refresh')) {
			if (array_keys((array) $body) !== ['refresh']) throw new HTTPException('Invalid refresh request', 400);
			return self::refresh($libraryID, $body->refresh);
		}
		$model = self::integer($body->modelVersion ?? null,1,4294967295);
		if (isset($body->checkCache)) {
			if (!self::validCache($body->checkCache) || count((array)$body)!==2) throw new HTTPException('Invalid cache check',400);
			$shard = Zotero_LibraryEmbeddingModels::findShard($libraryID);
			if ($shard === false) return ['status'=>'gone'];
			$match = Zotero_DB::valueQuery('SELECT EXISTS(SELECT 1 FROM libraryEmbeddingModels M WHERE M.libraryID=L.libraryID AND M.modelVersion=? AND M.indexCacheID=?) FROM shardLibraries L WHERE L.libraryID=?',[$model,$body->checkCache,$libraryID],$shard);
			if ($match === false) throw new HTTPException('Library moving',503);
			return ['status'=>$match ? 'attached' : 'detached'];
		}
		if (array_diff(array_keys((array)$body), ['modelVersion','limit','acknowledgement','maxResponseBytes'])) throw new HTTPException('Invalid indexing request',400);
		if (!Zotero_Libraries::exists($libraryID)) return ['status'=>'stop'];
		$limit = self::integer($body->limit ?? null,1,25);
		$maxBytes = self::integer($body->maxResponseBytes ?? null,1024,67108864);
		if (!isset(Z_CONFIG::$EMBEDDING_MODELS[$model])) return ['status'=>'stop'];
		if (isset($body->acknowledgement)) self::acknowledge($libraryID,$model,$body->acknowledgement);
		// A later publication may be unreadable or slow. Check the fixed target before loading that page.
		$shard = Zotero_Shards::getByLibraryID($libraryID);
		$promotable = Zotero_DB::valueQuery('SELECT indexCacheID FROM libraryEmbeddingModels WHERE libraryID=? AND modelVersion=?
			AND indexSelected IS NULL AND indexCacheID IS NOT NULL AND indexEmbeddingsVersion>=indexTargetVersion',[$libraryID,$model],$shard);
		if ($promotable) self::maybePromote($libraryID,$model,$promotable);
		return self::snapshot($libraryID,function () use ($libraryID,$model,$limit,$maxBytes) {
			$state = self::state($libraryID,$model);
			if ($state['status'] !== 'index') return $state;
			$from = $state['from'];
			$shard = Zotero_Shards::getByLibraryID($libraryID);
			$head = (int) Zotero_DB::valueQuery('SELECT embeddingsVersion FROM shardLibraries WHERE libraryID=?', $libraryID, $shard);
			if ($head < $from) throw new HTTPException('Publication rewind requires drained maintenance', 503);
			if (!$state['selected'] && $state['target'] !== null && $from < $state['target']) $head = min($head,$state['target']);
			$rows = Zotero_ItemEmbeddings::publishedPage($libraryID, [$model], $from, $head, $limit + 1);
			$more = count($rows) > $limit;
			$rows = array_slice($rows, 0, $limit);
			// Resolve attachment references in batches. Load full item JSON only as the page fills.
			$attachments = [];
			foreach ($rows as $row) {
				if ($row['eligible'] && (int)$row['kind'] === 1 && $row['failureCode'] === null) {
					$attachments[] = $row;
				}
			}
			$references = Zotero_AttachmentEmbeddings::publishedReferences($attachments, $model);
			$nonempty = array_filter($references, fn($ref) => $ref['artifact'] !== null);
			$sdtKeys = Zotero_SdtFiles::indexingKeys(array_column($nonempty, 'sourceHash'));

			$items = [];
			$bytes = self::INDEXING_ENVELOPE_BYTES;
			$to = $from;
			foreach ($rows as $row) {
				$model = (int)$row['modelVersion'];
				$version = (int)$row['embeddingsVersion'];
				$isItem = (int)$row['kind'] === 0;
				$reference = $references[$row['itemID']] ?? null;
				if (!$isItem && $row['eligible'] && $row['failureCode'] === null && $reference === null) throw new HTTPException('Current attachment reference unavailable',503);
				if (!$row['eligible'] || (!$isItem && $reference === null)) {
					$to = $version;
					continue;
				}
				$item = ['kind' => $isItem ? 'item' : 'attachment', 'modelVersion' => $model,
					'itemKey' => $row['key'], 'publicationVersion' => $version];
				if ($isItem) {
					$item['vector'] = Zotero_ItemEmbeddings::decodeVector($row['vector'], Zotero_ItemEmbeddings::getTarget($model)['dimensions']);
					if ($item['vector'] !== null) $item['data'] = Zotero_ItemEmbeddings::getItemData($row);
				}
				else {
					$item += $reference;
					if ($item['artifact'] !== null) {
						$key = $sdtKeys[$item['sourceHash']] ?? null;
						if ($key === null) {
							if ($to === $from) throw new HTTPException('Missing SDT for published attachment',503);
							$more = true;
							break;
						}
						$item['sdtKey'] = $key;
					}
				}
				$size = strlen(json_encode($item, Zotero_ItemEmbeddings::PAGE_JSON_FLAGS)) + 1;
				if ($bytes + $size > $maxBytes) {
					if ($to === $from) throw new HTTPException('Indexing response limit is too small for one result', 413);
					$more = true;
					break;
				}
				$items[] = $item;
				$bytes += $size;
				$to = $version;
			}
			// If publications 41–45 all belong to model B, model A can advance from 40 to 45 without an ES write.
			if (!$more) $to = $head;
			return ['status'=>'index','cacheID'=>$state['indexCacheID'],'items'=>$items,
				'acknowledgement'=>$to > $from ? (object) ['libraryID'=>$libraryID,'modelVersion'=>$model,'cacheID'=>$state['indexCacheID'],'from'=>$from,'to'=>$to] : null];
		});
	}

	// Keep shard reads consistent, including item JSON loaded after the publication-page query.
	private static function snapshot($libraryID, $read) {
		if (Zotero_DB::transactionInProgress() || Zotero_DB::isReadSnapshotActive()) throw new LogicException('Search reads own their snapshot');
		Zotero_DB::query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ', false, Zotero_Shards::getByLibraryID($libraryID));
		Zotero_DB::beginTransaction();
		try {
			$result = $read();
			Zotero_DB::commit();
			return $result;
		}
		catch (Throwable $e) {
			Zotero_DB::rollback();
			throw $e;
		}
	}

	private static function collectionIDs($libraryID, $collectionKeys) {
		if (!is_array($collectionKeys) || !array_is_list($collectionKeys) || count($collectionKeys) > self::MAX_COLLECTION_KEYS) {
			throw new HTTPException('Invalid collection keys', 400);
		}
		foreach ($collectionKeys as $key) {
			if (!is_string($key) || !Zotero_ID::isValidKey($key)) throw new HTTPException('Invalid collection key', 400);
		}
		$collectionKeys = array_values(array_unique($collectionKeys));
		if (!$collectionKeys) return [];
		$shard = Zotero_Shards::getByLibraryID($libraryID);
		$ids = Zotero_DB::columnQuery('SELECT C.collectionID FROM collections C WHERE C.libraryID=? AND C.`key` IN ('
			. implode(',', array_fill(0, count($collectionKeys), '?')) . ') '
			. 'AND NOT EXISTS (SELECT 1 FROM deletedCollections D WHERE D.collectionID=C.collectionID)',
			array_merge([$libraryID], $collectionKeys), $shard) ?: [];
		if (count($ids) !== count($collectionKeys)) throw new HTTPException('Collection unavailable in this library', 400);
		return $ids;
	}

	// Resolve current top-level collection membership, including notes and annotations.
	private static function collectionItemKeys($libraryID, $collectionIDs, $modelVersion, $candidateKeys = null, $includeNotes = true) {
		if (!$collectionIDs || $candidateKeys === []) return [];
		$where = ' WHERE CI.collectionID IN (' . implode(',', array_fill(0, count($collectionIDs), '?')) . ') AND I.libraryID=? '
			. 'AND NOT EXISTS (SELECT 1 FROM deletedCollections D WHERE D.collectionID=CI.collectionID) '
			. 'AND NOT EXISTS (SELECT 1 FROM deletedItems D WHERE D.itemID=I.itemID '
			. 'OR D.itemID=T.topLevelItemID OR D.itemID=AN.parentItemID) '
			. 'AND (EXISTS (SELECT 1 FROM itemEmbeddings E WHERE E.itemID=I.itemID AND E.modelVersion=? AND E.vector IS NOT NULL) '
			. 'OR EXISTS (SELECT 1 FROM itemAttachmentEmbeddings E WHERE E.itemID=I.itemID AND E.modelVersion=?
				AND E.embeddingsVersion IS NOT NULL AND E.failureCode IS NULL))';
		$args = array_merge($collectionIDs, [$libraryID,$modelVersion,$modelVersion]);
		if (!$includeNotes) $where .= ' AND I.itemTypeID<>' . Zotero_ItemTypes::getID('note');
		if ($candidateKeys !== null) {
			$where .= ' AND I.`key` IN (' . implode(',', array_fill(0, count($candidateKeys), '?')) . ')';
			$args = array_merge($args, $candidateKeys);
		}
		$sql = 'SELECT DISTINCT I.`key` FROM items I '
			. 'LEFT JOIN itemTopLevel T ON T.itemID=I.itemID '
			. 'LEFT JOIN itemAnnotations AN ON AN.itemID=I.itemID '
			. 'JOIN collectionItems CI ON CI.itemID=COALESCE(T.topLevelItemID,I.itemID)'
			. $where . ' LIMIT ' . (self::MAX_SCOPE_ITEMS + 1);
		$keys = Zotero_DB::columnQuery($sql, $args, Zotero_Shards::getByLibraryID($libraryID)) ?: [];
		if (count($keys) > self::MAX_SCOPE_ITEMS) throw new HTTPException('Collection scope exceeds item limit', 413);
		return $keys;
	}

	// After ranking, recheck collection scope, trash and publication. An item can rank on its old
	// vector, so return its key for current metadata. Passage text and anchors require a matching file hash.
	public static function validateHits($libraryID, $modelVersion, $hits, $collectionKeys = null, $includeNotes = true) {
		$hits = array_values(array_filter($hits, fn($hit) => is_array($hit)
			&& in_array($hit['kind'] ?? null, ['item', 'chunk'], true)
			&& is_string($hit['itemKey'] ?? null) && Zotero_ID::isValidKey($hit['itemKey'])));
		if ($collectionKeys !== null) {
			$collectionIDs = self::collectionIDs($libraryID, $collectionKeys);
			$keys = array_column($hits, 'itemKey');
			$allowed = array_flip(self::collectionItemKeys($libraryID, $collectionIDs, $modelVersion, array_values(array_unique($keys)), $includeNotes));
			$hits = array_values(array_filter($hits, fn($hit) => isset($allowed[$hit['itemKey'] ?? ''])));
		}
		$current = [];
		foreach (['items', 'chunks'] as $kind) {
			$keys = [];
			foreach ($hits as $hit) {
				if ($hit['kind'] === ($kind === 'items' ? 'item' : 'chunk')) $keys[] = $hit['itemKey'];
			}
			$keys = array_values(array_unique($keys));
			if (!$keys) continue;
			$where = 'AND I.`key` IN (' . implode(',', array_fill(0, count($keys), '?')) . ') '
				. 'AND NOT EXISTS (SELECT 1 FROM deletedItems D WHERE D.itemID=I.itemID OR D.itemID=T.topLevelItemID)';
			if ($kind === 'items') {
				$where .= ' AND NOT EXISTS (SELECT 1 FROM deletedItems D WHERE D.itemID=AN.parentItemID)';
				if (!$includeNotes) $where .= ' AND I.itemTypeID<>' . Zotero_ItemTypes::getID('note');
			}
			if ($kind === 'chunks') $where .= ' AND NOT EXISTS (SELECT 1 FROM deletedItems D WHERE D.itemID=A.sourceItemID)';
			$rows = Zotero_ItemEmbeddings::publishedRows($libraryID, $modelVersion, $kind, $where, $keys);
			$files = [];
			if ($kind === 'chunks') $rows = array_filter($rows, fn($row) => $row['failureCode'] === null);
			if ($kind === 'chunks' && $rows) {
				$ids = array_values(array_unique(array_column($rows, 'storageFileID')));
				$files = Zotero_DB::query('SELECT storageFileID,hash FROM storageFiles WHERE storageFileID IN ('
					. implode(',', array_fill(0, count($ids), '?')) . ')', $ids);
				$files = array_column($files ?: [], 'hash', 'storageFileID');
			}
			foreach ($rows as $row) {
				$binding = ['publicationVersion' => (int) $row['embeddingsVersion']];
				if ($kind === 'chunks') {
					if (!isset($files[$row['storageFileID']])) continue;
					$binding['sourceHash'] = strtolower($files[$row['storageFileID']]);
				}
				$current[$kind][$row['key']] = $binding;
			}
		}
		$valid = [];
		foreach ($hits as $hit) {
			$kind = $hit['kind'] === 'item' ? 'items' : 'chunks';
			$r = $current[$kind][$hit['itemKey']] ?? null;
			if (!$r || ($hit['libraryID'] ?? null) !== $libraryID || ($hit['modelVersion'] ?? null) !== $modelVersion
					|| ($hit['publicationVersion'] ?? null) !== $r['publicationVersion']) continue;
			if ($kind === 'items') {
				$valid[] = ['itemKey' => $hit['itemKey']];
			}
			elseif (($hit['sourceHash'] ?? null) === $r['sourceHash'] && is_array($hit['anchor'] ?? null)) {
				$valid[] = ['itemKey' => $hit['itemKey'], 'sourceHash' => $r['sourceHash'], 'anchor' => $hit['anchor']];
			}
		}
		return $valid;
	}

	protected static function http($body) {
		$timeout = Z_CONFIG::$SEMANTIC_SEARCH_TIMEOUT_MS;
		$url = rtrim(Z_CONFIG::$SEMANTIC_SEARCH_URL, '/') . '/search';
		$ch = curl_init($url);
		$data = '';
		$headers = ['Content-Type: application/json'];
		curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($body, JSON_THROW_ON_ERROR), CURLOPT_HTTPHEADER => $headers,
			CURLOPT_TIMEOUT_MS => $timeout,
			CURLOPT_WRITEFUNCTION => function ($ch, $chunk) use (&$data) {
				if (strlen($data) + strlen($chunk) > self::MAX_RESPONSE_BYTES) return 0;
				$data .= $chunk;
				return strlen($chunk);
			}]);
		$ok = curl_exec($ch);
		$status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
		if ($ok === false || $status < 200 || $status >= 300) throw new HTTPException('Semantic search backend is unavailable', 503);
		try {
			return json_decode($data, true, 512, JSON_THROW_ON_ERROR);
		}
		catch (JsonException $e) {
			throw new HTTPException('Invalid search response', 503);
		}
	}

	public static function search($libraryID, $query, $limit, $collectionKeys = null, $includeNotes = true) {
		if (!is_string($query) || strlen($query) > 4096 || !preg_match('/[^\s\p{Z}\x{FEFF}]/u', $query)) {
			throw new HTTPException('Invalid semantic query', 400);
		}
		self::integer($limit, 1, 25);
		// Validate collection keys before their use can create or renew search demand.
		$collectionIDs = $collectionKeys === null ? null : self::collectionIDs($libraryID, $collectionKeys);
		$selection = self::recordSearch($libraryID);
		$version = $selection['modelVersion'];
		if ($selection['cacheID'] === null) throw new HTTPException('Search cache is unavailable', 503);
		self::requestIndexing($libraryID);
		// Sample the serving model before retrieval. Generation coverage and ES visibility can
		// lag independently. Return valid hits while partial.
		$shard = Zotero_Shards::getByLibraryID($libraryID);
		$partial = !self::cacheCaughtUp($libraryID,$version,$selection['cacheID'],$shard);
		$itemKeys = $collectionIDs === null ? null : self::collectionItemKeys($libraryID, $collectionIDs, $version, null, $includeNotes);
		if ($itemKeys === []) return ['partial'=>$partial,'items'=>[]];
		$request = ['libraryID' => $libraryID, 'modelVersion' => $version, 'text' => $query,'cacheID'=>$selection['cacheID'],'includeNotes'=>$includeNotes];
		if ($itemKeys !== null) $request['itemKeys'] = $itemKeys;
		$found = static::http($request);
		if (!is_array($found) || !in_array($found['state'] ?? null, ['preparing','available'], true)
				|| !is_array($found['candidates'] ?? null) || !array_is_list($found['candidates'])
				|| count($found['candidates']) > 1000) throw new HTTPException('Invalid search response', 503);
		if ($found['state'] === 'preparing') throw new HTTPException('Search cache is unavailable', 503);
		$items = self::snapshot($libraryID,
			fn() => array_slice(self::validateHits($libraryID, $version, $found['candidates'], $collectionKeys, $includeNotes), 0, $limit));
		return ['partial' => $partial, 'items' => $items];
	}
}
