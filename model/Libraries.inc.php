<?
/*
    ***** BEGIN LICENSE BLOCK *****
    
    This file is part of the Zotero Data Server.
    
    Copyright © 2010 Center for History and New Media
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

class Zotero_Libraries {
	private static $libraryTypeCache = array();
	private static $libraryJSONCache = [];
	private static $originalVersions = array();
	private static $updatedVersions = array();
	
	public static function add($type, $shardID) {
		if (!$shardID) {
			throw new Exception('$shardID not provided');
		}
		
		Zotero_DB::beginTransaction();
		
		$sql = "INSERT INTO libraries (libraryType, shardID) VALUES (?,?)";
		$libraryID = Zotero_DB::query($sql, array($type, $shardID));
		
		$sql = "INSERT INTO shardLibraries (libraryID, libraryType) VALUES (?,?)";
		Zotero_DB::query($sql, array($libraryID, $type), $shardID);
		
		Zotero_DB::commit();
		
		return $libraryID;
	}
	
	
	public static function exists($libraryID) {
		$sql = "SELECT COUNT(*) FROM libraries WHERE libraryID=?";
		return !!Zotero_DB::valueQuery($sql, $libraryID);
	}

	/**
	 * Per-library full-text index state lives in the shared DynamoDB table
	 * (Z_CONFIG::$FULLTEXT_INDEXING_TABLE), since the full-text indexer Lambda gates
	 * indexing on it and can't reach the MySQL master.
	 *
	 * - 'deindexed' (BOOL): the library's full text was removed from the index by an
	 *   external producer (the purge script). Absent item or absent/false attribute
	 *   means not deindexed.
	 * - 'reindexing' (N, Unix timestamp): when a rebuild was last enqueued. Set here
	 *   via claimFullTextReindex() and removed by the reindexer Lambda when the
	 *   refill completes.
	 */
	public static function getFullTextIndexState($libraryID) {
		$ddb = Z_Core::$AWS->createDynamoDb();
		$result = $ddb->getItem([
			'TableName' => Z_CONFIG::$FULLTEXT_INDEXING_TABLE,
			'Key' => [
				'pk' => ['S' => "LIBRARY#$libraryID"],
				'sk' => ['S' => "STATE"]
			],
			'ProjectionExpression' => 'deindexed, reindexing, indexableCount',
			'ConsistentRead' => true
		]);
		return [
			'deindexed' => isset($result['Item']['deindexed']['BOOL'])
				&& $result['Item']['deindexed']['BOOL'] === true,
			'reindexing' => isset($result['Item']['reindexing']['N'])
				? (int) $result['Item']['reindexing']['N'] : null,
			// Objects the last reindex enqueued (= what's actually in S3); null if never reindexed
			'indexableCount' => isset($result['Item']['indexableCount']['N'])
				? (int) $result['Item']['indexableCount']['N'] : null
		];
	}

	/**
	 * Atomically claim a full-text rebuild -- clear the deindexed flag and stamp
	 * 'reindexing' with the current time, so concurrent requests can't enqueue
	 * duplicate rebuilds. By default the claim succeeds only if the library is
	 * currently deindexed. To re-claim a stalled rebuild instead, pass the stale
	 * timestamp, and the claim succeeds only if 'reindexing' still holds that value.
	 *
	 * Returns false if another request claimed the rebuild first
	 */
	public static function claimFullTextReindex($libraryID, $staleReindexTime = null) {
		$ddb = Z_Core::$AWS->createDynamoDb();
		$params = [
			'TableName' => Z_CONFIG::$FULLTEXT_INDEXING_TABLE,
			'Key' => [
				'pk' => ['S' => "LIBRARY#$libraryID"],
				'sk' => ['S' => "STATE"]
			],
			// UpdateItem (not PutItem) so other attributes on the STATE item -- e.g.
			// the reindex checkpoint -- survive. Clearing sets deindexed=false; never
			// delete.
			'UpdateExpression' => 'SET deindexed = :false, reindexing = :now',
			'ExpressionAttributeValues' => [
				':false' => ['BOOL' => false],
				':now' => ['N' => (string) time()]
			]
		];
		if ($staleReindexTime !== null) {
			$params['ConditionExpression'] = 'reindexing = :stale';
			$params['ExpressionAttributeValues'][':stale'] = ['N' => (string) $staleReindexTime];
		}
		else {
			$params['ConditionExpression'] = 'deindexed = :true';
			$params['ExpressionAttributeValues'][':true'] = ['BOOL' => true];
		}
		try {
			$ddb->updateItem($params);
		}
		catch (\Aws\DynamoDb\Exception\DynamoDbException $e) {
			if ($e->getAwsErrorCode() == 'ConditionalCheckFailedException') {
				return false;
			}
			throw $e;
		}
		return true;
	}


	/**
	 * Record that a library's items were searched, for search-index eviction
	 *
	 * Stamps lastMetadataSearch (any quick search) and lastFullTextSearch (everything-mode
	 * searches) on the library's indexing STATE item in DynamoDB. Eviction windows are months,
	 * so throttle to one write per library/mode per day via memcached.
	 */
	public static function recordItemSearch($libraryID, $fullText = false) {
		$attrs = [];
		if (Z_Core::$MC->add("lastMetadataSearchStamped_$libraryID", 1, 86400)) {
			$attrs[] = 'lastMetadataSearch';
		}
		if ($fullText && Z_Core::$MC->add("lastFullTextSearchStamped_$libraryID", 1, 86400)) {
			$attrs[] = 'lastFullTextSearch';
		}
		if (!$attrs) {
			return;
		}
		try {
			$ddb = Z_Core::$AWS->createDynamoDb();
			$ddb->updateItem([
				'TableName' => Z_CONFIG::$FULLTEXT_INDEXING_TABLE,
				'Key' => [
					'pk' => ['S' => "LIBRARY#$libraryID"],
					'sk' => ['S' => "STATE"]
				],
				'UpdateExpression' => 'SET ' . implode(', ', array_map(
					function ($attr) {
						return "$attr = :now";
					},
					$attrs
				)),
				'ExpressionAttributeValues' => [
					':now' => ['N' => (string) time()]
				]
			]);
		}
		catch (Exception $e) {
			Z_Core::logError("WARNING: Failed to stamp " . implode("/", $attrs)
				. " for library $libraryID: " . $e->getMessage());
		}
	}


	public static function getName($libraryID) {
		$type = self::getType($libraryID);
		switch ($type) {
			case 'user':
				$userID = Zotero_Users::getUserIDFromLibraryID($libraryID);
				return Zotero_Users::getName($userID);
			
			case 'publications':
				$userID = Zotero_Users::getUserIDFromLibraryID($libraryID);
				return Zotero_Users::getName($userID) . "’s Publications";
			
			case 'group':
				$groupID = Zotero_Groups::getGroupIDFromLibraryID($libraryID);
				$group = Zotero_Groups::get($groupID);
				return $group->name;
			
			default:
				throw new Exception("Invalid library type '$libraryType'");
		}
	}
	
	
	/**
	 * Get the type-specific id (userID or groupID) of the library
	 */
	public static function getLibraryTypeID($libraryID) {
		$type = self::getType($libraryID);
		switch ($type) {
			case 'user':
				return Zotero_Users::getUserIDFromLibraryID($libraryID);
			
			case 'publications':
				throw new Exception("Cannot get library type id of publications library");
			
			case 'group':
				return Zotero_Groups::getGroupIDFromLibraryID($libraryID);
			
			default:
				throw new Exception("Invalid library type '$libraryType'");
		}
	}
	
	
	public static function getType($libraryID) {
		if (!$libraryID) {
			throw new Exception("Library not provided");
		}
		
		if (isset(self::$libraryTypeCache[$libraryID])) {
			return self::$libraryTypeCache[$libraryID];
		}
		
		$cacheKey = 'libraryType_' . $libraryID;
		$libraryType = Z_Core::$MC->get($cacheKey);
		if ($libraryType) {
			self::$libraryTypeCache[$libraryID] = $libraryType;
			return $libraryType;
		}
		$sql = "SELECT libraryType FROM libraries WHERE libraryID=?";
		$libraryType = Zotero_DB::valueQuery($sql, $libraryID);
		if (!$libraryType) {
			throw new Exception("Library $libraryID does not exist");
		}
		
		self::$libraryTypeCache[$libraryID] = $libraryType;
		Z_Core::$MC->set($cacheKey, $libraryType);
		
		return $libraryType;
	}
	
	
	public static function getOwner($libraryID) {
		return Zotero_Users::getUserIDFromLibraryID($libraryID);
	}
	
	
	public static function getUserLibraries($userID) {
		return array_merge(
			array(Zotero_Users::getLibraryIDFromUserID($userID)),
			Zotero_Groups::getUserGroupLibraries($userID)
		);
	}
	
	
	public static function getTimestamp($libraryID) {
		$sql = "SELECT lastUpdated FROM shardLibraries WHERE libraryID=?";
		return Zotero_DB::valueQuery(
			$sql, $libraryID, Zotero_Shards::getByLibraryID($libraryID)
		);
	}
	
	
	public static function setTimestampLock($libraryIDs, $timestamp) {
		$fail = false;
		
		for ($i=0, $len=sizeOf($libraryIDs); $i<$len; $i++) {
			$libraryID = $libraryIDs[$i];
			if (!Z_Core::$MC->add("libraryTimestampLock_" . $libraryID . "_" . $timestamp, 1, 60)) {
				$fail = true;
				break;
			}
		}
		
		if ($fail) {
			if ($i > 0) {
				for ($j=$i-1; $j>=0; $j--) {
					$libraryID = $libraryIDs[$i];
					Z_Core::$MC->delete("libraryTimestampLock_" . $libraryID . "_" . $timestamp);
				}
			}
			return false;
		}
		
		return true;
	}
	
	
	/**
	 * Get library version from the database
	 */
	public static function getVersion($libraryID, $forUpdate = false) {
		// Default empty library
		if ($libraryID === 0) return 0;
		
		$sql = "SELECT version FROM shardLibraries WHERE libraryID=?";
		if ($forUpdate) {
			$sql .= " FOR UPDATE";
		}
		$version = Zotero_DB::valueQuery(
			$sql, $libraryID, Zotero_Shards::getByLibraryID($libraryID)
		);
		
		// Store original version for use by getOriginalVersion()
		if (!isset(self::$originalVersions[$libraryID])) {
			self::$originalVersions[$libraryID] = $version;
		}
		return $version;
	}
	
	
	/**
	 * Get the first library version retrieved during this request, or the
	 * database version if none
	 *
	 * Since the library version is updated at the start of a request,
	 * but write operations may cache data before making changes, the
	 * original, pre-update version has to be used in cache keys.
	 * Otherwise a subsequent request for the new library version might
	 * omit data that was written with that version. (The new data can't
	 * just be written with the same version because a cache write
	 * could fail.)
	 */
	public static function getOriginalVersion($libraryID) {
		if (isset(self::$originalVersions[$libraryID])) {
			return self::$originalVersions[$libraryID];
		}
		$version = self::getVersion($libraryID);
		self::$originalVersions[$libraryID] = $version;
		return $version;
	}
	
	
	/**
	 * Get the latest library version set during this request, or the original
	 * version if none
	 */
	public static function getUpdatedVersion($libraryID) {
		if (isset(self::$updatedVersions[$libraryID])) {
			return self::$updatedVersions[$libraryID];
		}
		return self::getOriginalVersion($libraryID);
	}


	/**
	 * Refresh the cached updated version for a library by re-reading from the DB.
	 * Call this after a transaction rollback to avoid stale cached versions.
	 */
	public static function refreshUpdatedVersion($libraryID) {
		$sql = "SELECT version FROM shardLibraries WHERE libraryID=?";
		self::$updatedVersions[$libraryID] = Zotero_DB::valueQuery(
			$sql, $libraryID, Zotero_Shards::getByLibraryID($libraryID)
		);
	}


	public static function updateVersionAndTimestamp($libraryID, $ifUnmodifiedSinceVersion = null) {
		if (!is_numeric($libraryID)) {
			throw new Exception("Invalid library ID");
		}

		$shardID = Zotero_Shards::getByLibraryID($libraryID);

		$originalVersion = self::getOriginalVersion($libraryID);

		if ($ifUnmodifiedSinceVersion !== null) {
			$sql = "UPDATE shardLibraries SET version=LAST_INSERT_ID(version+1), lastUpdated=NOW() "
				. "WHERE libraryID=? AND version <= ?";
			$affected = Zotero_DB::query(
				$sql, [$libraryID, (int) $ifUnmodifiedSinceVersion], $shardID
			);
			if ($affected === 0) {
				$currentVersion = Zotero_DB::valueQuery(
					"SELECT version FROM shardLibraries WHERE libraryID=?",
					$libraryID, $shardID
				);
				throw new HTTPException(
					"Library has been modified since specified version "
						. "(expected $ifUnmodifiedSinceVersion, found $currentVersion)",
					412
				);
			}
		}
		else {
			$sql = "UPDATE shardLibraries SET version=LAST_INSERT_ID(version+1), lastUpdated=NOW() "
				. "WHERE libraryID=?";
			Zotero_DB::query($sql, $libraryID, $shardID);
		}
		$version = Zotero_DB::valueQuery("SELECT LAST_INSERT_ID()", false, $shardID);
		// Store new version for use by getUpdatedVersion()
		self::$updatedVersions[$libraryID] = $version;
		
		$sql = "SELECT UNIX_TIMESTAMP(lastUpdated) FROM shardLibraries WHERE libraryID=?";
		$timestamp = Zotero_DB::valueQuery($sql, $libraryID, $shardID);
		
		// If library has never been written to before, mark it as having data
		if (!$originalVersion || $originalVersion == 1) {
			$sql = "UPDATE libraries SET hasData=1 WHERE libraryID=?";
			Zotero_DB::query($sql, $libraryID);
		}
		
		Zotero_DB::registerTransactionTimestamp($timestamp);
	}
	
	
	public static function isLocked($libraryID) {
		// TODO
		throw new Exception("Use last modified timestamp?");
	}
	
	
	public static function userCanEdit($libraryID, $userID, $obj=null) {
		$libraryType = Zotero_Libraries::getType($libraryID);
		switch ($libraryType) {
			case 'user':
			case 'publications':
				return $userID == Zotero_Users::getUserIDFromLibraryID($libraryID);
			
			case 'group':
				$groupID = Zotero_Groups::getGroupIDFromLibraryID($libraryID);
				$group = Zotero_Groups::get($groupID);
				if (!$group->hasUser($userID) || !$group->userCanEdit($userID)) {
					return false;
				}
				
				if ($obj && $obj instanceof Zotero_Item
						&& $obj->isStoredFileAttachment()
						&& !$group->userCanEditFiles($userID)) {
					return false;
				}
				return true;
			
			default:
				throw new Exception("Unsupported library type '$libraryType'");
		}
	}
	
	
	public static function toJSON($libraryID) {
		if (isset(self::$libraryJSONCache[$libraryID])) {
			return self::$libraryJSONCache[$libraryID];
		}
		
		$cacheVersion = 1;
		$cacheKey = "libraryJSON_" . md5($libraryID . '_' . $cacheVersion);
		$cached = Z_Core::$MC->get($cacheKey);
		if ($cached) {
			self::$libraryJSONCache[$libraryID] = $cached;
			return $cached;
		}
		
		$libraryType = Zotero_Libraries::getType($libraryID);
		if ($libraryType == 'user') {
			$objectUserID = Zotero_Users::getUserIDFromLibraryID($libraryID);
			$json = [
				'type' => $libraryType,
				'id' => $objectUserID,
				'name' => self::getName($libraryID),
				'links' => [
					'alternate' => [
						'href' => Zotero_URI::getUserURI($objectUserID, true),
						'type' => 'text/html'
					]
				]
			];
		}
		else if ($libraryType == 'publications') {
			$objectUserID = Zotero_Users::getUserIDFromLibraryID($libraryID);
			$json = [
				'type' => $libraryType,
				'id' => $objectUserID,
				'name' => self::getName($libraryID),
				'links' => [
					'alternate' => [
						'href' => Zotero_URI::getUserURI($objectUserID, true) . "/publications",
						'type' => 'text/html'
					]
				]
			];
		}
		else if ($libraryType == 'group') {
			$objectGroupID = Zotero_Groups::getGroupIDFromLibraryID($libraryID);
			$group = Zotero_Groups::get($objectGroupID);
			$json = [
				'type' => $libraryType,
				'id' => $objectGroupID,
				'name' => self::getName($libraryID),
				'links' => [
					'alternate' => [
						'href' => Zotero_URI::getGroupURI($group, true),
						'type' => 'text/html'
					]
				]
			];
		}
		else {
			throw new Exception("Invalid library type '$libraryType'");
		}
		
		self::$libraryJSONCache[$libraryID] = $json;
		Z_Core::$MC->set($cacheKey, $json, 60);
		
		return $json;
	}
	
	
	public static function clearAllData($libraryID) {
		if (empty($libraryID)) {
			throw new Exception("libraryID not provided");
		}
		
		Zotero_DB::beginTransaction();
		
		$tables = array(
			'collections', 'creators', 'items', 'relations', 'savedSearches', 'tags',
			'syncDeleteLogIDs', 'syncDeleteLogKeys', 'settings'
		);
		
		$shardID = Zotero_Shards::getByLibraryID($libraryID);
		
		// Match ordinary writes: lock the library before deleting its rows to avoid
		// deadlocks with writers that already hold the library lock.
		Zotero_DB::valueQuery(
			"SELECT libraryID FROM shardLibraries WHERE libraryID=? FOR UPDATE", $libraryID, $shardID
		);
		self::deleteCachedData($libraryID);
		
		// Because of the foreign key constraint on the itemID, delete MySQL full-text rows
		// first, and then clear from Elasticsearch below
		Zotero_FullText::deleteByLibraryMySQL($libraryID);
		
		foreach ($tables as $table) {
			// For items, delete annotations first, then notes and attachments, then items after
			if ($table == 'items') {
				$itemTypeIDs = Zotero_DB::columnQuery(
					"SELECT itemTypeID FROM itemTypes "
					. "WHERE itemTypeName IN ('note', 'attachment', 'annotation') "
					. "ORDER BY itemTypeName = 'annotation' DESC"
				);
				$sql = "DELETE FROM $table "
					. "WHERE libraryID=? AND itemTypeID IN (" . implode(",", $itemTypeIDs) . ") "
					. "ORDER BY itemTypeID = {$itemTypeIDs[0]} DESC";
				Zotero_DB::query($sql, $libraryID, $shardID);
			}
			
			try {
				$sql = "DELETE FROM $table WHERE libraryID=?";
				Zotero_DB::query($sql, $libraryID, $shardID);
			}
			catch (Exception $e) {
				// ON DELETE CASCADE will only go 15 levels deep, so if we get an FK error,
				// iteratively delete leaf collections (those with no children) until all are gone.
				if ($table == 'collections'
						// Newer MySQL
						&& (strpos($e->getMessage(), "Foreign key cascade delete/update exceeds max depth") !== false
						// Older MySQL
						|| strpos($e->getMessage(), "Cannot delete or update a parent row") !== false)) {
					do {
						$deleted = Zotero_DB::query(
							"DELETE c FROM collections c "
								. "LEFT JOIN collections c2 ON c.collectionID = c2.parentCollectionID "
								. "WHERE c.libraryID=? AND c2.collectionID IS NULL",
							$libraryID,
							$shardID
						);
					} while ($deleted);
				}
				else {
					throw $e;
				}
			}
		}
		
		Zotero_FullText::deleteByLibrary($libraryID);

		Zotero_DB::query("DELETE FROM storageFileLibraries WHERE libraryID=?", $libraryID);

		self::updateVersionAndTimestamp($libraryID);
		
		Zotero_Notifier::trigger("clear", "library", $libraryID);
		Zotero_SemanticSearch::queueRefresh($libraryID);
		
		Zotero_DB::commit();
	}
	
	
	
	/**
	 * Delete data from memcached
	 */
	public static function deleteCachedData($libraryID) {
		$shardID = Zotero_Shards::getByLibraryID($libraryID);
		
		// Clear itemID-specific memcache values
		$sql = "SELECT itemID FROM items WHERE libraryID=?";
		$itemIDs = Zotero_DB::columnQuery($sql, $libraryID, $shardID);
		if ($itemIDs) {
			$cacheKeys = array(
				"itemCreators",
				"itemIsDeleted",
				"itemRelated",
				"itemUsedFieldIDs",
				"itemUsedFieldNames"
			);
			foreach ($itemIDs as $itemID) {
				foreach ($cacheKeys as $key) {
					Z_Core::$MC->delete($key . '_' . $itemID);
				}
			}
		}
		
		/*foreach (Zotero_DataObjects::$objectTypes as $type=>$arr) {
			$className = "Zotero_" . $arr['plural'];
			call_user_func(array($className, "clearPrimaryDataCache"), $libraryID);
		}*/
	}
}
?>
