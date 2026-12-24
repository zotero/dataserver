<?php

/**
 * Publishes worker results and serves the desktop feed and attachment downloads.
 * See semantic-architecture.md for how these requests fit together.
 */

require_once 'ApiController.php';

class EmbeddingsController extends ApiController {
	private const DOWNLOAD_URL_TTL_SECONDS = 60;

	public function init($extra) {
		$attachment = in_array($this->action, ['lookupAttachment', 'registerAttachment'], true);
		$processor = $attachment || $this->action === 'process' || $this->action === 'admitUpgrade';
		parent::init($extra);
		$this->allowMethods($processor ? ['POST'] : ['GET']);
		if ($processor) {
			if (!$this->permissions->isSuper()) $this->e403();
			$this->requireContentType('application/json');
			if (strlen($this->body) > ($attachment ? 16384 : 1024 * 1024)) {
				$this->e400($attachment ? 'Attachment embedding request exceeds byte limit' : 'Embedding request exceeds byte limit');
			}
		}
		// Both downloads and sync require file access. Desktop hides cached results if access is lost.
		elseif (!$this->userID || !$this->permissions->canAccess($this->objectLibraryID, 'files')) {
			$this->e403('Embedding access requires an authorized owner or group member');
		}
		$this->queryParams['format'] = 'json';
	}

	public function handleException(Throwable $e) {
		// Keep vectors and other processor payloads out of error reports.
		$this->body = '';
		if ($this->action === 'download' && $e instanceof HTTPException && $e->getCode() < 500) {
			$this->{'e'.$e->getCode()}($e->getMessage());
		}
		parent::handleException($e);
	}

	// Retry expired S3 links here. PHP checks the current binding on primary, so a retry can
	// return a replacement file. Keep the descriptor pending until desktop can verify the
	// local source (the whole package for snapshots). Recheck source, model and pending
	// publication atomically at installation. A rebound item must stop showing old passages.
	public function download() {
		if (!Zotero_ID::isValidKey($this->objectKey)) throw new HTTPException('Not found',404);
		$item=Zotero_Items::getByLibraryAndKey($this->objectLibraryID,$this->objectKey);
		if (!$item || !$this->permissions->canAccessObject($item)) throw new HTTPException('Not found',404);
		$this->libraryVersion=null;
		header_remove('Last-Modified-Version');
		header('Cache-Control: no-store');
		Zotero_DB::commitReadSnapshot();
		Zotero_DB::readOnly(false);
		if (Zotero_DB::transactionInProgress()) throw new LogicException('Embedding delivery cannot hold a transaction');
		Zotero_ItemEmbeddings::validateModelConfig();
		$artifact=Zotero_AttachmentEmbeddings::getPublishedArtifact((int)$this->objectLibraryID,$this->objectKey,$_GET['modelVersion'] ?? null);
		if ($artifact === null) $this->e204();
		if (!is_string(Z_CONFIG::$S3_BUCKET_EMBEDDINGS) || Z_CONFIG::$S3_BUCKET_EMBEDDINGS === '') throw new Exception('Invalid embedding bucket configuration');
		$s3=Z_Core::$AWS->createS3();
		$command=$s3->getCommand('GetObject',[
			'Bucket'=>Z_CONFIG::$S3_BUCKET_EMBEDDINGS,
			'Key'=>Zotero_AttachmentEmbeddings::key($artifact['sourceHash'],$artifact['modelVersion']),
			'ResponseCacheControl'=>'private, no-store'
		]);
		$this->redirect((string)$s3->createPresignedRequest($command,'+' . self::DOWNLOAD_URL_TTL_SECONDS . ' seconds')->getUri());
	}

	public function lookupAttachment() {
		$this->attachment(false);
	}
	public function registerAttachment() {
		$this->attachment(true);
	}
	private function attachment($register) {
		$body = $this->jsonDecode($this->body);
		if (!$register && (!is_int($body->libraryID ?? null) || $body->libraryID < 1
				|| !is_string($body->itemKey ?? null) || !Zotero_ID::isValidKey($body->itemKey))) throw new HTTPException('Invalid attachment context',400);
		Zotero_ItemEmbeddings::validateModelConfig();
		$result = $register ? Zotero_AttachmentEmbeddings::register($body) : Zotero_AttachmentEmbeddings::lookup($body);
		echo json_encode($result, JSON_THROW_ON_ERROR);
		$this->end();
	}

	// Validate both parts, then commit the import before reading the next page. If that read fails,
	// the worker can retry the same import. Accepted results keep their publication versions.
	// On handoff, acknowledge the SQS message only after the continuation send is confirmed.
	public function process() {
		$body = $this->jsonDecode($this->body);
		if (!is_object($body) || array_diff(array_keys((array)$body), ['modelVersion','import','next','endOfTurn'])
				|| (property_exists($body,'endOfTurn') && $body->endOfTurn !== true)
				|| (!isset($body->import) && !isset($body->next) && !isset($body->endOfTurn))) {
			throw new HTTPException('Invalid processing request',400);
		}
		$import = $body->import ?? null;
		if (property_exists($body,'import') && (!is_object($import)
				|| array_diff(array_keys((array)$import), ['items','coverage']) || !is_array($import->items ?? null)
				|| (property_exists($import,'coverage') && !is_object($import->coverage)))) {
			throw new HTTPException('Invalid import request',400);
		}
		$libraryID = (int)$this->objectLibraryID;
		$model = $body->modelVersion ?? null;
		$finish = isset($body->endOfTurn);
		$coverage = $import->coverage ?? null;
		if (property_exists($body,'next')) {
			Zotero_ItemEmbeddings::validateDiscoveryRequest($body->next);
			// Only the final metadata page can hand off directly to the first batch of uploads.
			$pending = isset($body->next->pendingAttachments);
			if ($finish || ($coverage && (($coverage->final ?? false) !== $pending || isset($body->next->afterItemID)))) {
				throw new HTTPException('Cannot request a page after completion',400);
			}
		}
		Zotero_ItemEmbeddings::validateModelConfig();
		Zotero_ItemEmbeddings::isModelAvailable($model); // Even a bare turn close needs a valid model number.
		$reply = new stdClass;
		if ($import !== null) {
			$version = Zotero_ItemEmbeddings::importItems($libraryID,$model,$import->items,$coverage,$confirmed);
			if ($version !== null) {
				Zotero_Notifier::trigger('embeddings','library',$libraryID,
					[$libraryID => ['embeddingsVersion'=>$version,'modelVersion'=>$model]]);
			}
			if ($coverage !== null) $reply->confirmed = $confirmed;
		}
		if (isset($body->next)) {
			$page = Zotero_ItemEmbeddings::getItemsToProcess($libraryID,$model,$body->next);
			$reply->next = $page;
			// An empty upload batch ends this turn. Skipped failures still need redelivery.
			$finish = $pending && ($page['items'] ?? null) === [];
		}
		// A turn can end at its time limit with pages still to go. Coverage advances separately.
		if ($finish) Zotero_SemanticSearch::finishProcessingTurn($libraryID,$model);
		echo json_encode($reply,Zotero_ItemEmbeddings::PAGE_JSON_FLAGS);
		$this->end();
	}

	// The worker signals spare capacity. Only Dataserver selects the user and model.
	public function admitUpgrade() {
		$body = $this->jsonDecode($this->body);
		if (!is_object($body) || (array)$body) throw new HTTPException('Expected an empty object',400);
		echo json_encode(['status'=>Zotero_EmbeddingUpgrades::admit()]);
		$this->end();
	}

	// Pages share a fixed publication head so desktop can checkpoint a complete walk.
	public function changes() {
		$this->libraryVersion = null;
		header_remove('Last-Modified-Version');
		header('Cache-Control: no-store');
		Zotero_ItemEmbeddings::validateModelConfig();
		$libraryID = (int)$this->objectLibraryID;
		$model = $_GET['modelVersion'] ?? null;
		$max = $_GET['maxModelVersion'] ?? null;
		foreach ([$model,$max] as $value) {
			if ($value !== null && (!is_string($value) || !preg_match('/^[1-9][0-9]{0,9}$/D',$value)
					|| (float)$value > 4294967295)) throw new HTTPException('Invalid embedding model version',400);
		}
		$bounded = isset($_GET['untilEmbeddingsVersion']);
		if (($model === null && ($bounded || $max !== null || isset($_GET['sinceEmbeddingsVersion']) || isset($_GET['limit'])))
				|| ($bounded && $max !== null)) {
			throw new HTTPException('Invalid embedding discovery or sync parameters',400);
		}
		if ($model !== null && !isset(Z_CONFIG::$EMBEDDING_MODELS[$model])) {
			// A retired model needs a fallback even when this library has no coverage.
			header('Zotero-Embedding-Models: ' . implode(', ', Zotero_LibraryEmbeddingModels::advertisedVersions()));
			throw new HTTPException('Unsupported embedding model',400);
		}
		$rows = Zotero_LibraryEmbeddingModels::rows($libraryID, Zotero_Shards::getByLibraryID($libraryID));
		$target = $max !== null ? Zotero_LibraryEmbeddingModels::desktopUpgradeTarget() : null;
		if ($target !== null && ($target <= (int)$model || $target > (int)$max)) $target = null;
		// Only a capability-bearing sync can trigger automatic preparation. Exclude
		// other newer versions even if a group member has already generated them.
		$versions = Zotero_LibraryEmbeddingModels::coveredVersions($rows, $max !== null ? (int)$model : null, $target);
		header('Zotero-Embedding-Models: ' . implode(', ', $versions));
		if ($model === null) {
			$this->e204();
			return;
		}
		$result = Zotero_ItemEmbeddings::getChanges($libraryID, $_GET,
			$this->permissions->canAccess($this->objectLibraryID, 'notes'));
		Zotero_DB::commitReadSnapshot();
		if (!$bounded) {
			// The version headers describe this snapshot. Generation can target a newer primary head.
			// A queue failure still permits delivery of this page.
			Zotero_LibraryEmbeddingModels::request($libraryID,$result['modelVersion']);
			if ($target !== null) {
				Zotero_EmbeddingUpgrades::nominate($this->userID,$this->permissions,$target,$rows[$target] ?? null);
			}
			// Omitted coverage is unknown. Zero is valid. Other models can advance the head even on an empty feed.
			// Once the new model covers synced metadata, desktop pins the feed head so later edits cannot delay cutover.
			// The old model serves until the required results are installed and the new query encoder is ready.
			if ($result['coveredLibraryVersion'] !== null) {
				header('Zotero-Covered-Library-Version: ' . $result['coveredLibraryVersion']);
			}
		}
		header('Last-Modified-Embeddings-Version: ' . $result['embeddingsVersion']);
		if ($result['nextSince'] !== null) {
			$params=['v'=>$this->apiVersion,'modelVersion'=>$result['modelVersion'],'limit'=>(int)($_GET['limit'] ?? Zotero_ItemEmbeddings::FEED_MAX_ROWS),
				'sinceEmbeddingsVersion'=>$result['nextSince'],'untilEmbeddingsVersion'=>$result['embeddingsVersion']];
			$url=strtok($this->uri,'?') . '?' . http_build_query($params,'','&',PHP_QUERY_RFC3986);
			header('Link: <' . $url . '>; rel="next"');
		}
		echo json_encode($result['items'], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
		$this->end();
	}
}
