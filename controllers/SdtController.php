<?php

/**
 * Serves extracted Structured Document Text (SDT) under ordinary attachment file permissions.
 * A cache miss uses the interactive extraction queue so readers needn't wait behind library
 * embedding backfills. A ready result redirects to S3.
 */

require_once 'ApiController.php';

class SdtController extends ApiController {
	const RETRY_SECONDS = 1;
	private const DOWNLOAD_URL_TTL_SECONDS = 60;

	public function init($extra) {
		$private = $this->action !== 'download';
		parent::init($extra);
		$this->allowMethods($private ? ['POST'] : ['GET']);
		if ($private) {
			if (!$this->permissions->isSuper()) $this->e403();
			$this->requireContentType('application/json');
			if (strlen($this->body) > 16384) $this->e400('SDT request exceeds byte limit');
		}
		$this->queryParams['format']='json';
		header('Cache-Control: no-store');
	}

	// Expected download refusals do not need error reports.
	public function handleException(Throwable $e) {
		$this->body='';
		if ($this->action === 'download' && $e instanceof HTTPException && $e->getCode() < 500) {
			$this->{'e'.$e->getCode()}($e->getMessage());
		}
		parent::handleException($e);
	}

	public function lookup() {
		$body=$this->jsonDecode($this->body);
		if (!is_object($body) || array_diff(array_keys((array)$body),['libraryID','itemKey','md5'])
				|| (property_exists($body,'md5') && (!is_string($body->md5) || !preg_match('/^[a-f0-9]{32}$/D',$body->md5)))
				|| !is_int($body->libraryID ?? null) || $body->libraryID < 1
				|| !is_string($body->itemKey ?? null) || !Zotero_ID::isValidKey($body->itemKey)) throw new HTTPException('Invalid attachment context',400);
		$this->jsonResponse(Zotero_SdtFiles::lookup($body));
	}

	public function register() {
		$body=$this->jsonDecode($this->body);
		$this->jsonResponse(Zotero_SdtFiles::register($body));
	}

	private function fileAccess() {
		if (!Zotero_ID::isValidKey($this->objectKey)) throw new HTTPException('Not found',404);
		$item=Zotero_Items::getByLibraryAndKey($this->objectLibraryID,$this->objectKey);
		if (!$item || !$this->permissions->canAccessObject($item)) throw new HTTPException('Not found',404);
		// Match ordinary file downloads: PublicClosed metadata access does not grant file access.
		if (Zotero_Libraries::getType($item->libraryID) === 'group') {
			$group=Zotero_Groups::get(Zotero_Groups::getGroupIDFromLibraryID($item->libraryID));
			if ($group->type === 'PublicClosed' && !$this->permissions->canAccess($item->libraryID,'files')) throw new HTTPException('File not found',404);
		}
		if (!$item->isAttachment()) throw new HTTPException('Item is not an attachment',400);
		if (!$item->isImportedAttachment()) $this->jsonResponse(['status'=>'unsupported','reason'=>'unsupported_format'],422);
	}

	// ApiController only sets the format's content type automatically for 200 replies.
	private function jsonResponse($data, $status=200) {
		$this->responseCode=$status;
		header('Content-Type: application/json');
		echo json_encode($data,JSON_THROW_ON_ERROR);
		$this->end();
	}

	// Authorizes SDT retrieval, then redirects to cached bytes or queues missing extraction.
	public function download() {
		$this->fileAccess();
		$libraryID=(int)$this->objectLibraryID;
		$itemKey=$this->objectKey;
		// No replica snapshot or SQL transaction remains across admission or redirect.
		Zotero_DB::commitReadSnapshot();
		Zotero_DB::readOnly(false);
		if (Zotero_DB::transactionInProgress()) throw new LogicException('SDT delivery cannot hold a transaction');
		[$source]=Zotero_SdtFiles::getFileSource($libraryID,$itemKey);
		if ($source === null) throw new HTTPException('File not found',404);
		$type=Zotero_SdtFiles::getProcessorType($source['mimeType']);
		$result = Zotero_SdtFiles::readerOutcome($source['md5'],$type);
		if ($result['status'] === 'ready') {
			$bucket=Z_CONFIG::$S3_BUCKET_SDT;
			if (!is_string($bucket) || $bucket === '') throw new Exception('Invalid SDT bucket configuration');
			$artifact=$result['artifact'];
			$s3=Z_Core::$AWS->createS3();
			$command=$s3->getCommand('GetObject',[
				'Bucket'=>$bucket,
				'Key'=>Zotero_SdtFiles::key($artifact),
				'ResponseContentType'=>'application/octet-stream',
				'ResponseCacheControl'=>'private, no-store'
			]);
			$this->redirect((string)$s3->createPresignedRequest($command,'+' . self::DOWNLOAD_URL_TTL_SECONDS . ' seconds')->getUri());
		}
		// Only a later extraction job can supersede the recorded failure.
		if ($result['status'] === 'failed') $this->jsonResponse($result,422);
		if ($type === null) $this->jsonResponse(['status'=>'unsupported','reason'=>'unsupported_format'],422);
		if ($source['bytes'] < 1) $this->jsonResponse(['status'=>'unsupported','reason'=>'unsupported_size'],422);

		if (Z_CONFIG::$READ_ONLY) $this->e503(Z_CONFIG::$MAINTENANCE_MESSAGE);
		header('Retry-After: '.self::RETRY_SECONDS);
		try {
			Zotero_SdtFiles::requestSDT($libraryID,$itemKey,$source['md5']);
		}
		catch (Exception $e) {
			throw new HTTPException('SDT queue admission unavailable',503,$e);
		}
		$this->e202();
	}
}
