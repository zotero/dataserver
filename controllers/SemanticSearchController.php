<?php

/**
 * /search takes query text so web and mobile can use a new server model without installing it.
 * Show partial results while the serving model catches up. An unusable cache returns 503.
 * Desktop feed sync alone creates no search cache. The private /index exchange reads publications
 * and acknowledges searchable writes without creating search demand.
 */

require_once 'ApiController.php';

class SemanticSearchController extends ApiController {
	public function init($extra) {
		$internal = $this->action === 'indexing';
		parent::init($extra);
		$this->allowMethods(['POST']);
		$this->requireContentType('application/json');
		if (strlen($this->body) > 65536) $this->e400('Search request exceeds byte limit');
		if ($internal) {
			if (!$this->permissions->isSuper()) $this->e403();
		}
		else {
			// Library grants include files; public readability alone grants no semantic access.
			if (!$this->userID || !$this->permissions->canAccess($this->objectLibraryID, 'files')) $this->e403('Semantic search requires an authorized owner or member');
		}
		$this->queryParams['format'] = 'json';
		header('Cache-Control: no-store');
	}
	public function handleException(Throwable $e) {
		// ApiController normally includes the request body in error reports.
		$this->body = '';
		if ($this->action === 'search' && $e instanceof HTTPException
				&& $e->getCode() >= 400 && $e->getCode() < 500) {
			$this->{'e' . $e->getCode()}($e->getMessage());
		}
		parent::handleException($e);
	}
	public function indexing() {
		$body = $this->jsonDecode($this->body);
		if (!is_object($body)) $this->e400('Invalid indexing request');
		// Cleanup reads current bindings without model, queue or backend configuration.
		if (!property_exists($body,'refresh') && !property_exists($body,'checkCache')) {
			if (!Z_CONFIG::$EMBEDDING_MODELS) $this->e503('Semantic search is disabled');
			Zotero_ItemEmbeddings::validateModelConfig();
			Zotero_SemanticSearch::validateIndexingConfig();
		}
		echo json_encode(Zotero_SemanticSearch::indexing((int) $this->objectLibraryID, $body), Zotero_ItemEmbeddings::PAGE_JSON_FLAGS);
		$this->end();
	}
	public function search() {
		$body = $this->jsonDecode($this->body);
		if (!is_object($body) || array_diff(array_keys((array) $body), ['query','limit','collectionKeys'])
				|| (property_exists($body, 'collectionKeys') && !is_array($body->collectionKeys))) $this->e400('Invalid search request');
		if (!Z_CONFIG::$EMBEDDING_MODELS || (Z_CONFIG::$SEMANTIC_SEARCH_URL ?? '') === '') $this->e503('Semantic search is disabled');
		Zotero_ItemEmbeddings::validateModelConfig();
		Zotero_SemanticSearch::validateQueryConfig();
		echo json_encode(Zotero_SemanticSearch::search((int) $this->objectLibraryID,
			$body->query ?? null, $body->limit ?? 10, $body->collectionKeys ?? null,
			$this->permissions->canAccess($this->objectLibraryID, 'notes')), JSON_THROW_ON_ERROR);
		$this->end();
	}
}
