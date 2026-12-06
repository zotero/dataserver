<?php

/**
 * Structured Document Text (SDT) is shared by stored file hash and extraction target.
 * Readers can request it without requesting embeddings. An extractor upgrade can produce new
 * SDT for the same file while already published embeddings remain usable.
 */

class Zotero_SdtFiles {
	// Compare schema components numerically: 1.10.0 follows 1.9.0.
	private const FORMAT_ORDER = "packVersion DESC,
		CAST(SUBSTRING_INDEX(schemaVersion,'.',1) AS UNSIGNED) DESC,
		CAST(SUBSTRING_INDEX(SUBSTRING_INDEX(schemaVersion,'.',2),'.',-1) AS UNSIGNED) DESC,
		CAST(SUBSTRING_INDEX(schemaVersion,'.',-1) AS UNSIGNED) DESC";

	private static function target($spec) {
		$type = $spec->processorType ?? null;
		$version = $spec->processorVersion ?? null;
		if (!is_int($type) || $type < 1 || $type > 255 || !is_int($version) || $version < 1 || $version > 4294967295) {
			throw new HTTPException('Invalid SDT extraction target',400);
		}
		$pack = $spec->packVersion ?? null;
		$schema = $spec->schemaVersion ?? null;
		if (!is_int($pack) || $pack < 1 || $pack > 4294967295 || !is_string($schema)
				|| strlen($schema) > 32 || !preg_match('/^[0-9]+\.[0-9]+\.[0-9]+$/D', $schema)) {
			throw new HTTPException('Invalid SDT pack or schema version',400);
		}
		return ['packVersion'=>$pack,'schemaVersion'=>$schema,'processorType'=>$type,'processorVersion'=>$version];
	}

	// A pending reply requires a confirmed send to the separate interactive queue.
	public static function requestSDT($libraryID, $itemKey, $md5) {
		$queue = Z_CONFIG::$SDT_QUEUE_URL;
		if ($queue === Z_CONFIG::$SEMANTIC_PROCESSOR_QUEUE_URL) throw new Exception('Separate interactive SDT queue required');
		$job = [
			'libraryID'=>$libraryID,'itemKey'=>$itemKey,
			'md5'=>$md5
		];
		$message = json_encode($job,JSON_THROW_ON_ERROR);
		Z_SQS::sendFIFO($queue,$message,'sdt:'.$md5,hash('sha256',$message));
	}

	// MIME selects an initial processor; the worker can correct it after inspecting the file.
	public static function getProcessorType($mimeType) {
		$mediaType = explode(';', $mimeType, 2)[0];
		return match (strtolower(trim($mediaType))) {
			'application/pdf'=>1, 'application/epub+zip'=>2,
			'text/html','application/xhtml+xml','application/html'=>3, default=>null
		};
	}
	public static function key($artifact) {
		return "sdt/{$artifact['sourceHash']}/{$artifact['packVersion']}/{$artifact['schemaVersion']}/{$artifact['processorType']}/{$artifact['processorVersion']}.sdt";
	}

	// All readers can use older SDT. Select the newest successful format for each source.
	public static function indexingKeys($sourceHashes) {
		if (!$sourceHashes) return [];
		$sourceHashes = array_values(array_unique($sourceHashes));
		$sql = 'SELECT sourceHash,processorType,packVersion,schemaVersion,MAX(processorVersion) AS processorVersion '
			. 'FROM sdtFiles WHERE size IS NOT NULL AND sourceHash IN (' . implode(',',array_fill(0,count($sourceHashes),'?')) . ') '
			. 'GROUP BY sourceHash,processorType,packVersion,schemaVersion ORDER BY ' . self::FORMAT_ORDER . ', processorType';
		$keys = [];
		foreach (Zotero_DB::query($sql, $sourceHashes) ?: [] as $row) {
			// Versions from different processor types are independent.
			$keys[$row['sourceHash']] ??= self::key($row);
		}
		return $keys;
	}
	// A reader can still use an earlier successful extraction after a newer one fails.
	public static function readerOutcome($sourceHash, $preferredType) {
		$row = Zotero_DB::rowQuery('SELECT sourceHash,packVersion,schemaVersion,processorType,processorVersion,size,failureCode '
			. 'FROM sdtFiles WHERE sourceHash=? AND (size IS NOT NULL OR processorType=?) '
			. 'ORDER BY (size IS NOT NULL) DESC, ' . self::FORMAT_ORDER
			. ', (processorType=?) DESC, processorType, processorVersion DESC LIMIT 1',
			[$sourceHash,$preferredType ?? 0,$preferredType ?? 0]);
		if (!$row) return ['status'=>'missing'];
		if ($row['size'] === null) {
			return ['status'=>'failed','sourceHash'=>$sourceHash,'failureCode'=>(int)$row['failureCode']];
		}
		return ['status'=>'ready','artifact'=>['sourceHash'=>$sourceHash,'packVersion'=>(int)$row['packVersion'],
			'schemaVersion'=>$row['schemaVersion'],'processorType'=>(int)$row['processorType'],
			'processorVersion'=>(int)$row['processorVersion'],'bytes'=>(int)$row['size']]];
	}

	// Use the registered storage hash. For a zipped snapshot it identifies the whole package,
	// including resources. Trash changes search visibility but preserves this file binding.
	public static function getFileSource($libraryID, $itemKey, $shardID = null) {
		$shardID ??= Zotero_LibraryEmbeddingModels::findShard($libraryID);
		if ($shardID === false) return [null,null];
		$row = Zotero_DB::rowQuery('SELECT I.itemID,I.version,A.mimeType,F.storageFileID FROM items I JOIN itemAttachments A ON A.itemID=I.itemID JOIN storageFileItems F ON F.itemID=I.itemID '
			. "WHERE I.libraryID=? AND I.`key`=? AND I.itemTypeID=? AND A.linkMode IN ('IMPORTED_FILE','IMPORTED_URL')",
			[$libraryID,$itemKey,Zotero_ItemTypes::getID('attachment')],$shardID);
		if (!$row) return [null,null];
		$f = Zotero_Storage::getFileInfoByID($row['storageFileID']);
		if (!$f) {
			Z_Core::logError("Missing master storage file {$row['storageFileID']} for library $libraryID, item {$row['itemID']}");
			return [null,null];
		}
		$source = ['md5'=>strtolower($f['hash']),'bytes'=>(int) $f['size'],
			'mimeType'=>$row['mimeType'],'itemVersion'=>(int)$row['version']];
		return [$source,(int) $row['itemID']];
	}

	// SDT is independent of embedding demand; queued jobs still recheck their source.
	public static function lookup($body) {
		[$source,$itemID] = self::getFileSource($body->libraryID,$body->itemKey);
		if (!$source || (isset($body->md5) && $body->md5 !== $source['md5'])) return ['status'=>'discarded'];
		$item = Zotero_Items::get($body->libraryID,$itemID);
		if (!$item) return ['status'=>'discarded'];

		// An older success can serve a reader while a newer extractor has a recorded failure.
		// Return both so the worker can decide which applies to its job.
		$rows = Zotero_DB::query('SELECT packVersion,schemaVersion,processorType,processorVersion,size,failureCode '
			. 'FROM sdtFiles WHERE sourceHash=? ORDER BY ' . self::FORMAT_ORDER . ', processorType, processorVersion DESC',
			$source['md5']);
		$records = [];
		foreach ($rows ?: [] as $row) {
			$records[] = ['packVersion'=>(int)$row['packVersion'],'schemaVersion'=>$row['schemaVersion'],
				'processorType'=>(int)$row['processorType'],'processorVersion'=>(int)$row['processorVersion']]
				+ ($row['size'] !== null ? ['bytes'=>(int)$row['size']] : ['failureCode'=>(int)$row['failureCode']]);
		}
		$source['filename'] = $item->attachmentFilename;
		// An unavailable original still allows the worker to use a registered extraction.
		try {
			$source['downloadURL'] = Zotero_Storage::getDownloadURL($item,300,$source['md5']) ?: null;
		}
		catch (\Aws\Exception\AwsException | \Aws\Exception\CredentialsException $e) {
			Z_Core::logError('Could not get the original file URL for SDT lookup: ' . get_class($e));
			$source['downloadURL'] = null;
		}
		return ['source'=>$source,'records'=>$records];
	}
	// Shared checkpoints can be registered after their originating item disappears.
	public static function register($body) {
		if (!is_string($body->sourceHash ?? null) || !preg_match('/^[a-f0-9]{32}$/D',$body->sourceHash)) {
			throw new HTTPException('Invalid SDT registration',400);
		}
		$target=self::target($body);
		$hasFailure=property_exists($body,'failureCode');
		if ($hasFailure === property_exists($body,'bytes')) throw new HTTPException('Specify bytes or failureCode',400);
		$failure=$body->failureCode ?? null;
		$bytes=$body->bytes ?? null;
		if ($hasFailure) {
			if (!is_int($failure) || $failure < 1 || $failure > 255) throw new HTTPException('Invalid deterministic failure',400);
		}
		else {
			// Trusted producers report the stored winner's size after a confirmed upload.
			if (!is_int($bytes) || $bytes < 1 || $bytes > 4294967295) throw new HTTPException('Invalid SDT size',400);
		}
		$args=[$body->sourceHash,$target['packVersion'],$target['schemaVersion'],$target['processorType'],$target['processorVersion'],$bytes,$failure];
		// Set failureCode using the old size so success clears an earlier failure and survives a late failure.
		Zotero_DB::query('INSERT INTO sdtFiles (sourceHash,packVersion,schemaVersion,processorType,processorVersion,size,failureCode) VALUES (?,?,?,?,?,?,?) AS new '
			.'ON DUPLICATE KEY UPDATE failureCode=IF(sdtFiles.size IS NULL,new.failureCode,sdtFiles.failureCode), size=COALESCE(sdtFiles.size,new.size)',$args);
		return ['status'=>'registered'];
	}
}
