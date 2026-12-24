<?php

/**
 * One shard row per regular item, note or annotation and model. A NULL vector publishes empty
 * input so consumers can clear an earlier vector. A missing row has no published outcome.
 * Source edits use the ordinary library clock. Publication uses embeddingsVersion so a backfill
 * cannot invalidate a client's metadata upload or keep its metadata sync chasing a moving head.
 */

class Zotero_ItemEmbeddings {
	// Reading published results requires valid model definitions, even when processing infrastructure is disabled.
	public static function validateModelConfig() {
		$models = Z_CONFIG::$EMBEDDING_MODELS;
		if (!is_array($models) || count($models) > 32) throw new Exception('Invalid embedding model definitions');
		foreach ($models as $version => $model) {
			if (!is_int($version) || $version < 1 || $version > 4294967295 || !is_array($model)
					|| (array_key_exists('advertised',$model) && !is_bool($model['advertised']))
				|| !is_string($model['modelId'] ?? null) || !preg_match('~^[\w.-]+/[\w.-]+$~D', $model['modelId'])
					|| !is_string($model['revision'] ?? null) || !preg_match('/^[a-f0-9]{40}$/D', $model['revision'])) {
				throw new Exception('Invalid embedding model definition');
			}
			if (!is_int($model['dimensions'] ?? null) || ($model['dimensions'] ?? null) < 1 || ($model['dimensions'] ?? null) > 8192) throw new Exception('Invalid Embedding dimensions configuration');
		}
	}

	const MAX_ITEMS = 100;
	const FEED_MAX_ROWS = 500;
	private const MAX_NOTE_TEXT_BYTES = 65536;
	private const FEED_MAX_BYTES = 1048576;
	// Both private paging endpoints measure and send the same UTF-8 representation.
	const PAGE_JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR;

	private static function encodeVector($values, $dimensions) {
		if (!is_array($values) || count($values) !== $dimensions) throw new HTTPException('Invalid embedding candidate', 400);
		foreach ($values as $value) {
			if (!is_int($value) && !is_float($value)) throw new HTTPException('Invalid embedding vector', 400);
		}
		$bytes = pack('g*', ...$values);
		$nonzero = false;
		// Float32 conversion can overflow to infinity or turn every component into zero.
		foreach (unpack('g*', $bytes) as $value) {
			if (!is_finite($value)) throw new HTTPException('Invalid embedding vector', 400);
			$nonzero = $nonzero || $value != 0;
		}
		if (!$nonzero) throw new HTTPException('Zero embedding vector', 400);
		return $bytes;
	}

	// Decode little-endian float32 and reset unpack()'s one-based keys so JSON contains an array.
	public static function decodeVector($bytes, $dimensions) {
		if ($bytes === null) return null; // Published successful empty outcome.
		if (strlen($bytes) !== $dimensions * 4) throw new UnexpectedValueException('Invalid stored embedding length');
		return array_values(unpack('g*', $bytes));
	}

	public static function validateModelVersion($version) {
		if (!is_int($version) || !isset(Z_CONFIG::$EMBEDDING_MODELS[$version])) throw new HTTPException('Unsupported embedding model',400);
	}

	// Callers must validate the model version before reading its definition.
	public static function getTarget($version) {
		return ['modelVersion' => $version] + Z_CONFIG::$EMBEDDING_MODELS[$version];
	}

	// Queued work can outlive its model definition; null tells the worker to discard it.
	public static function getProcessingTarget($modelVersion) {
		if (!is_int($modelVersion) || $modelVersion < 1 || $modelVersion > 4294967295) throw new HTTPException('Invalid model version',400);
		if (!isset(Z_CONFIG::$EMBEDDING_MODELS[$modelVersion])) return null;
		return self::getTarget($modelVersion);
	}

	// Use ordinary serialization with a fresh object, avoiding stale fields in the request cache.
	public static function getItemData($row) {
		$item = new Zotero_Item;
		$item->libraryID = $row['libraryID'];
		$item->id = $row['itemID'];
		$data = $item->toJSON(true, ['v'=>3], true);
		$data['version'] = (int)$data['version'];
		// TODO: Bound each item's searchable data so one oversized item can't block its library.
		if (($data['itemType'] ?? null) === 'note' && isset($data['note'])) {
			// Both note formats supply HTML. Compute and indexing share the readable text, including
			// paragraph breaks. The editable HTML and its sanitizer stay on the ordinary save path.
			$html = preg_replace('~<(?:br\b[^>]*|/(?:p|div|li|h[1-6]|tr))>~i', "\n", $data['note']);
			$text = trim(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
			$data['note'] = mb_strcut($text, 0, self::MAX_NOTE_TEXT_BYTES, 'UTF-8');
		}
		return $data;
	}

	// Search-hit validation supplies item-key and trash filters; these reads contain no vector payloads.
	public static function publishedRows($libraryID, $modelVersion, $kind, $where, $args) {
		$shard = Zotero_Shards::getByLibraryID($libraryID);
		if ($kind === 'items') {
			$sql = 'SELECT E.itemID,E.modelVersion,E.embeddingsVersion,'
				. 'I.libraryID,I.`key`,I.version '
				. 'FROM itemEmbeddings E JOIN items I ON I.itemID=E.itemID AND I.libraryID=E.libraryID '
				. 'LEFT JOIN itemTopLevel T ON T.itemID=I.itemID '
				. 'LEFT JOIN itemAnnotations AN ON AN.itemID=I.itemID '
				. 'WHERE E.libraryID=? AND E.modelVersion=? AND E.vector IS NOT NULL ';
		}
		else {
			$sql = 'SELECT E.itemID,E.modelVersion,E.embeddingsVersion,E.failureCode,I.`key`,I.version,F.storageFileID '
				. 'FROM itemAttachmentEmbeddings E JOIN items I ON I.itemID=E.itemID AND I.libraryID=E.libraryID '
				. 'JOIN itemAttachments A ON A.itemID=I.itemID JOIN storageFileItems F ON F.itemID=I.itemID '
				. 'LEFT JOIN itemTopLevel T ON T.itemID=I.itemID '
				. 'WHERE E.libraryID=? AND E.modelVersion=? AND E.embeddingsVersion IS NOT NULL AND I.itemTypeID=' . Zotero_ItemTypes::getID('attachment')
				. " AND A.linkMode IN ('IMPORTED_FILE','IMPORTED_URL') ";
		}
		return Zotero_DB::query($sql . $where, array_merge([$libraryID, $modelVersion], $args), $shard) ?: [];
	}

	// Distinct publication positions across both tables and all models let one number resume a page.
	// kind 0 carries a vector, kind 1 an attachment outcome.
	public static function publishedPage($libraryID, array $modelVersions, $since, $until, $limit) {
		if (!$modelVersions) return [];
		$shard = Zotero_Shards::getByLibraryID($libraryID);
		$ranges = [];
		$args = [];
		// Bound each table/model range before merging; only its earliest positions can fill this page.
		foreach ($modelVersions as $modelVersion) {
			foreach (['itemEmbeddings','itemAttachmentEmbeddings'] as $kind=>$table) {
				$ranges[] = "(SELECT itemID,modelVersion,embeddingsVersion,$kind AS kind FROM $table "
					. 'WHERE libraryID=? AND modelVersion=? AND embeddingsVersion>? AND embeddingsVersion<=? '
					. 'ORDER BY embeddingsVersion LIMIT ' . $limit . ')';
				array_push($args,$libraryID,$modelVersion,$since,$until);
			}
		}
		// Apply the global limit before loading payloads. LEFT JOINs keep ineligible positions for cursor progress.
		$sql = 'SELECT P.*,I.libraryID,I.`key`,I.itemTypeID,I.version,E.vector,AE.failureCode,F.storageFileID, '
			. '(I.itemID IS NOT NULL AND (P.kind=0 OR (I.itemTypeID=' . Zotero_ItemTypes::getID('attachment')
			. ' AND F.itemID IS NOT NULL))) AS eligible FROM ('
			. implode(' UNION ALL ',$ranges) . ' ORDER BY embeddingsVersion LIMIT ' . $limit . ') P '
			. 'LEFT JOIN items I ON I.itemID=P.itemID AND I.libraryID=? '
			. 'LEFT JOIN itemEmbeddings E ON P.kind=0 AND E.itemID=P.itemID AND E.modelVersion=P.modelVersion '
			. 'LEFT JOIN itemAttachmentEmbeddings AE ON P.kind=1 AND AE.itemID=P.itemID AND AE.modelVersion=P.modelVersion '
			. "LEFT JOIN itemAttachments A ON P.kind=1 AND A.itemID=P.itemID AND A.linkMode IN ('IMPORTED_FILE','IMPORTED_URL') "
			. 'LEFT JOIN storageFileItems F ON F.itemID=A.itemID ORDER BY P.embeddingsVersion';
		$args[] = $libraryID;
		return Zotero_DB::query($sql,$args,$shard) ?: [];
	}

	// Serves published changes within a fixed upper version for stable client pagination.
	public static function getChanges($libraryID, array $params, $includeNotes = true) {
		// HTTP query values are strings; model validation expects an integer.
		$modelVersion = $params['modelVersion'] ?? null;
		if (is_string($modelVersion) && preg_match('/^[1-9][0-9]{0,9}$/D', $modelVersion)) $modelVersion = (int) $modelVersion;
		self::validateModelVersion($modelVersion);
		$shardID = Zotero_Shards::getByLibraryID($libraryID);
		$target = self::getTarget($modelVersion);
		// Match the unsigned INT range used by publication counters in MySQL.
		$uint = function ($value) {
			if (!is_scalar($value) || !preg_match('/^(0|[1-9][0-9]{0,9})$/D', (string) $value)
					|| (float) $value > 4294967295) throw new HTTPException('Invalid embedding feed version', 400);
			return (int) $value;
		};
		$since = $uint($params['sinceEmbeddingsVersion'] ?? 0);
		$limit = $uint($params['limit'] ?? self::FEED_MAX_ROWS);
		if ($limit < 1 || $limit > self::FEED_MAX_ROWS) throw new HTTPException('Invalid embedding feed limit', 400);
		// Base64 carries little-endian float32. Desktop may pack it differently for local scoring.
		// Budget for the encoded vector plus 256 bytes per descriptor to bound the first sync's pages.
		$vectorBytes = $target['dimensions'] * 4;
		$maxRowBytes = 256 + 4 * intdiv($vectorBytes + 2, 3);
		$limit = min($limit, intdiv(self::FEED_MAX_BYTES - 2, $maxRowBytes));
		// If unread result 48 is replaced at 51 during a sync capped at 50, this sync omits it.
		// The next pull from 50 can deliver 51.
		$state = Zotero_DB::rowQuery('SELECT L.embeddingsVersion,M.coveredLibraryVersion FROM shardLibraries L '
			. 'LEFT JOIN libraryEmbeddingModels M ON M.libraryID=L.libraryID AND M.modelVersion=? WHERE L.libraryID=?',
			[$modelVersion,$libraryID], $shardID);
		if (!$state) throw new HTTPException('Library shard unavailable',503);
		$head = (int)$state['embeddingsVersion'];
		$snapshot = $uint($params['untilEmbeddingsVersion'] ?? $head);
		if (isset($params['untilEmbeddingsVersion']) && $since > $snapshot) {
			throw new HTTPException('Invalid embedding feed range', 400);
		}
		if ($since > $head || $snapshot > $head) {
			// A later request can reach a lagging replica. Retry with the same cursor.
			throw new HTTPException('Embedding feed head not yet available', 503);
		}

		// Include trashed items so restoring them can reuse the same publication. Desktop filters
		// search hits using current item type, access and trash state, including trashed parents.
		// Trim the lookahead row before resolving shared attachment artifacts.
		$rows=self::publishedPage($libraryID,[$modelVersion],$since,$snapshot,$limit+1);
		$more=count($rows)>$limit;
		$rows=array_slice($rows,0,$limit);
		$items=[];
		// Master holds shared file/artifact metadata; the shard holds library-owned outcomes.
		$attachments=Zotero_AttachmentEmbeddings::publishedReferences(
			array_filter($rows,fn($row)=>$row['eligible'] && (int)$row['kind']===1),$modelVersion);
		// An omitted item leaves its cached result alone and says nothing about queued work.
		// Ordinary metadata sync handles deletion.
		// Empty and failed outcomes keep their publication version so older responses cannot restore obsolete vectors.
		foreach ($rows as $row) {
			if (!$row['eligible']) continue;
			if (!$includeNotes && (int)$row['itemTypeID'] === Zotero_ItemTypes::getID('note')) continue;
			$kind=(int)$row['kind'];
			$item=['kind'=>$kind===0 ? 'item' : 'attachment','itemKey'=>$row['key'],
				'embeddingsVersion'=>(int)$row['embeddingsVersion']];
			if ($kind===0) {
				// Regular items, notes and annotations stay searchable offline through local and synced
				// edits. Desktop accepts a newer publication even with unsynced changes. The source
				// version and input hash are server-side checks. A renamed item can match its old
				// title and show its current one. Ranking can stay stale if reprocessing stalls.
				$vector = $row['vector'];
				if ($vector !== null && strlen($vector) !== $vectorBytes) throw new UnexpectedValueException('Invalid stored embedding length');
				$item['vector'] = $vector === null ? null : base64_encode($vector);
			}
			else {
				$reference=$attachments[$row['itemID']] ?? null;
				if ($reference === null) {
					// The shard can publish before the master replica sees the file. Retry this page.
					throw new HTTPException('Published attachment file is unavailable', 503);
				}
				$item['sourceHash'] = $reference['sourceHash'];
				if (isset($reference['failureCode'])) {
					$item['failureCode'] = $reference['failureCode'];
				}
				else {
					$item['hasChunks'] = $reference['artifact'] !== null;
				}
			}
			$items[]=$item;
		}
		// Hidden notes consume positions. Follow the next link even on an empty page. Wider note
		// access or newly supported formats require a reread from zero to recover skipped results.
		// Commit the head with the final page once all outcomes and pending downloads are saved.
		// An interrupted walk replays from the last completed head.
		$last = $rows ? $rows[count($rows) - 1] : null;
		return ['modelVersion' => $modelVersion,
			'coveredLibraryVersion' => $state['coveredLibraryVersion'] === null ? null : (int)$state['coveredLibraryVersion'],
			'embeddingsVersion' => $snapshot, 'items' => $items,
			'nextSince' => $more ? (int)$last['embeddingsVersion'] : null];
	}


	// Validate both parts of a combined request before its import can commit.
	public static function validateDiscoveryRequest($body) {
		if (!is_object($body)) throw new HTTPException('Invalid discovery request',400);
		$pending = property_exists($body,'pendingAttachments');
		if ((!$pending || property_exists($body,'maxResponseBytes'))
				&& (!is_int($body->maxResponseBytes ?? null) || $body->maxResponseBytes < 1024 || $body->maxResponseBytes > 67108864)) {
			throw new HTTPException('Invalid discovery request',400);
		}
		if ($pending) {
			if ($body->pendingAttachments !== true || array_diff(array_keys((array)$body),
					['pendingAttachments','limit','afterItemID','maxResponseBytes'])
					|| !is_int($body->limit ?? null) || $body->limit < 1 || $body->limit > self::MAX_ITEMS) {
				throw new HTTPException('Invalid pending attachment request',400);
			}
			if (property_exists($body,'afterItemID')) {
				$id = $body->afterItemID;
				if (!is_string($id) || !preg_match('/^[1-9][0-9]{0,19}$/D',$id)
						|| (strlen($id) === 20 && strcmp($id,'18446744073709551615') > 0)) {
					throw new HTTPException('Invalid pending attachment position',400);
				}
			}
			return;
		}
		if (array_diff(array_keys((array)$body),
				['sinceVersion','upperVersion','after','maxItems','scanLimit','regularItems','maxResponseBytes'])
				|| !is_int($body->scanLimit ?? null) || $body->scanLimit < 1 || $body->scanLimit > 1000
				|| !is_int($body->sinceVersion ?? null) || $body->sinceVersion < 0 || $body->sinceVersion > 4294967295
				|| !is_int($body->maxItems ?? null) || $body->maxItems < 1 || $body->maxItems > self::MAX_ITEMS
				|| !is_bool($body->regularItems ?? null)) {
			throw new HTTPException('Invalid discovery request',400);
		}
		$upper = $body->upperVersion ?? 4294967295;
		if (!is_int($upper) || $upper < $body->sinceVersion || $upper > 4294967295) throw new HTTPException('Invalid source range',400);
		$after = $body->after ?? null;
		if ($after !== null && (!is_array($after) || count($after) !== 2 || !is_int($after[0]) || $after[0] <= $body->sinceVersion
				|| $after[0] > $upper || !is_string($after[1]) || !preg_match('/^[1-9][0-9]{0,19}$/D',$after[1]))) {
			throw new HTTPException('Invalid source position',400);
		}
	}

	// Publishing removes rows from the pending set. Read from the start each time so
	// uploads of older items are picked up too. After a service failure, skip past the
	// failed item for this pass only. Redelivery starts again without afterItemID.
	private static function pendingAttachments($libraryID, $model, $body, $shard) {
		$limit = $body->limit;
		if (isset($body->maxResponseBytes)) {
			// A 20-digit ID and an eight-character key fit in 64 bytes of JSON.
			$limit = min($limit, intdiv($body->maxResponseBytes - 128, 64));
		}
		// Start with the pending range. Otherwise MySQL can scan the whole library after a skipped item.
		$rows = Zotero_DB::query('SELECT CAST(E.itemID AS CHAR) AS itemID,I.`key` AS itemKey
			FROM itemAttachmentEmbeddings E FORCE INDEX (libraryModelVersion)
			STRAIGHT_JOIN items I ON I.itemID=E.itemID AND I.libraryID=E.libraryID
			WHERE E.libraryID=? AND E.modelVersion=? AND E.embeddingsVersion IS NULL AND E.itemID>CAST(? AS UNSIGNED)
			ORDER BY E.itemID LIMIT ' . $limit,[$libraryID,$model,$body->afterItemID ?? '0'],$shard);
		return ['items'=>$rows ?: []];
	}

	// Read the validated range in one snapshot, after any accompanying import has committed.
	public static function getItemsToProcess($libraryID, $model, $body) {
		$shard = Zotero_LibraryEmbeddingModels::getProcessingShard($libraryID,$model);
		if ($shard === null) return ['status'=>'discarded'];
		if (Zotero_DB::transactionInProgress() || Zotero_DB::isReadSnapshotActive()) throw new LogicException('Discovery owns its snapshot');
		if (isset($body->pendingAttachments)) return self::pendingAttachments($libraryID,$model,$body,$shard);
		$maxBytes = $body->maxResponseBytes;
		// Source versions and item JSON loaded later must describe the same database snapshot.
		Zotero_DB::query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ',false,$shard);
		Zotero_DB::beginTransaction();
		try {
			$state = Zotero_DB::rowQuery('SELECT L.version,M.coveredLibraryVersion,
				(M.indexCacheID IS NOT NULL AND M.indexSelected IS NULL AND M.indexTargetVersion IS NULL) AS preparing
				FROM shardLibraries L JOIN libraryEmbeddingModels M USING (libraryID) WHERE L.libraryID=? AND M.modelVersion=?', [$libraryID,$model],$shard);
			if (!$state) {
				Zotero_DB::commit();
				return ['status'=>'discarded'];
			}
			$head = (int)$state['version'];
			$since = $body->sinceVersion;
			$upper = $body->upperVersion ?? $head;
			if ($upper < $since || $upper > $head || ($body->after[0] ?? 0) > $upper) throw new HTTPException('Source range unavailable',503);
			$after = $body->after ?? null;
			// If edit 102 is queued before 101 and SQL coverage is 100, scan (100, 102] for both edits.
			// A continuation keeps its original range.
			// Edits during the first backfill keep their own ranges.
			// If that first scan was never queued, adding an item at version 101 leaves versions 1–100 unscanned.
			if (!$after && $state['coveredLibraryVersion'] !== null) {
				$covered = (int)$state['coveredLibraryVersion'];
				if ($since > 0) {
					$since = min($upper,$covered);
				}
				// Leave open-ended rescans alone. Search preparation must also find
				// late uploads before fixing the new index's target.
				elseif (isset($body->upperVersion) && $covered >= $upper && !$state['preparing']) {
					$since = $upper;
				}
			}
			$sql = 'SELECT I.itemID,I.libraryID,I.`key`,I.itemTypeID,I.version FROM items I '
				. 'WHERE I.libraryID=? AND I.version>? AND I.version<=?';
			$args = [$libraryID,$since,$upper];
			if ($after !== null) {
				$sql .= ' AND (I.version>? OR (I.version=? AND I.itemID>?))';
				array_push($args,$after[0],$after[0],$after[1]);
			}
			// Limit the source page before joining its one-to-one bindings; eligibility must not change scan progress.
			$sql = 'SELECT I.*,E.checkedItemVersion,E.embeddingsVersion,HEX(E.inputHash) AS inputHash,'
				. 'F.storageFileID,AE.embeddingsVersion AS published,AE.failureCode FROM ('
				. $sql . ' ORDER BY I.version,I.itemID LIMIT ' . ($body->scanLimit+1) . ') I '
				. 'LEFT JOIN itemEmbeddings E ON E.itemID=I.itemID AND E.modelVersion=? '
				. "LEFT JOIN itemAttachments A ON A.itemID=I.itemID AND A.linkMode IN ('IMPORTED_FILE','IMPORTED_URL') "
				. 'LEFT JOIN storageFileItems F ON F.itemID=A.itemID '
				. 'LEFT JOIN itemAttachmentEmbeddings AE ON AE.itemID=I.itemID AND AE.modelVersion=? '
				. 'ORDER BY I.version,I.itemID';
			$rows = Zotero_DB::query($sql,array_merge($args,[$model,$model]),$shard) ?: [];
			$more = count($rows) > $body->scanLimit;
			$rows = array_slice($rows,0,$body->scanLimit);
			// Repeated scans can revisit the same failed files many times. Check master once
			// per page so the worker only sees them again when it can adopt a shared result.
			$failed = array_filter($rows, fn($row) => $row['failureCode'] !== null && $row['storageFileID'] !== null);
			$completed = Zotero_AttachmentEmbeddings::completedFiles($failed, $model);
			$attachmentType = Zotero_ItemTypes::getID('attachment');
			$items = [];
			$bytes = 512; // Reserve response fields and the continuation cursor.
			$scanned = 0;
			$canConfirm = $since <= (int)$state['coveredLibraryVersion'];
			$regular = 0; // maxItems limits full item JSON; attachment jobs carry keys only.
			$last = null;
			foreach ($rows as $row) {
				$position = [(int) $row['version'],(string) $row['itemID']];
				$item = null;
				if ((int)$row['itemTypeID'] === $attachmentType && $row['storageFileID'] !== null
						&& ($row['published'] === null || ($row['failureCode'] !== null && isset($completed[$row['storageFileID']])))) {
					$item = ['kind'=>'attachment','itemKey'=>$row['key'],'position'=>$position];
				}
				elseif ($body->regularItems && (int)$row['itemTypeID'] !== $attachmentType && $row['checkedItemVersion'] === null) {
					// Unrelated edits can advance items.version while the check stays valid.
					// Relevant edits clear checkedItemVersion and keep the last published vector available.
					if ($regular === $body->maxItems) { $more = true; break; }
					$regular++;
					$item = ['kind'=>'item','itemKey'=>$row['key'],
						'data'=>self::getItemData($row),'position'=>$position];
					if ($row['embeddingsVersion'] !== null) {
						$item['expectedPublicationVersion'] = (int)$row['embeddingsVersion'];
						$item['inputHash'] = strtolower($row['inputHash']);
					}
				}
				// A worker without item inference may still compute attachments, but cannot attest to skipped text.
				if (!$body->regularItems && (int)$row['itemTypeID'] !== $attachmentType && $row['checkedItemVersion'] === null) $canConfirm = false;
				if ($item !== null) {
					$size = strlen(json_encode($item,self::PAGE_JSON_FLAGS)) + 1;
					if ($size > $maxBytes-512 && $last === null) throw new HTTPException('Discovery response limit is too small for one item',413);
					if ($bytes+$size > $maxBytes) { $more = true; break; }
					$items[] = $item;
					$bytes += $size;
				}
				// Skipped sources advance too; breaks above leave the first unreturned job for the next request.
				$scanned++;
				$last = $position;
			}
			Zotero_DB::commit();
			return ['sinceVersion'=>$since,'canConfirm'=>$canConfirm,'upperVersion'=>$upper,'scanned'=>$scanned,'items'=>$items,'nextCursor'=>$more ? $last : null];
		}
		catch (Throwable $e) {
			Zotero_DB::rollback();
			throw $e;
		}
	}
	// Lock once for the batch. A rejected or replayed result consumes no publication position.
	public static function importItems($libraryID, $modelVersion, $items, $page = null, &$confirmed = null): ?int {
		$confirmed = false;
		$shardID = Zotero_LibraryEmbeddingModels::getProcessingShard($libraryID,$modelVersion);
		if ($shardID === null) return null;
		$target = self::getTarget($modelVersion);
		if (!is_array($items) || count($items) > self::MAX_ITEMS) {
			throw new HTTPException('Invalid import items', 400);
		}
		// Reject a malformed batch before taking the library lock or publishing any of its results.
		$seen = [];
		$textKeys = [];
		$vectors = [];
		$attachments = [];
		foreach ($items as $item) {
			if (!is_object($item) || !is_string($item->itemKey ?? null)
					|| !Zotero_ID::isValidKey($item->itemKey)
					|| isset($seen[$item->itemKey])
					|| property_exists($item, 'modelVersion')
					|| (property_exists($item, 'expectedPublicationVersion')
						&& (!is_int($item->expectedPublicationVersion) || $item->expectedPublicationVersion < 1))) {
				throw new HTTPException('Invalid embedding candidate', 400);
			}
			$seen[$item->itemKey] = true;
			if (property_exists($item, 'sourceHash')) {
				if (property_exists($item, 'expectedPublicationVersion')) throw new HTTPException('Attachment publication replacement is not supported',400);
				if (property_exists($item,'failureCode') && (!is_int($item->failureCode) || $item->failureCode < 1 || $item->failureCode > 255 || !is_int($item->itemVersion ?? null) || $item->itemVersion < 0)) throw new HTTPException('Invalid attachment failure',400);
				$attachments[$item->itemKey] = $item;
				continue;
			}
			if (!is_int($item->itemVersion ?? null) || $item->itemVersion < 1) throw new HTTPException('Invalid embedding candidate', 400);
			if (!is_string($item->inputHash ?? null) || !preg_match('/^[a-f0-9]{64}$/D', $item->inputHash)) throw new HTTPException('Invalid input hash',400);
			$textKeys[] = $item->itemKey;
			if (property_exists($item,'reuse')) {
				if ($item->reuse !== true || !isset($item->expectedPublicationVersion) || property_exists($item,'vector')) {
					throw new HTTPException('Invalid reuse outcome',400);
				}
			}
			else {
				// An explicit recomputation may replace a vector under the same model and input hash.
				if (!property_exists($item,'vector')) throw new HTTPException('Missing embedding outcome',400);
				if (($item->vector === null) !== ($item->inputHash === hash('sha256',''))) throw new HTTPException('Empty input and vector disagree',400);
				$vectors[$item->itemKey] = $item->vector === null ? null : self::encodeVector($item->vector, $target['dimensions']);
			}
		}
		if (Zotero_DB::transactionInProgress()) throw new LogicException('Embedding import must own its transaction');
		// Resolve schema metadata before taking the library lock.
		$attachmentType = Zotero_ItemTypes::getID('attachment');
		$noteType = Zotero_ItemTypes::getID('note');
		$annotationType = Zotero_ItemTypes::getID('annotation');
		// READ COMMITTED avoids gap locks on missing embeddings that can deadlock imports for other libraries.
		Zotero_DB::query('SET TRANSACTION ISOLATION LEVEL READ COMMITTED', false, $shardID);
		Zotero_DB::beginTransaction();
		try {
			$version = Zotero_DB::valueQuery(
				'SELECT embeddingsVersion FROM shardLibraries WHERE libraryID=? FOR UPDATE', $libraryID, $shardID);
			if ($version === false) throw new HTTPException('Library not on expected shard', 503);
			$version = (int) $version;
			$initialVersion = $version;
			// Recheck the live model lease under the publication lock; the queued hint grants no authority.
			if (!Zotero_LibraryEmbeddingModels::canProcess($libraryID, $modelVersion, $shardID)) {
				Zotero_DB::rollback();
				return null;
			}
			$rows = $textKeys ? Zotero_DB::query('SELECT I.`key`,I.itemID,I.itemTypeID,I.version,E.embeddingsVersion,E.checkedItemVersion,'
				. 'HEX(E.inputHash) AS inputHash,E.vector IS NOT NULL AS hasVector,M.indexCacheID IS NOT NULL AS hasCache FROM items I '
				. 'JOIN libraryEmbeddingModels M ON M.libraryID=I.libraryID AND M.modelVersion=? '
				. 'LEFT JOIN itemEmbeddings E ON E.itemID=I.itemID AND E.modelVersion=M.modelVersion '
				. 'WHERE I.libraryID=? AND I.`key` IN (' . implode(',',array_fill(0,count($textKeys),'?')) . ') '
				. 'AND I.itemTypeID<>? '
				. 'FOR UPDATE OF I, E',
				array_merge([$modelVersion,$libraryID],$textKeys,[$attachmentType]), $shardID) : [];
			$rows = array_column($rows,null,'key');
			$adoptions = Zotero_AttachmentEmbeddings::adoptions($libraryID, $modelVersion, $shardID, $attachments, $attachmentType);
			$writes = [];
			$reused = [];
			foreach ($items as $item) {
				$key = $item->itemKey;
				if (isset($attachments[$key])) {
					if (!isset($adoptions[$key])) continue;
					[$itemID, $value] = $adoptions[$key];
					$table = 'itemAttachmentEmbeddings';
				}
				else {
					$row = $rows[$key] ?? null;
					if (!$row || (int) $row['version'] !== $item->itemVersion) continue;
					$previous = $row['embeddingsVersion'] === null ? null : (int) $row['embeddingsVersion'];
					// A replacement names its predecessor. If purge removed it, a late job cannot reinsert it.
					if ($previous !== ($item->expectedPublicationVersion ?? null)) continue;
					$itemID = $row['itemID'];
					if (isset($item->reuse)) {
						if ($row['checkedItemVersion'] !== null || strtolower($row['inputHash']) !== $item->inputHash) continue;
						// The hash covers the full input before truncation, including all keyword text for notes
						// and annotations. Making a word bold in a note leaves its text unchanged, so reuse is silent.
						// Correcting an author's spelling can leave the vector unchanged. With an attached ES cache,
						// republish the same vector to refresh the keywords. Desktop receives the same bytes again.
						$publish = $row['hasCache'] && $row['hasVector'] && !in_array((int)$row['itemTypeID'], [$noteType,$annotationType], true);
						$reused[] = [$itemID, $item->itemVersion, $publish ? ++$version : $previous];
						continue;
					}
					$value = $vectors[$key];
					$table = 'itemEmbeddings';
				}
				$record = [$itemID, $libraryID, $modelVersion, ++$version, $value];
				if ($table === 'itemEmbeddings') array_push($record, hex2bin($item->inputHash), $item->itemVersion);
				$writes[$table][] = $record;
			}
			if ($version > 4294967295) throw new RuntimeException('Cannot advance embeddings publication version');
			// Confirm retained rows together, without moving vector blobs through PHP or inserting missing rows.
			if ($reused) {
				$sql = 'UPDATE itemEmbeddings E JOIN (VALUES ' . implode(',',array_fill(0,count($reused),'ROW(CAST(? AS UNSIGNED),?,?)'))
					. ') AS R(itemID,checkedItemVersion,embeddingsVersion) ON E.itemID=R.itemID '
					. 'SET E.checkedItemVersion=R.checkedItemVersion,E.embeddingsVersion=R.embeddingsVersion WHERE E.modelVersion=?';
				Zotero_DB::query($sql, array_merge(array_merge(...$reused),[$modelVersion]), $shardID);
			}
			// Allocate in request order, then write each result family once under the same library lock.
			foreach ($writes as $table => $records) {
				$columns = $table === 'itemEmbeddings' ? ['vector','inputHash','checkedItemVersion'] : ['failureCode'];
				$sql = "INSERT INTO $table (itemID,libraryID,modelVersion,embeddingsVersion," . implode(',',$columns) . ') VALUES '
					. implode(',', array_fill(0, count($records), '(' . implode(',',array_fill(0,count($records[0]),'?')) . ')'))
					. ' AS new ON DUPLICATE KEY UPDATE embeddingsVersion=new.embeddingsVersion,'
					. implode(',',array_map(fn($c) => "$c=new.$c",$columns));
				Zotero_DB::query($sql, array_merge(...$records), $shardID);
			}
			if ($page !== null) $confirmed = self::confirmPage($libraryID,$modelVersion,$page,$version,$shardID,$attachmentType);
			if ($version !== $initialVersion) Zotero_DB::query(
				'UPDATE shardLibraries SET embeddingsVersion=? WHERE libraryID=?', [$version,$libraryID], $shardID);
			Zotero_DB::commit();
			return $version === $initialVersion ? null : $version;
		}
		catch (Throwable $e) {
			Zotero_DB::rollback();
			throw $e;
		}
	}

	// PHP checks this page's IDs. The worker carries earlier confirmations so only a completed,
	// contiguous metadata pass advances coverage. Pending uploads are independent.
	// After SQL purge or restore, discard old continuations and restart discovery from zero.
	private static function confirmPage($libraryID, $model, $page, $publication, $shard, $attachmentType) {
		if (!is_object($page) || array_diff(array_keys((array)$page),['sinceVersion','upperVersion','itemIDs','final','indexCacheID'])
				|| (isset($page->indexCacheID) && (!is_string($page->indexCacheID) || !preg_match('/^[a-f0-9]{32}$/D',$page->indexCacheID)))
				|| !is_int($page->sinceVersion ?? null) || $page->sinceVersion < 0
				|| !is_int($page->upperVersion ?? null) || $page->upperVersion < $page->sinceVersion
				|| !is_bool($page->final ?? null) || !is_array($page->itemIDs ?? null) || count($page->itemIDs)>1000) {
			throw new HTTPException('Invalid coverage page',400);
		}
		foreach ($page->itemIDs as $id) {
			if (!is_string($id) || !preg_match('/^[1-9][0-9]{0,19}$/D',$id)) throw new HTTPException('Invalid coverage item',400);
		}
		$row = Zotero_DB::rowQuery('SELECT M.coveredLibraryVersion,L.version FROM libraryEmbeddingModels M
			JOIN shardLibraries L USING (libraryID) WHERE M.libraryID=? AND M.modelVersion=?',[$libraryID,$model],$shard);
		if (!$row || (int)$row['coveredLibraryVersion'] < $page->sinceVersion
				|| $page->upperVersion > (int)$row['version']) return false;
		if ($page->itemIDs) {
			$ids = implode(',',array_fill(0,count($page->itemIDs),'?'));
			$missing = Zotero_DB::valueQuery("SELECT 1 FROM items I
				LEFT JOIN itemEmbeddings E ON E.itemID=I.itemID AND E.modelVersion=?
				LEFT JOIN itemAttachments A ON A.itemID=I.itemID AND A.linkMode IN ('IMPORTED_FILE','IMPORTED_URL')
				LEFT JOIN storageFileItems F ON F.itemID=A.itemID
				LEFT JOIN itemAttachmentEmbeddings B ON B.itemID=I.itemID AND B.modelVersion=?
				WHERE I.libraryID=? AND I.version<=? AND I.itemID IN ($ids)
				  AND ((I.itemTypeID<>? AND E.checkedItemVersion IS NULL) OR (F.itemID IS NOT NULL AND B.embeddingsVersion IS NULL)) LIMIT 1",
				array_merge([$model,$model,$libraryID,$page->upperVersion],$page->itemIDs,[$attachmentType]),$shard);
			if ($missing) return false;
		}
		if ($page->final) {
			// Every confirmed pass advances SQL coverage. Only the named ES preparation can pin its target.
			// Promote at the scan's fixed target. Later edits do not postpone live priority.
			Zotero_DB::query('UPDATE libraryEmbeddingModels SET generationPriority=IF(coveredLibraryVersion IS NULL,?,generationPriority),
				coveredLibraryVersion=GREATEST(IFNULL(coveredLibraryVersion,0),?),
				indexTargetVersion=IF(indexCacheID=? AND indexSelected IS NULL, COALESCE(indexTargetVersion,?),indexTargetVersion)
				WHERE libraryID=? AND modelVersion=?',[Zotero_LibraryEmbeddingModels::LIVE,$page->upperVersion,$page->indexCacheID ?? null,$publication,$libraryID,$model],$shard);
		}
		return true;
	}

	// Called under the library lock, before the upload changes the attachment fields.
	// Return true when the worker should discover the upload by item version.
	public static function invalidateForUpload($item, $storageFileID, $info, $shardID) {
		if (!$item->isImportedAttachment()) return false;

		// Item::save() invalidates results on MIME changes and detaches replaced files.
		// Both advance the item version. Reinserting a pending row after either delete
		// can deadlock with an upload in another library holding the same index gap.
		if (isset($info->contentType) && ($info->contentType ?: '') !== $item->attachmentMIMEType) return true;
		if (($info->itemHash ?: $info->hash) !== $item->attachmentStorageHash) {
			// First uploads have nothing to detach and can share a single wakeup.
			return (bool)Zotero_DB::valueQuery('SELECT 1 FROM storageFileItems WHERE itemID=?', $item->id, $shardID);
		}

		// The stored file can change without changing the main file's hash (e.g., a ZIP).
		// Delete only existing primary keys to avoid locking gaps between items.
		$sql = "SELECT E.modelVersion FROM itemAttachmentEmbeddings E JOIN storageFileItems F USING (itemID)
				WHERE E.itemID=? AND (F.storageFileID<>? OR F.size<>?)";
		$modelVersions = Zotero_DB::columnQuery($sql, [$item->id, $storageFileID, $info->size], $shardID);
		if ($modelVersions) {
			$sql = "DELETE FROM itemAttachmentEmbeddings WHERE itemID=? AND modelVersion IN ("
				. implode(',', array_fill(0, count($modelVersions), '?')) . ")";
			Zotero_DB::query($sql, [$item->id, ...$modelVersions], $shardID);
			Zotero_SemanticSearch::queueRefresh($item->libraryID, [$item->key]);
		}
		return false;
	}

	public static function invalidateForItemSave($item, $changes, $shardID) {
		$itemID = $item->id;
		$invalidated = 0;
		if (!empty($changes['primaryData']['itemTypeID'])) {
			// The previous item type may have left a result in the other table.
			foreach (['itemEmbeddings','itemAttachmentEmbeddings'] as $table) {
				$invalidated += Zotero_DB::query("DELETE FROM $table WHERE itemID=?",$itemID,$shardID);
			}
		}
		elseif ($item->isAttachment()) {
			// Shared vectors describe the file, not reading activity or library-specific metadata.
			// Hash changes already detach and invalidate through Storage::deleteFileItemInfo().
			$invalid = array_intersect_key($changes['attachmentData'] ?? [], array_flip(['mimeType','linkMode']));
			if ($invalid) $invalidated += Zotero_DB::query('DELETE FROM itemAttachmentEmbeddings WHERE itemID=?',$itemID,$shardID);
		}
		else {
			$fields = $changes['itemData'] ?? [];
			// Search indexes bibliographic fields and creator names. accessDate is bookkeeping.
			if ($fields) unset($fields[Zotero_ItemFields::getID('accessDate')]);
			if (($item->isRegularItem() && ($fields || !empty($changes['creators'])))
					|| ($item->isNote() && !empty($changes['note']))
					|| ($item->isAnnotation() && array_intersect_key($changes['annotationData'] ?? [], array_flip(['text','comment','type'])))) {
				// Check the publication head first. Probing a missing embedding can lock another library's insert.
				// Once published, retained vectors need a recheck even after demand expires.
				Zotero_DB::query('UPDATE shardLibraries L STRAIGHT_JOIN itemEmbeddings E ON E.itemID=?
					SET E.checkedItemVersion=NULL
					WHERE L.libraryID=? AND L.embeddingsVersion>0 AND E.checkedItemVersion IS NOT NULL',
					[$itemID, $item->libraryID], $shardID);
			}
		}
		if ($invalidated) Zotero_SemanticSearch::queueRefresh($item->libraryID, [$item->key]);
	}
}
