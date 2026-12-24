<?php

/**
 * Identical stored files share computation. Each library publishes its own reference.
 *
 * Upload to S3 if nonempty -> register (file hash, model) on master
 *                             |-- A's turn -> publish A's item on A's shard
 *                             +-- B's turn -> publish B's item on B's shard
 *
 * Registration can outlive the originating item. No cross-shard fan-out is needed.
 */

class Zotero_AttachmentEmbeddings {
	public static function key($sourceHash,$modelVersion) {
		return "$modelVersion/$sourceHash";
	}
	// Resolve published bindings against current master files and shared artifacts in one bounded read.
	private static function files($rows,$modelVersion) {
		if (!$rows) return [];
		$ids=array_unique(array_column($rows,'storageFileID'));
		$files=Zotero_DB::query('SELECT F.storageFileID,F.hash,E.sourceHash,E.size FROM storageFiles F '
			.'LEFT JOIN attachmentEmbeddings E ON E.sourceHash=F.hash AND E.modelVersion=? '
			.'WHERE F.storageFileID IN ('.implode(',',array_fill(0,count($ids),'?')).')',array_merge([$modelVersion],$ids));
		return array_column($files,null,'storageFileID');
	}
	// Only a registered success can replace a published failure during an ordinary scan.
	// Empty successes have a source hash too, even though they have no S3 object.
	public static function completedFiles($rows, $modelVersion) {
		return array_filter(self::files($rows, $modelVersion), fn($file) => $file['sourceHash'] !== null);
	}
	// A registered NULL size is a successful empty result. A missing registry row for a
	// published success is an error. Treating it as empty would tell consumers to drop valid data.
	public static function publishedReferences($rows,$modelVersion) {
		$files=self::files($rows,$modelVersion);
		$references=[];
		foreach ($rows as $r) {
			$file=$files[$r['storageFileID']] ?? null;
			if (!$file) continue;
			$sourceHash=strtolower($file['hash']);
			$reference=['sourceHash'=>$sourceHash];
			if ($r['failureCode']===null) {
				if ($file['sourceHash']===null) throw new HTTPException('Published attachment artifact is unavailable',503);
				// The indexer checks the gzipped object's size. Desktop only needs to know whether chunks exist.
				$reference['artifact']=$file['size']===null ? null : ['bytes'=>(int)$file['size']];
			}
			else {
				// An unfamiliar code is still a published failure for this attachment.
				$reference['failureCode']=(int)$r['failureCode'];
			}
			$references[$r['itemID']]=$reference;
		}
		return $references;
	}
	// Downloads require a published success for this item, not merely knowledge of a shared hash.
	public static function getPublishedArtifact($libraryID,$itemKey,$modelVersion) {
		if (is_string($modelVersion) && preg_match('/^[1-9][0-9]{0,9}$/D',$modelVersion)) $modelVersion=(int)$modelVersion;
		Zotero_ItemEmbeddings::validateModelVersion($modelVersion);
		$rows=Zotero_ItemEmbeddings::publishedRows($libraryID,$modelVersion,'chunks',
			'AND I.`key`=? AND E.failureCode IS NULL',[$itemKey]);
		if (!$rows) throw new HTTPException('Published attachment embeddings not found',404);
		$references=self::publishedReferences($rows,$modelVersion);
		$reference=$references[$rows[0]['itemID']] ?? null;
		if ($reference === null) throw new HTTPException('Published attachment embeddings not found',404);
		return $reference['artifact'] === null ? null
			: ['sourceHash'=>$reference['sourceHash'],'modelVersion'=>$modelVersion]+$reference['artifact'];
	}
	// Row existence includes completed results with no artifact.
	private static function hasCompletion($sourceHash,$modelVersion) {
		return (bool)Zotero_DB::valueQuery('SELECT 1 FROM attachmentEmbeddings WHERE sourceHash=? AND modelVersion=?',[$sourceHash,$modelVersion]);
	}
	// Consult the current storage binding before starting work. Two workers can observe the same miss.
	public static function lookup($body) {
		if (!isset($body->modelVersion)) throw new HTTPException('Missing model version',400);
		$shardID = Zotero_LibraryEmbeddingModels::getProcessingShard($body->libraryID ?? null, $body->modelVersion);
		if ($shardID === null) return ['status'=>'discarded'];
		[$source] = Zotero_SdtFiles::getFileSource($body->libraryID, $body->itemKey, $shardID);
		if ($source === null) return ['status'=>'discarded'];
		if (self::hasCompletion($source['md5'],$body->modelVersion)) return ['status'=>'ready','sourceHash'=>$source['md5']];
		return ['status'=>'missing','sourceHash'=>$source['md5'],'itemVersion'=>$source['itemVersion']];
	}
	// The producer confirms the stored winner before registration. Concurrent completions keep it.
	public static function register($body) {
		if (!is_object($body) || array_diff(array_keys((array)$body),['sourceHash','modelVersion','bytes'])
				|| !is_string($body->sourceHash ?? null) || !preg_match('/^[a-f0-9]{32}$/D',$body->sourceHash)
				|| !property_exists($body,'bytes') || ($body->bytes !== null && (!is_int($body->bytes) || $body->bytes < 1))) {
			throw new HTTPException('Invalid attachment registration',400);
		}
		if (Zotero_ItemEmbeddings::getProcessingTarget($body->modelVersion ?? null) === null) return ['status'=>'discarded'];
		if (Zotero_DB::transactionInProgress()) throw new LogicException('Attachment registration owns its write');
		Zotero_DB::query('INSERT INTO attachmentEmbeddings (sourceHash,modelVersion,size) VALUES (?,?,?) '
			. 'ON DUPLICATE KEY UPDATE sourceHash=attachmentEmbeddings.sourceHash',[$body->sourceHash,$body->modelVersion,$body->bytes]);
		return ['status'=>'registered'];
	}
	// Under the library lock, resolve current item bindings on the shard and shared completions
	// on master in batches. Rebinding one attachment leaves other references to that file usable.
	public static function adoptions($libraryID, $modelVersion, $shardID, $candidates, $attachmentType) {
		if (!$candidates) return [];
		$keys = array_column($candidates, 'itemKey');
		$sql = 'SELECT I.`key`, I.itemID, I.version, F.storageFileID, E.embeddingsVersion, E.failureCode '
			. 'FROM items I JOIN itemAttachments A ON A.itemID=I.itemID '
			. 'JOIN storageFileItems F ON F.itemID=I.itemID '
			. 'LEFT JOIN itemAttachmentEmbeddings E ON E.itemID=I.itemID AND E.modelVersion=? '
			. "WHERE A.linkMode IN ('IMPORTED_FILE','IMPORTED_URL') AND I.itemTypeID=? AND I.libraryID=? "
			. 'AND I.`key` IN (' . implode(',', array_fill(0, count($keys), '?')) . ') FOR UPDATE';
		$rows = Zotero_DB::query($sql, array_merge([$modelVersion, $attachmentType, $libraryID], $keys), $shardID) ?: [];
		$files = self::files($rows, $modelVersion);
		$accepted = [];
		foreach ($rows as $row) {
			$key = $row['key'];
			$item = $candidates[$key];
			$file = $files[$row['storageFileID']] ?? null;
			if (!$file || strtolower($file['hash']) !== $item->sourceHash) continue;
			if ($row['embeddingsVersion'] !== null && $row['failureCode'] === null) continue;
			// A shared success follows the file hash. A failure also needs the current item version
			// because it can depend on metadata such as MIME type.
			if (isset($item->failureCode) && $item->itemVersion !== (int) $row['version']) continue;

			// A file-specific failure completes this item for coverage. A service outage leaves the
			// turn retryable. A shared success, even empty, supersedes an earlier item failure.
			$complete = $file['sourceHash'] !== null;
			if (!$complete && !isset($item->failureCode)) continue;
			$failure = $complete ? null : $item->failureCode;
			if ($row['failureCode'] !== null && (int) $row['failureCode'] === $failure) continue;
			$accepted[$key] = [$row['itemID'], $failure];
		}
		return $accepted;
	}
}
