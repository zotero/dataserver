<?php
/*
    ***** BEGIN LICENSE BLOCK *****
    
    This file is part of the Zotero Data Server.
    
    Copyright © 2013 Center for History and New Media
                     George Mason University, Fairfax, Virginia, USA
                     http://zotero.org
    
    This program is free software: you can redistribute it and/or modify
    it under the terms of the GNU Affero General Public License as published by
    the Free Software Foundation, either version 3 of the License, or
    (at your option) any later version.
    
    This program is distributed in the hope that it will be useful,
    but WITHOUT ANY WARRANTY; without even the implied warranty of
    MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
    GNU Affero General Public License for more details.
    
    You should have received a copy of the GNU Affero General Public License
    along with this program.  If not, see <http://www.gnu.org/licenses/>.
    
    ***** END LICENSE BLOCK *****
*/

use GeoIp2\Database\Reader;

require('ApiController.php');

class ItemsController extends ApiController {
	public function items() {
		if ($this->isWriteMethod()) {
			// Check for library write access
			if (!$this->permissions->canWrite($this->objectLibraryID)) {
				$this->e403("Write access denied");
			}
			
			// Make sure library hasn't been modified
			if (!$this->singleObject) {
				$libraryTimestampChecked = $this->checkLibraryIfUnmodifiedSinceVersion();
			}
			
			// For multi-object POSTs, the version is bumped per-item inside
			// updateMultipleFromJSON() so that each item's version and data
			// are committed atomically. For single-object writes and DELETEs,
			// bump the version upfront. File mode handles its own version
			// bump in Storage::updateFileItemInfo().
			if (!$this->fileMode && ($this->singleObject || $this->method == 'DELETE')) {
				Zotero_DB::beginTransaction();
				Zotero_Libraries::updateVersionAndTimestamp(
					$this->objectLibraryID,
					!empty($libraryTimestampChecked) ? $_SERVER['HTTP_IF_UNMODIFIED_SINCE_VERSION'] : null
				);
			}
		}
		
		$itemIDs = array();
		$itemKeys = array();
		$results = array();
		$title = "";
		
		if ($this->objectGlobalItemID) {
			$id = $this->objectGlobalItemID;
			$libraryItems = Zotero_GlobalItems::getGlobalItemLibraryItems($id);
			if (!$libraryItems) {
				$this->e404();
			}
			// TODO: Improve pagination
			// Pagination isn't reliable here, because we
			// don't know if library and key exist and if we have permissions
			// to access it, until we actually query specific library and key.
			// Empty object placeholders should be returned where item
			// retrieval fails, or otherwise all items before 'start' must be fetched
			//$start = $this->queryParams['start'];
			$start = 0;
			$limit = $this->queryParams['limit'];
			
			// Group items by libraryID to later query all library's items at once
			$groupedLibraryItems = [];
			for ($i = 0, $len = sizeOf($libraryItems); $i < $len; $i++) {
				list($libraryID, $key) = $libraryItems[$i];
				$groupedLibraryItems[$libraryID][] = $key;
			}
			
			$allResults = ['results' => [], 'total' => 0];
			$this->startTiming('search');
			foreach ($groupedLibraryItems as $libraryID => $keys) {
				if (!$this->permissions->canAccess($libraryID)) {
					continue;
				}
				
				$remaining = $limit - sizeOf($allResults['results']);
				if (!$remaining) {
					// If not adding more items, add approximate total based on number of items from
					// libraryItems array. These might not all exist if they've been deleted recently,
					// but we don't want to keep searching for all items after reaching the limit.
					$allResults['total'] += sizeOf($keys);
					continue;
				}
				
				// Do not pass $this->queryParams directly to prevent
				// other query parameters from influencing Zotero_Items::search
				$params = [
					'format' => $this->queryParams['format'],
					'itemKey' => $keys
				];
				$results = Zotero_Items::search(
					$libraryID,
					false,
					$params
				);
				$allResults['results'] = array_merge(
					$allResults['results'],
					array_slice($results['results'], 0, $remaining)
				);
				$allResults['total'] += $results['total'];
			}
			$this->endTiming('search');
			$this->startTiming('response');
			$this->generateMultiResponse($allResults);
			$this->endTiming('response');
			$this->end();
		}
		
		//
		// Single item
		//
		if ($this->singleObject) {
			if ($this->fileMode) {
				if ($this->fileView) {
					$this->allowMethods(array('HEAD', 'GET', 'POST'));
				}
				else {
					$this->allowMethods(array('HEAD', 'GET', 'PUT', 'POST', 'PATCH'));
				}
			}
			else {
				$this->allowMethods(array('HEAD', 'GET', 'PUT', 'PATCH', 'DELETE', 'COPY'));
			}
			
			$item = Zotero_Items::getByLibraryAndKey($this->objectLibraryID, $this->objectKey);
			if ($item) {
				// If no access to the item, don't show that it exists
				if (!$this->permissions->canAccessObject($item)) {
					$this->e404();
				}
				
				// Don't show an item in publications that doesn't belong there, even if user has
				// access to it
				if ($this->publications
						&& ((!$this->legacyPublications && !$item->inPublications)
							|| $item->deleted)) {
					$this->e404();
				}
				
				// Make sure URL libraryID matches item libraryID
				if ($this->objectLibraryID != $item->libraryID) {
					$this->e404();
				}
				
				// File access mode
				if ($this->fileMode) {
					$this->_handleFileRequest($item);
				}
				
				if ($this->scopeObject) {
					switch ($this->scopeObject) {
						// Remove item from collection
					case 'collections':
						$this->allowMethods(array('DELETE'));
						
						$collection = Zotero_Collections::getByLibraryAndKey($this->objectLibraryID, $this->scopeObjectKey);
						if (!$collection) {
							$this->e404("Collection not found");
						}
						
						if (!$collection->hasItem($item->id)) {
							$this->e404("Item not found in collection");
						}
						
						Zotero_DB::beginTransaction();
						$collection->removeItem($item->id);
						$item->updateVersion($this->userID);
						Zotero_DB::commit();
						
						$this->e204();
						
					default:
						$this->e400();
					}
				}
			}
			else {
				if ($this->isWriteMethod() && $this->fileMode) {
					$this->e404();
				}
			}
			
			if ($this->isWriteMethod()) {
				$item = $this->handleObjectWrite('item', $item ? $item : null);
				// File mode doesn't bump the version, so no transaction was started
				if (!$this->fileMode) {
					Zotero_DB::commit();
				}

				if ($this->apiVersion < 2
						&& ($this->method == 'PUT' || $this->method == 'PATCH')) {
					$this->queryParams['format'] = 'atom';
					$this->queryParams['content'] = ['json'];
				}
			}
			
			if (!$item) {
				$this->e404("Item does not exist");
			}
			if ($this->method == 'COPY'){
				// Method called by the client.
				// Collects all children of an item, groups them by level
				// and sends them to SQS

				if (!isset($_SERVER['HTTP_DESTINATION'])) {
					$this->e400("Destination header is required");
				}
				$destinationLibrary = intval($_SERVER['HTTP_DESTINATION']);
				if (!$this->permissions->canWrite($destinationLibrary)) { 
					$this->e403("No write access to destination library");
				}
				$libraryURI = Zotero_URI::getLibraryURI($destinationLibrary);

				$level = 0;
				$results = [$level => [ $item->toResponseJSON($this->queryParams, $this->permissions)['data'] ], 1 => [], 2 => []];
				$itemsWithChildren = [$level => [ $item ], 1 => [], 2 => []];
				while (sizeof($itemsWithChildren[$level]) > 0) {
					$itemCandidate = array_shift($itemsWithChildren[$level]);
					if ($itemCandidate->isAttachment()) {
						$itemIDs = $itemCandidate->getAnnotations();
					}
					else if ($item->isNote()) {
						$itemIDs = $itemCandidate->getAttachments();
					}
					else {
						$notes = $itemCandidate->getNotes();
						$attachments = $itemCandidate->getAttachments();
						$itemIDs = array_merge($notes, $attachments);
					}
					$this->queryParams['itemIDs'] = $itemIDs;
					if (sizeof($itemIDs) == 0) {
						continue;
					}
					$searchResult = Zotero_Items::search(
						$this->objectLibraryID,
						false,
						$this->queryParams,
						$this->permissions
					);
					$itemsWithChildren[$level+1] = array_merge($itemsWithChildren[$level+1],$searchResult['results'] );
					foreach($searchResult['results'] as $searchItem) {
						$json = $searchItem->toResponseJSON($this->queryParams, $this->permissions)['data'];
						array_push($results[$level+1],$json);
					}
					if (sizeof($itemsWithChildren[$level]) == 0) {
						$level += 1;
					}
				}
				$message = json_encode( [ 'libraryUri' => $libraryURI, 'userID' => $this->objectUserID, 'items' => $results ] );
				Z_SQS::send(Z_CONFIG::$COPY_SQS_URL, $message);
				#echo $message;
				$this->e200();
			}
			
			$this->libraryVersion = $item->version;
			
			if ($this->method == 'HEAD') {
				$this->end();
			}
			
			// Display item
			switch ($this->queryParams['format']) {
				case 'atom':
					$this->responseXML = Zotero_Items::convertItemToAtom(
						$item, $this->queryParams, $this->permissions
					);
					break;
				
				case 'bib':
					echo Zotero_Cite::getBibliographyFromCitationServer(array($item), $this->queryParams);
					break;
				
				case 'csljson':
					// TODO: Use in APIv4
					//$json = Zotero_Cite::getJSONFromItems([$item], true)['items'][0];
					$json = Zotero_Cite::getJSONFromItems(array($item), true);
					echo Zotero_Utilities::formatJSON($json);
					break;
				
				case 'json':
					$json = $item->toResponseJSON($this->queryParams, $this->permissions);
					$this->checkObjectsForLegacySchema('item', [$json]);
					echo Zotero_Utilities::formatJSON($json);
					break;
				
				default:
					$export = Zotero_Translate::doExport([$item], $this->queryParams);
					$this->queryParams['format'] = null;
					header("Content-Type: " . $export['mimeType']);
					echo $export['body'];
					break;
			}
		}
		
		//
		// Multiple items
		//
		else {
			$this->allowMethods(array('HEAD', 'GET', 'POST', 'DELETE'));
			
			// Check for general library access
			if (!$this->publications && !$this->permissions->canAccess($this->objectLibraryID)) {
				$this->e403();
			}
			
			if ($this->publications) {
				// Disabled until it actually works
				/*// Include ETag in My Publications (or, in the future, public collections)
				$this->etag = Zotero_Publications::getETag($this->objectUserID);
				
				// Return 304 if ETag matches
				if (!empty($_SERVER['HTTP_IF_NONE_MATCH']) && $_SERVER['HTTP_IF_NONE_MATCH'] == $this->etag) {
					$this->e304();
				}*/
				
				// TEMP: Remove after integrated publications upgrade
				$this->libraryVersion = Zotero_Libraries::getUpdatedVersion($this->objectLibraryID);
			}
			// Last-Modified-Version otherwise
			else {
				$this->libraryVersion = Zotero_Libraries::getUpdatedVersion($this->objectLibraryID);
			}
			
			if ($this->scopeObject) {
				$this->allowMethods(array('GET', 'POST'));
				
				switch ($this->scopeObject) {
					case 'collections':
						// TEMP
						if (Zotero_ID::isValidKey($this->scopeObjectKey)) {
							$collection = Zotero_Collections::getByLibraryAndKey($this->objectLibraryID, $this->scopeObjectKey);
						}
						else {
							$collection = false;
						}
						if (!$collection) {
							// If old collectionID, redirect
							if ($this->method == 'GET' && Zotero_Utilities::isPosInt($this->scopeObjectKey)) {
								$collection = Zotero_Collections::get($this->objectLibraryID, $this->scopeObjectKey);
								if ($collection) {
									$qs = !empty($_SERVER['QUERY_STRING']) ? '?' . $_SERVER['QUERY_STRING'] : '';
									$base = Zotero_API::getCollectionURI($collection);
									$suffix = $this->subset == 'top' ? '/top' : '';
									$this->redirect($base . "/items$suffix" . $qs, 301);
								}
							}
							
							$this->e404("Collection not found");
						}
						
						// Add items to collection
						if ($this->method == 'POST') {
							$itemKeys = explode(' ', $this->body);
							
							$items = [];
							$itemIDs = [];
							foreach ($itemKeys as $key) {
								try {
									$item = Zotero_Items::getByLibraryAndKey($this->objectLibraryID, $key);
								}
								catch (Exception $e) {
									if ($e->getCode() == Z_ERROR_OBJECT_LIBRARY_MISMATCH) {
										$item = false;
									}
									else {
										throw ($e);
									}
								}
								
								if (!$item) {
									throw new Exception("Item '$key' not found in library", Z_ERROR_INVALID_INPUT);
								}
								
								if ($item->getSource()) {
									throw new Exception("Child items cannot be added to collections directly", Z_ERROR_INVALID_INPUT);
								}
								$items[] = $item;
								$itemIDs[] = $item->id;
							}
							
							Zotero_DB::beginTransaction();
							Zotero_Libraries::updateVersionAndTimestamp(
								$this->objectLibraryID,
								!empty($libraryTimestampChecked) ? $_SERVER['HTTP_IF_UNMODIFIED_SINCE_VERSION'] : null
							);
							$collection->addItems($itemIDs);
							Zotero_Items::updateVersions($items, $this->userID);
							Zotero_DB::commit();
							$this->libraryVersion = Zotero_Libraries::getUpdatedVersion($this->objectLibraryID);

							$this->e204();
						}
						
						if ($this->subset == 'top' || $this->apiVersion < 2) {
							$title = "Top-Level Items in Collection ‘" . $collection->name . "’";
							$itemIDs = $collection->getItems();
						}
						else {
							$title = "Items in Collection ‘" . $collection->name . "’";
							$itemIDs = $collection->getItems(true);
						}
						break;
					
					case 'tags':
						if ($this->apiVersion >= 2) {
							$this->e404();
						}
						
						$this->allowMethods(array('GET'));
						
						$tagIDs = Zotero_Tags::getIDs($this->objectLibraryID, $this->scopeObjectName);
						if (!$tagIDs) {
							$this->e404("Tag not found");
						}
						
						foreach ($tagIDs as $tagID) {
							$tag = new Zotero_Tag;
							$tag->libraryID = $this->objectLibraryID;
							$tag->id = $tagID;
							// Use a real tag name, in case case differs
							if (!$title) {
								$title = "Items of Tag ‘" . $tag->name . "’";
							}
							$itemKeys = array_merge($itemKeys, $tag->getLinkedItems(true));
						}
						$itemKeys = array_unique($itemKeys);
						
						break;
					
					default:
						$this->e404();
				}
			}
			else {
				// Top-level items
				if ($this->subset == 'top') {
					$this->allowMethods(array('GET'));
					
					$title = "Top-Level Items";
					$this->startTiming('search');
					$results = Zotero_Items::search(
						$this->objectLibraryID,
						true,
						$this->queryParams,
						$this->permissions
					);
					$this->endTiming('search');
				}
				// Deleted items
				else if ($this->subset == 'trash') {
					$this->allowMethods(array('GET'));
					
					$title = "Deleted Items";
					$this->queryParams['includeTrashed'] = true;
					$this->queryParams['trashedItemsOnly'] = true;
					$this->startTiming('search');
					$results = Zotero_Items::search(
						$this->objectLibraryID,
						false,
						$this->queryParams,
						$this->permissions
					);
					$this->endTiming('search');
				}
				else if ($this->subset == 'children') {
					$item = Zotero_Items::getByLibraryAndKey($this->objectLibraryID, $this->objectKey);
					if (!$item) {
						$this->e404("Item not found");
					}
					
					// Don't show child items in publications mode of an item not in publications
					if ($this->publications && !$item->inPublications) {
						$this->e404("Item not found");
					}
					
					if ($item->isAttachment()
							&& !$item->isPDFAttachment()
							&& !$item->isEPUBAttachment()
							&& !$item->isHTMLAttachment()) {
						$this->e400("/children can only be called on PDF, EPUB, and snapshot attachments");
					}
					
					// Create new child items
					if ($this->method == 'POST') {
						if ($this->apiVersion >= 2) {
							$this->allowMethods(array('GET'));
						}
						
						Zotero_DB::beginTransaction();

						$obj = $this->jsonDecode($this->body);
						$this->startTiming('write');
						$results = Zotero_Items::updateMultipleFromJSON(
							$obj,
							$this->queryParams,
							$this->objectLibraryID,
							$this->userID,
							$this->permissions,
							$libraryTimestampChecked ? 0 : 1,
							$item
						);
						$this->endTiming('write');

						Zotero_DB::commit();
						$this->libraryVersion = Zotero_Libraries::getUpdatedVersion($this->objectLibraryID);

						if ($cacheKey = $this->getWriteTokenCacheKey()) {
							Z_Core::$MC->set($cacheKey, true, $this->writeTokenCacheTime);
						}
						
						$uri = Zotero_API::getItemsURI($this->objectLibraryID);
						$keys = array_merge(
							get_object_vars($results['success']),
							get_object_vars($results['unchanged'])
						);
						$queryString = "itemKey="
							. urlencode(implode(",", $keys))
							. "&format=atom&content=json&order=itemKeyList&sort=asc";
						if ($this->apiKey) {
							$queryString .= "&key=" . $this->apiKey;
						}
						$uri .= "?" . $queryString;
						$this->queryParams = Zotero_API::parseQueryParams($queryString, $this->action, false);
						$this->responseCode = 201;
						
						$title = "Items";
						$this->startTiming('search');
						$results = Zotero_Items::search(
							$this->objectLibraryID,
							false,
							$this->queryParams,
							$this->permissions
						);
						$this->endTiming('search');
					}
					// Display items
					else {
						$title = "Child Items of ‘" . $item->getDisplayTitle() . "’";
						if ($item->isAttachment()) {
							$itemIDs = $item->getAnnotations();
						}
						else if ($item->isNote()) {
							$itemIDs = $item->getAttachments();
						}
						else {
							$notes = $item->getNotes();
							$attachments = $item->getAttachments();
							$itemIDs = array_merge($notes, $attachments);
						}
					}
				}
				// All items
				else {
					// Create new items
					if ($this->method == 'POST') {
						$this->queryParams['format'] = 'writereport';
						
						$obj = $this->jsonDecode($this->body);
						
						// Server-side translation
						if (isset($obj->url)) {
							if ($this->apiVersion < 2) {
								$this->e501("URL translation requires APIv2 or later");
							}
							
							$results = Zotero_Items::addFromURL(
								$obj,
								$this->queryParams,
								$this->objectLibraryID,
								$this->userID,
								$this->permissions
							);
							
							// Multiple choices
							if ($results instanceof stdClass) {
								$this->queryParams['format'] = null;
								header("Content-Type: application/json");
								echo Zotero_Utilities::formatJSON([
									'url' => $obj->url,
									'token' => $results->token,
									'items' => $results->select
								]);
								$this->e300();
							}
							// Error from translation server
							else if (is_int($results)) {
								switch ($results) {
									case 501:
										$this->e501("No translators found for URL");
										break;
									
									default:
										$this->e500("Error translating URL");
								}
							}
							
							// Return write status report
						}
						// Uploaded items
						else {
							if ($this->apiVersion < 2) {
								Zotero_DB::beginTransaction();
							}
							
							$this->startTiming('write');
							$results = Zotero_Items::updateMultipleFromJSON(
								$obj,
								$this->queryParams,
								$this->objectLibraryID,
								$this->userID,
								$this->permissions,
								$libraryTimestampChecked ? 0 : 1,
								null,
								!empty($libraryTimestampChecked)
									? $_SERVER['HTTP_IF_UNMODIFIED_SINCE_VERSION'] : null
							);
							$this->endTiming('write');
							$this->libraryVersion = Zotero_Libraries::getUpdatedVersion($this->objectLibraryID);

							if ($this->apiVersion < 2) {
								Zotero_DB::commit();
								
								$uri = Zotero_API::getItemsURI($this->objectLibraryID);
								$keys = array_merge(
									get_object_vars($results['success']),
									get_object_vars($results['unchanged'])
								);
								$queryString = "itemKey="
									. urlencode(implode(",", $keys))
									. "&format=atom&content=json&order=itemKeyList&sort=asc";
								if ($this->apiKey) {
									$queryString .= "&key=" . $this->apiKey;
								}
								$uri .= "?" . $queryString;
								$this->queryParams = Zotero_API::parseQueryParams($queryString, $this->action, false);
								$this->responseCode = 201;
								
								$title = "Items";
								$this->startTiming('search');
								$results = Zotero_Items::search(
									$this->objectLibraryID,
									false,
									$this->queryParams,
									$this->permissions
								);
								$this->endTiming('search');
							}
						}
						
						if ($cacheKey = $this->getWriteTokenCacheKey()) {
							Z_Core::$MC->set($cacheKey, true, $this->writeTokenCacheTime);
						}
					}
					// Delete items
					else if ($this->method == 'DELETE') {
						$this->startTiming('write');
						foreach ($this->queryParams['itemKey'] as $itemKey) {
							Zotero_Items::delete($this->objectLibraryID, $itemKey);
						}
						$this->endTiming('write');
						Zotero_DB::commit();
						$this->e204();
					}
					// Display items
					else {
						$title = "Items";
						$this->startTiming('search');
						$results = Zotero_Items::search(
							$this->objectLibraryID,
							false,
							$this->queryParams,
							$this->permissions
						);
						$this->endTiming('search');
					}
				}
			}
			
			if ($itemIDs || $itemKeys) {
				if ($itemIDs) {
					$this->queryParams['itemIDs'] = $itemIDs;
				}
				if ($itemKeys) {
					$this->queryParams['itemKey'] = $itemKeys;
				}
				$this->startTiming('search');
				$results = Zotero_Items::search(
					$this->objectLibraryID,
					$this->subset == 'top',
					$this->queryParams,
					$this->permissions
				);
				$this->endTiming('search');
			}
			
			if ($this->queryParams['format'] == 'bib') {
				$maxBibItems = Zotero_API::MAX_BIBLIOGRAPHY_ITEMS;
				if (isset($results['total']) && $results['total'] > $maxBibItems) {
					$this->e413("Cannot generate bibliography with more than $maxBibItems items");
				}
			}
			
			// On a full-text search in a library whose full-text index has been
			// deindexed, automatically enqueue a rebuild, and flag the response so
			// clients know the full-text half of the results is missing until the
			// rebuild finishes. Advisory only -- if the state read or enqueue
			// fails, return the search normally without the header.
			if (!empty($this->queryParams['q']) && $this->queryParams['qmode'] == 'everything') {
				try {
					if (Zotero_FullText::reindexLibraryIfDeindexed($this->objectLibraryID)) {
						header("Zotero-Full-Text-Reindexing: 1");
					}
				}
				catch (Exception $e) {
					Z_Core::logError($e);
				}
			}
			
			$this->startTiming('response');
			$this->generateMultiResponse($results, $title);
			$this->endTiming('response');
		}
		
		$this->end();
	}
	
	
	private function generateMultiResponse($results, $title='') {
		$options = [
			'action' => $this->action,
			'uri' => $this->uri,
			'results' => $results,
			'requestParams' => $this->queryParams,
			'permissions' => $this->permissions,
			'head' => $this->method == 'HEAD'
		];
		$format = $this->queryParams['format'];
		
		switch ($format) {
			case 'atom':
				$this->responseXML = Zotero_API::multiResponse(
					array_merge(
						$options,
						[
							'title' => $this->getFeedNamePrefix($this->objectLibraryID) . $title
						]
					)
				);
				break;
			
			case 'bib':
				if ($this->method == 'HEAD') {
					break;
				}
				if (isset($results['results'])) {
					echo Zotero_Cite::getBibliographyFromCitationServer($results['results'], $this->queryParams);
				}
				break;
			
			case 'csljson':
			case 'json':
			case 'keys':
			case 'versions':
			case 'writereport':
				if ($format == 'json') {
					$options['asObject'] = true;
				}
				
				$response = Zotero_API::multiResponse($options);
				
				if ($format == 'json') {
					$this->checkObjectsForLegacySchema('item', $response);
					echo Zotero_Utilities::formatJSON($response);
				}
				break;
			
			default:
				if (Zotero_Translate::isExportFormat($format)) {
					Zotero_API::multiResponse($options);
					$this->queryParams['format'] = null;
				}
				else {
					throw new Exception("Unexpected format '$format'");
				}
		}
	}
	
	
	/**
	 * Handle S3 request
	 *
	 * Permission-checking provided by items()
	 */
	private function _handleFileRequest($item) {
		if (!$this->permissions->canAccess($this->objectLibraryID, 'files')
				// Check access on specific item, for My Publications files
				&& !$this->permissions->canAccessObject($item)) {
			$this->e403();
		}
		
		$this->allowMethods(array('HEAD', 'GET', 'POST', 'PATCH'));
		
		if (!$item->isAttachment()) {
			$this->e400("Item is not an attachment");
		}
		
		// File info for 4.0 client sync
		//
		// Use of HEAD method was discontinued after 2.0.8/2.1b1 due to
		// compatibility problems with proxies and security software
		if ($this->method == 'GET' && $this->fileMode == 'info') {
			$info = Zotero_Storage::getLocalFileItemInfo($item);
			if (!$info) {
				$this->e404();
			}
			StatsD::increment("storage.info", 1);
			/*
			header("Last-Modified: " . gmdate('r', $info['uploaded']));
			header("Content-Type: " . $info['type']);
			*/
			header("Content-Length: " . $info['size']);
			header("ETag: " . $info['hash']);
			header("X-Zotero-Filename: " . $info['filename']);
			header("X-Zotero-Modification-Time: " . $info['mtime']);
			header("X-Zotero-Compressed: " . ($info['zip'] ? 'Yes' : 'No'));
			header_remove("X-Powered-By");
			$this->end();
		}
		
		// File viewing/download
		//
		// TEMP: allow POST for snapshot viewing until using session auth
		else if ($this->method == 'GET') {
			$info = Zotero_Storage::getLocalFileItemInfo($item);
			if (!$info) {
				$this->e404();
			}
			
			// Return 404 to non-members for files in PublicClosed groups
			// TODO: Move this into Permissions
			$type = Zotero_Libraries::getType($this->objectLibraryID);
			if ($type == 'group') {
				$groupID = Zotero_Groups::getGroupIDFromLibraryID($this->objectLibraryID);
				$group = Zotero_Groups::get($groupID);
				if ($group->type == 'PublicClosed'
						&& !$this->permissions->canAccess($this->objectLibraryID, 'files')) {
					$this->e404();
				}
			}
			
			// File viewing
			if ($this->fileView || $this->fileViewURL) {
				
				$url = Zotero_Attachments::getTemporaryURL($item);
				if (!$url) {
					$this->e500();
				}
				
				if ($this->fileViewURL) {
					header('Content-Type: text/plain');
					echo $url . "\n";
					$this->end();
				}
				StatsD::increment("storage.view", 1);
				$this->redirect($url);
				exit;
			}
			
			// File download
			$url = Zotero_Storage::getDownloadURL($item, 60);
			if (!$url) {
				$this->e404();
			}
			
			// Provide some headers to let 5.0 client skip download
			header("Zotero-File-Modification-Time: {$info['mtime']}");
			header("Zotero-File-MD5: {$info['hash']}");
			header("Zotero-File-Size: {$info['size']}");
			header("Zotero-File-Compressed: " . ($info['zip'] ? 'Yes' : 'No'));
			
			StatsD::increment("storage.download", 1);
			
			// TODO: Move to config shared with Storage.inc.php
			$attachmentProxy = false;
			try {
				$db = Z_ENV_BASE_PATH . 'misc/GeoLite2-City.mmdb';
				if (file_exists($db)) {
					$reader = new Reader($db);
					$ip = IPAddress::getIP();
					$record = $reader->city($ip);
					$country = $record->country->isoCode;
					$proxiedCountries = ['CN'];
					$attachmentProxy = in_array($country, $proxiedCountries);
				}
			}
			catch (\GeoIp2\Exception\AddressNotFoundException $e) {
				Z_Core::logError("IP address $ip not in GeoIP database");
			}
			catch (Exception $e) {
				Z_Core::logError($e);
			}
			
			if ($attachmentProxy) {
				$url = Zotero_Attachments::getTemporaryURL($item, true);
				if (!$url) {
					$this->e500();
				}
			}
			
			$this->redirect($url);
			exit;
		}
		
		else if ($this->method == 'POST' || $this->method == 'PATCH') {
			if (!$item->isStoredFileAttachment()) {
				$this->e400("Cannot upload file for linked file/URL attachment item");
			}
			
			$libraryID = $item->libraryID;
			$type = Zotero_Libraries::getType($libraryID);
			if ($type == 'group') {
				$groupID = Zotero_Groups::getGroupIDFromLibraryID($libraryID);
				$group = Zotero_Groups::get($groupID);
				if (!$group->userCanEditFiles($this->userID)) {
					$this->e403("You do not have file editing access");
				}
			}
			else {
				$group = null;
			}
			
			if (empty($_SERVER['HTTP_IF_MATCH']) && empty($_SERVER['HTTP_IF_NONE_MATCH'])) {
				$this->e428("If-Match/If-None-Match header not provided");
			}
			
			if (!empty($_SERVER['HTTP_IF_MATCH'])) {
				if (!preg_match('/^"?([a-f0-9]{32})"?$/', $_SERVER['HTTP_IF_MATCH'], $matches)) {
					$this->e400("Invalid ETag in If-Match header");
				}
				
				if (!$item->attachmentStorageHash) {
					$this->e412("If-Match set but file does not exist");
				}
				
				if ($item->attachmentStorageHash != $matches[1]) {
					$this->libraryVersion = $item->version;
					$this->libraryVersionOnFailure = true;
					$this->e412("ETag does not match current version of file");
				}
			}
			else {
				if ($_SERVER['HTTP_IF_NONE_MATCH'] != "*") {
					$this->e400("Invalid value for If-None-Match header");
				}
				
				if ($item->attachmentStorageHash) {
					$this->libraryVersion = $item->version;
					$this->libraryVersionOnFailure = true;
					$this->e412("If-None-Match: * set but file exists");
				}
			}
			
			//
			// Upload authorization
			//
			if (!isset($_POST['update']) && !isset($_REQUEST['upload'])) {
				$info = new Zotero_StorageFileInfo;
				
				// Validate upload metadata
				if (empty($_REQUEST['md5'])) {
					$this->e400('MD5 hash not provided');
				}
				if (!preg_match('/[abcdefg0-9]{32}/', $_REQUEST['md5'])) {
					$this->e400('Invalid MD5 hash');
				}
				if (!isset($_REQUEST['filename']) || $_REQUEST['filename'] === "") {
					$this->e400('Filename not provided');
				}
				
				// Multi-file upload
				//
				// For ZIP files, the filename and hash of the ZIP file are different from those
				// of the main file. We use the former for S3, and we store the latter in the
				// upload log to set the attachment metadata with them on file registration.
				if (!empty($_REQUEST['zipMD5'])) {
					if (!preg_match('/[abcdefg0-9]{32}/', $_REQUEST['zipMD5'])) {
						$this->e400('Invalid ZIP MD5 hash');
					}
					if (empty($_REQUEST['zipFilename'])) {
						$this->e400('ZIP filename not provided');
					}
					$info->zip = true;
					$info->hash = $_REQUEST['zipMD5'];
					$info->filename = $_REQUEST['zipFilename'];
					$info->itemFilename = $_REQUEST['filename'];
					$info->itemHash = $_REQUEST['md5'];
				}
				else if (!empty($_REQUEST['zipFilename'])) {
					$this->e400('ZIP MD5 hash not provided');
				}
				// Single-file upload
				else {
					$info->zip = !empty($_REQUEST['zip']);
					
					$info->filename = $_REQUEST['filename'];
					$info->hash = $_REQUEST['md5'];
				}
				
				if (empty($_REQUEST['mtime'])) {
					$this->e400('File modification time not provided');
				}
				$info->mtime = $_REQUEST['mtime'];
				
				if (!isset($_REQUEST['filesize'])) {
					$this->e400('File size not provided');
				}
				$info->size = $_REQUEST['filesize'];
				if (!is_numeric($info->size)) {
					$this->e400("Invalid file size");
				}
				// TEMP: Until the client supports multi-part upload
				if ($info->size > 4000000000) {
					$this->e400("Files above 4 GB are not currently supported");
				}
				
				$info->contentType = $_REQUEST['contentType'] ?? null;
				if ($info->contentType && !preg_match("/^[a-zA-Z0-9\-\/]+$/", $info->contentType)) {
					$info->contentType = null;
				}
				
				$info->charset = $_REQUEST['charset'] ?? null;
				if ($info->charset && !preg_match("/^[a-zA-Z0-9\-]+$/", $info->charset)) {
					$info->charset = null;
				}
				
				$contentTypeHeader = $info->contentType . (($info->contentType && $info->charset) ? "; charset=" . $info->charset : "");
				
				// Reject file if it would put account over quota
				if ($group) {
					$quota = Zotero_Storage::getEffectiveUserQuota($group->ownerUserID);
					$usage = Zotero_Storage::getUserUsage($group->ownerUserID, 'b');
				}
				else {
					$quota = Zotero_Storage::getEffectiveUserQuota($this->objectUserID);
					$usage = Zotero_Storage::getUserUsage($this->objectUserID, 'b');
				}
				$requestedMB = round(($usage['total'] + $info->size) / 1024 / 1024, 1);
				if ($requestedMB > $quota) {
					StatsD::increment("storage.upload.quota", 1);
					$usageMB = round($usage['total'] / 1024 / 1024, 1);
					header("Zotero-Storage-Usage: $usageMB");
					header("Zotero-Storage-Quota: $quota");
					header("Zotero-Storage-UserID: ". ($group ? $group->ownerUserID : $this->objectUserID));
					if (!empty(Z_CONFIG::$STORAGE_BANNER_ENABLED)) {
						header("Zotero-Storage-Banner: 1");
					}
					$this->e413("File would exceed quota ($requestedMB > $quota)");
				}
				
				Zotero_DB::query("SET TRANSACTION ISOLATION LEVEL SERIALIZABLE");
				Zotero_DB::beginTransaction();
				
				// See if file exists with this filename
				$localInfo = Zotero_Storage::getLocalFileInfo($info);
				if ($localInfo) {
					$storageFileID = $localInfo['storageFileID'];
					
					// Verify file size
					if ($localInfo['size'] != $info->size) {
						error_log("Specified file size incorrect for existing file "
							. $info->hash . "/" . $info->filename
							. " ({$localInfo['size']} != {$info->size})");
						$this->e400("Specified file size incorrect for known file");
					}
				}
				// If not found, see if there's a copy with a different name
				else {
					$oldStorageFileID = Zotero_Storage::getFileByHash($info->hash, $info->zip);
					if ($oldStorageFileID) {
						// Verify file size
						$localInfo = Zotero_Storage::getFileInfoByID($oldStorageFileID);
						if ($localInfo['size'] != $info->size) {
							error_log(
								"Specified file size incorrect for duplicated file "
								. $info->hash . "/" . $info->filename
								. " ({$localInfo['size']} != {$info->size})"
							);
							$this->e400("Specified file size incorrect for known file");
						}
						
						// Create new file on S3 with new name
						$storageFileID = Zotero_Storage::duplicateFile(
							$oldStorageFileID,
							$info->filename,
							$info->zip,
							$contentTypeHeader
						);
					}
				}
				
				// If we already have a file, add/update storageFileItems row and stop
				if (!empty($storageFileID)) {
					Zotero_Storage::updateFileItemInfo($item, $storageFileID, $info);
					Zotero_DB::commit();
					
					StatsD::increment("storage.upload.existing", 1);
					
					$this->queryParams['format'] = null;
					header('Content-Type: application/json');
					$this->libraryVersion = $item->version;
					echo json_encode(array('exists' => 1));
					$this->end();
				}
				
				Zotero_DB::commit();
				
				// Add request to upload queue
				$uploadKey = Zotero_Storage::queueUpload($this->userID, $info);
				// User over queue limit
				if (!$uploadKey) {
					header('Retry-After: ' . Zotero_Storage::$uploadQueueTimeout);
					if (rand(0, 1)) {
						$this->e429("Too many queued uploads");
					}
					else if (rand(0, 1)) {
						$this->e400("Too many queued uploads");
					}
					else {
						$this->e503("Too many queued uploads");
					}
				}
				
				StatsD::increment("storage.upload.new", 1);
				
				if (!empty($_REQUEST['params']) && $_REQUEST['params'] == "1") {
					// TODO: Move to config shared with Storage.inc.php
					$attachmentProxy = false;
					try {
						$db = Z_ENV_BASE_PATH . 'misc/GeoLite2-City.mmdb';
						if (file_exists($db)) {
							$reader = new Reader($db);
							$ip = IPAddress::getIP();
							$record = $reader->city($ip);
							$country = $record->country->isoCode;
							$proxiedCountries = ['CN'];
							$attachmentProxy = in_array($country, $proxiedCountries);
						}
					}
					catch (\GeoIp2\Exception\AddressNotFoundException $e) {
						Z_Core::logError("IP address $ip not in GeoIP database");
					}
					catch (Exception $e) {
						Z_Core::logError($e);
					}
					
					$params = [
						"url" => $attachmentProxy
							? Zotero_Attachments::getTemporaryUploadURL($item)
							: Zotero_Storage::getUploadBaseURL(),
						"params" => []
					];
					foreach (Zotero_Storage::generateUploadPOSTParams($item, $info) as $key=>$val) {
						$params['params'][$key] = $val;
					}
				}
				else {
					$params = Zotero_Storage::getUploadPOSTData($item, $info);
				}
				
				$params['uploadKey'] = $uploadKey;
				
				$this->queryParams['format'] = null;
				header('Content-Type: application/json');
				echo json_encode($params);
				exit;
			}
			
			//
			// API partial upload and post-upload file registration
			//
			if (isset($_REQUEST['upload'])) {
				$uploadKey = $_REQUEST['upload'];
				
				if (!$uploadKey) {
					$this->e400("Upload key not provided");
				}
				
				$info = Zotero_Storage::getUploadInfo($uploadKey);
				if (!$info) {
					$this->e400("Upload key not found");
				}
				
				// Partial upload
				if ($this->method == 'PATCH') {
					if (empty($_REQUEST['algorithm'])) {
						throw new Exception("Algorithm not specified", Z_ERROR_INVALID_INPUT);
					}
					
					$storageFileID = Zotero_Storage::patchFile($item, $info, $_REQUEST['algorithm'], $this->body);
				}
				// Full upload
				else {
					$remoteInfo = Zotero_Storage::getRemoteFileInfo($info);
					if (!$remoteInfo) {
						error_log("Remote file {$info->hash}/{$info->filename} not found");
						$this->e400("Remote file not found");
					}
					if ($remoteInfo->size != $info->size) {
						error_log("Uploaded file size does not match "
							. "({$remoteInfo->size} != {$info->size}) "
							. "for file {$info->hash}/{$info->filename}");
					}
				}
				
				// Set an automatic shared lock in getLocalFileInfo() to prevent
				// two simultaneous transactions from adding a file
				Zotero_DB::query("SET TRANSACTION ISOLATION LEVEL SERIALIZABLE");
				Zotero_DB::beginTransaction();
				
				if (!isset($storageFileID)) {
					// Check if file already exists, which can happen if two identical
					// files are uploaded simultaneously
					$fileInfo = Zotero_Storage::getLocalFileInfo($info);
					if ($fileInfo) {
						$storageFileID = $fileInfo['storageFileID'];
					}
					// If file doesn't exist, add it
					else {
						$storageFileID = Zotero_Storage::addFile($info);
					}
				}
				Zotero_Storage::updateFileItemInfo($item, $storageFileID, $info);
				Zotero_Storage::markUploadAsCompleted($uploadKey);
				
				Zotero_DB::commit();
				
				header("HTTP/1.1 204 No Content");
				header("Last-Modified-Version: " . $item->version);
				exit;
			}
			
			
			//
			// Client post-upload file registration
			//
			if (isset($_POST['update'])) {
				$this->allowMethods(array('POST'));
				
				if (empty($_POST['mtime'])) {
					throw new Exception('File modification time not provided');
				}
				
				$uploadKey = $_POST['update'];
				
				$info = Zotero_Storage::getUploadInfo($uploadKey);
				if (!$info) {
					$this->e400("Upload key not found");
				}
				
				$remoteInfo = Zotero_Storage::getRemoteFileInfo($info);
				if (!$remoteInfo) {
					$this->e400("Remote file not found");
				}
				if (!isset($info->size)) {
					throw new Exception("Size information not available");
				}
				
				$info->mtime = $_POST['mtime'];
				
				// Set an automatic shared lock in getLocalFileInfo() to prevent
				// two simultaneous transactions from adding a file
				Zotero_DB::query("SET TRANSACTION ISOLATION LEVEL SERIALIZABLE");
				Zotero_DB::beginTransaction();
				
				// Check if file already exists, which can happen if two identical
				// files are uploaded simultaneously
				$fileInfo = Zotero_Storage::getLocalFileInfo($info);
				if ($fileInfo) {
					$storageFileID = $fileInfo['storageFileID'];
				}
				else {
					$storageFileID = Zotero_Storage::addFile($info);
				}
				
				Zotero_Storage::updateFileItemInfo($item, $storageFileID, $info);
				Zotero_Storage::markUploadAsCompleted($uploadKey);
				
				Zotero_DB::commit();
				
				header("HTTP/1.1 204 No Content");
				exit;
			}
			
			throw new Exception("Invalid request", Z_ERROR_INVALID_INPUT);
		}
		exit;
	}
}
