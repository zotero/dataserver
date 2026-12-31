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

class Zotero_Users {
	public static $userXMLHash = array();
	
	private static $usernamesByID = [];
	private static $realNamesByID = [];
	private static $userLibraryIDs = [];
	private static $libraryUserIDs = [];
	private static $deletedUsers = [];
	private static $validUsers = [];
	
	
	/**
	 * Get the id of the library of the given type associated with the given user
	 *
	 * @param int $userID
	 * @param string [$libraryType='user']
	 * @throws Exception with code Z_ERROR_USER_NOT_FOUND if user library missing
	 * @return int|false Library ID, or false if library not found (except user library,
	 *     which throws)
	 */
	public static function getLibraryIDFromUserID($userID, $libraryType='user') {
		if (isset(self::$userLibraryIDs[$libraryType][$userID])) {
			return self::$userLibraryIDs[$libraryType][$userID];
		}
		// TEMP: Cache version to invalidate stale entries from rolled-back transactions
		$cacheKey = 'user' . ucwords($libraryType) . 'LibraryID_' . $userID . '_1';
		$libraryID = Z_Core::$MC->get($cacheKey);
		if ($libraryID) {
			self::$userLibraryIDs[$libraryType][$userID] = $libraryID;
			return $libraryID;
		}
		switch ($libraryType) {
		case 'user':
			$sql = "SELECT libraryID FROM users WHERE userID=?";
			break;
		
		case 'publications':
			$sql = "SELECT libraryID FROM userPublications WHERE userID=?";
			break;
		
		case 'group':
			throw new Exception("Can't get single group libraryID from userID");
		}
			
		$libraryID = Zotero_DB::valueQuery($sql, $userID);
		if (!$libraryID) {
			if ($libraryType == 'publications') {
				return false;
			}
			throw new Exception(ucwords($libraryType) . " library not found for user $userID",
				Z_ERROR_USER_NOT_FOUND);
		}
		self::$userLibraryIDs[$libraryType][$userID] = $libraryID;
		Z_Core::$MC->set($cacheKey, $libraryID);
		return $libraryID;
	}
	
	
	public static function getUserIDFromLibraryID($libraryID, $libraryType=null) {
		if (isset(self::$libraryUserIDs[$libraryID])) {
			return self::$libraryUserIDs[$libraryID];
		}
		$cacheKey = 'libraryUserID_' . $libraryID;
		$userID = Z_Core::$MC->get($cacheKey);
		if ($userID) {
			self::$libraryUserIDs[$libraryID] = $userID;
			return $userID;
		}
		
		if ($libraryType == null) {
			$libraryType = Zotero_Libraries::getType($libraryID);
		}
		
		switch ($libraryType) {
		case 'user':
			$sql = "SELECT userID FROM users WHERE libraryID=?";
			break;
		
		case 'publications':
			$sql = "SELECT userID FROM userPublications WHERE libraryID=?";
			break;
		
		case 'group':
			$sql = "SELECT userID FROM groupUsers JOIN `groups` USING (groupID) "
				. "WHERE libraryID=? AND role='owner'";
			break;
		}
		
		$userID = Zotero_DB::valueQuery($sql, $libraryID);
		if (!$userID) {
			if (!Zotero_Libraries::exists($libraryID)) {
				throw new Exception("Library $libraryID does not exist");
			}
			// Wrong library type passed
			error_log("Wrong library type passed for library $libraryID "
				. "in Zotero_Users::getUserIDFromLibraryID()");
			return self::getUserIDFromLibraryID($libraryID);
		}
		self::$libraryUserIDs[$libraryID] = $userID;
		Z_Core::$MC->set($cacheKey, $userID);
		return $userID;
	}
	
	
	public static function getUserIDFromSessionID($sessionID) {
		$cacheKey = "userIDBySessionID_" . $sessionID;
		$userID = Z_Core::$MC->get($cacheKey);
		if ($userID) {
			return $userID;
		}
		
		$sql = "SELECT userID FROM sessions WHERE id=?
				AND UNIX_TIMESTAMP() < modified + lifetime";
		try {
			$userID = Zotero_WWW_DB_2::valueQuery($sql, $sessionID);
			Zotero_WWW_DB_2::close();
		}
		catch (Exception $e) {
			Z_Core::logError("WARNING: $e -- retrying on primary");
			$userID = Zotero_WWW_DB_1::valueQuery($sql, $sessionID);
			Zotero_WWW_DB_1::close();
		}
		
		if ($userID) {
			Z_Core::$MC->set($cacheKey, $userID, 60);
		}
		
		return $userID;
	}
	
	
	public static function getUsername($userID, $skipAutoAdd=false) {
		if (!empty(self::$usernamesByID[$userID])) {
			return self::$usernamesByID[$userID];
		}
		
		$cacheKey = "usernameByID_" . $userID;
		$username = Z_Core::$MC->get($cacheKey);
		if ($username) {
			self::$usernamesByID[$userID] = $username;
			return $username;
		}
		
		$sql = "SELECT username FROM users WHERE userID=?";
		$username = Zotero_DB::valueQuery($sql, $userID);
		try {
			$wwwUsername = self::getUsernameFromWWW($userID);
		}
		catch (Exception $e) {
			Z_Core::logError("WARNING: $e -- can't get username from www");
		}
		
		if (!empty($wwwUsername) && $username != $wwwUsername) {
			if (!$skipAutoAdd && !self::isDeletedUser($userID)) {
				if (!self::exists($userID)) {
					self::add($userID, $wwwUsername);
				}
				else {
					self::updateUsername($userID, $wwwUsername);
				}
			}
			$username = $wwwUsername;
		}
		
		// Empty usernames aren't used from the cache
		if ($username) {
			self::setUsernameCached($userID, $username, false);
		}
		
		return $username;
	}
	
	
	public static function getRealName($userID) {
		if (isset(self::$realNamesByID[$userID])) {
			return self::$realNamesByID[$userID];
		}
		
		$cacheKey = "userRealNameByID2_" . $userID;
		$name = Z_Core::$MC->get($cacheKey);
		if ($name !== false) {
			self::$realNamesByID[$userID] = $name;
			return $name;
		}
		
		$sql = "SELECT metaValue FROM users_meta WHERE userID=? AND metaKey='profile_realname'";
		$params = [$userID];
		try {
			$name = Zotero_WWW_DB_2::valueQuery($sql, $params);
			Zotero_WWW_DB_2::close();
		}
		catch (Exception $e) {
			try {
				Z_Core::logError("WARNING: $e -- retrying on primary");
				$name = Zotero_WWW_DB_1::valueQuery($sql, $params);
				Zotero_WWW_DB_1::close();
			}
			catch (Exception $e2) {
				Z_Core::logError("WARNING: " . $e2);
			}
		}
		
		if (!$name) {
			$name = '';
		}
		self::setRealNameCached($userID, $name, false);
		
		return $name;
	}
	
	
	private static function setRealNameCached($userID, $name, $overwrite) {
		self::$realNamesByID[$userID] = $name;
		self::setCached("userRealNameByID2_" . $userID, $name, 43200, $overwrite);
	}
	
	
	/**
	 * Get real name, falling back to username if unavailable
	 */
	public static function getName($userID) {
		$name = self::getRealName($userID);
		if (!$name) {
			$name = self::getUsername($userID);
		}
		return $name;
	}
	
	
	/**
	 * Get validated email addresses for a user, with primary email first
	 *
	 * @param int $userID
	 * @return array|false - Array of email strings, or false on failure
	 */
	public static function getEmails($userID) {
		$cacheKey = "userEmailsByID_" . $userID;
		$emails = Z_Core::$MC->get($cacheKey);
		if ($emails !== false) {
			return $emails;
		}

		// Primary email first (sortOrder 0), then additional validated
		// emails sorted by date added
		$sql = "SELECT email, 0 AS sortOrder, NULL AS dateAdded FROM users WHERE userID=? "
			. "UNION ALL "
			. "SELECT email, 1 AS sortOrder, dateAdded FROM users_email "
			. "WHERE userID=? AND validated=1 "
			. "ORDER BY sortOrder, dateAdded";
		$params = [$userID, $userID];
		try {
			$rows = Zotero_WWW_DB_2::query($sql, $params);
			Zotero_WWW_DB_2::close();
		}
		catch (Exception $e) {
			try {
				Z_Core::logError("WARNING: $e -- retrying on primary");
				$rows = Zotero_WWW_DB_1::query($sql, $params);
				Zotero_WWW_DB_1::close();
			}
			catch (Exception $e2) {
				Z_Core::logError("WARNING: " . $e2);
				return false;
			}
		}

		$emails = [];
		$seen = [];
		if ($rows) {
			foreach ($rows as $row) {
				if (!isset($seen[$row['email']])) {
					$emails[] = $row['email'];
					$seen[$row['email']] = true;
				}
			}
		}
		Z_Core::$MC->set($cacheKey, $emails, 300);

		return $emails;
	}


	public static function toJSON($userID) {
		$realName = Zotero_Users::getRealName($userID);
		$json = [
			'id' => $userID,
			'username' => Zotero_Users::getUsername($userID),
			'name' => $realName
		];
		$json['links'] = [
			'alternate' => [
				'href' => Zotero_URI::getUserURI($userID, true),
				'type' => 'text/html'
			]
		];
		
		return $json;
	}
	
	
	public static function exists($userID) {
		if (Z_Core::$MC->get('userExists_' . $userID)) {
			return true;
		}
		$sql = "SELECT COUNT(*) FROM users WHERE userID=?";
		$exists = Zotero_DB::valueQuery($sql, $userID);
		if ($exists) {
			Z_Core::$MC->set('userExists_' . $userID, 1, 86400);
			return true;
		}
		return false;
	}
	
	
	public static function authenticate($method, $authData) {
		return call_user_func(array('Zotero_AuthenticationPlugin_' . ucwords($method), 'authenticate'), $authData);
	}
	
	
	public static function add($userID, $username='') {
		Zotero_DB::beginTransaction();
		
		$shardID = Zotero_Shards::getNextShard();
		$libraryID = Zotero_Libraries::add('user', $shardID);
		
		$sql = "INSERT INTO users (userID, libraryID, username) VALUES (?, ?, ?)";
		try {
			Zotero_DB::query($sql, array($userID, $libraryID, $username));
		}
		catch (Exception $e) {
			Zotero_DB::rollback();
			// Handle race condition where concurrent request already added the user
			if (preg_match("/Duplicate entry .+ for key 'users.PRIMARY'/", $e->getMessage())) {
				return;
			}
			throw $e;
		}

		Zotero_DB::commit();
		
		return $libraryID;
	}
	
	
	public static function addFromWWW($userID) {
		if (self::exists($userID)) {
			throw new Exception("User $userID already exists");
		}
		if (self::isDeletedUser($userID)) {
			throw new Exception("User $userID was deleted", Z_ERROR_USER_NOT_FOUND);
		}
		$username = self::getUsernameFromWWW($userID);
		self::add($userID, $username);
	}
	
	
	public static function updateUsername($userID, $username) {
		$sql = "UPDATE users SET username=? WHERE userID=?";
		Zotero_DB::query(
			$sql,
			[
				$username,
				$userID
			],
			0,
			[
				'writeInReadMode' => true
			]
		);
		
		self::setUsernameCached($userID, $username, true);
	}
	
	
	private static function setUsernameCached($userID, $username, $overwrite) {
		self::$usernamesByID[$userID] = $username;
		self::setCached("usernameByID_" . $userID, $username, 43200, $overwrite);
	}
	
	
	/**
	 * Cache a value from the website
	 *
	 * Values from the website's replica might be out of date, so they shouldn't overwrite a value
	 * that refreshFromWWW() cached in the meantime.
	 */
	private static function setCached($cacheKey, $value, $expiration, $overwrite) {
		if ($overwrite) {
			Z_Core::$MC->set($cacheKey, $value, $expiration);
		}
		else {
			Z_Core::$MC->add($cacheKey, $value, $expiration);
		}
	}
	
	
	/**
	 * Update stored and cached data for a user -- username, real name, and whether the user is
	 * banned -- from the website
	 *
	 * This reads from the website's primary database, since a change that was just made might not
	 * be on the replica yet.
	 *
	 * @param int $userID
	 * @throws Exception with code Z_ERROR_USER_NOT_FOUND if the user doesn't exist on the website
	 */
	public static function refreshFromWWW($userID) {
		$sql = "SELECT username, role FROM users WHERE userID=?";
		$row = Zotero_WWW_DB_1::rowQuery($sql, $userID);
		$sql = "SELECT metaValue FROM users_meta WHERE userID=? AND metaKey='profile_realname'";
		$realName = Zotero_WWW_DB_1::valueQuery($sql, $userID) ?: '';
		$sql = "SELECT COUNT(*) FROM GDN_User WHERE UserID=? AND Banned=1";
		$banned = !!Zotero_WWW_DB_1::valueQuery($sql, $userID);
		Zotero_WWW_DB_1::close();
		
		if (!$row) {
			throw new Exception("User $userID not found", Z_ERROR_USER_NOT_FOUND);
		}
		$username = $row['username'];
		
		// Users who haven't synced may not exist in our DB
		if ($row['role'] != 'deleted' && self::exists($userID)) {
			self::updateUsername($userID, $username);
		}
		else {
			self::setUsernameCached($userID, $username, true);
		}
		self::setRealNameCached($userID, $realName, true);
		self::setValidUserCached($userID, !$banned, true);
	}
	
	
	/**
	 * Get a key to represent the current state of all of a user's libraries
	 */
	public static function getUpdateKey($userID, $oldStyle=false) {
		$libraryIDs = Zotero_Libraries::getUserLibraries($userID);
		$parts = array();
		foreach ($libraryIDs as $libraryID) {
			if ($oldStyle) {
				$sql = "SELECT UNIX_TIMESTAMP(lastUpdated) FROM shardLibraries WHERE libraryID=?";
			}
			else {
				$sql = "SELECT version FROM shardLibraries WHERE libraryID=?";
			}
			$timestamp = Zotero_DB::valueQuery(
				$sql, $libraryID, Zotero_Shards::getByLibraryID($libraryID)
			);
			$parts[] = $libraryID . ':' . $timestamp;
		}
		return md5(implode(',', $parts));
	}
	
	
	public static function getEarliestDataTimestamp($userID) {
		$earliest = false;
		
		$libraryIDs = Zotero_Libraries::getUserLibraries($userID);
		$shardIDs = Zotero_Shards::getUserShards($userID);
		
		foreach ($shardIDs as $shardID) {
			$sql = '';
			$params = array();
			
			foreach (Zotero_DataObjects::$classicObjectTypes as $type) {
				$className = 'Zotero_' . $type['plural'];
				// ClassicDataObjects
				if (method_exists($className, "field")) {
					$table = call_user_func([$className, 'field'], 'table');
				}
				else {
					$table = $className::$table;
				}
				if ($table == 'relations') {
					$field = 'serverDateModified';
				}
				else if ($table == 'settings') {
					$field = 'lastUpdated';
				}
				else {
					$field = 'dateModified';
				}
				
				$sql .= "SELECT UNIX_TIMESTAMP($table.$field) AS time FROM $table
						WHERE libraryID IN ("
						. implode(', ', array_fill(0, sizeOf($libraryIDs), '?'))
						. ") UNION ";
				$params = array_merge($params, $libraryIDs);
			}
			
			$sql = substr($sql, 0, -6) . " ORDER BY time ASC LIMIT 1";
			$time = Zotero_DB::valueQuery($sql, $params, $shardID);
			if ($time && (!$earliest || $time < $earliest)) {
				$earliest = $time;
			}
		}
		
		return $earliest;
	}
	
	
	public static function getLastStorageSync($userID) {
		$lastModified = false;
		
		$libraryIDs = Zotero_Libraries::getUserLibraries($userID);
		$shardIDs = Zotero_Shards::getUserShards($userID);
		
		foreach ($shardIDs as $shardID) {
			$sql = "SELECT UNIX_TIMESTAMP(serverDateModified) AS time FROM items
					JOIN storageFileItems USING (itemID)
					WHERE libraryID IN ("
					. implode(', ', array_fill(0, sizeOf($libraryIDs), '?'))
					. ")
					ORDER BY time DESC LIMIT 1";
			$time = Zotero_DB::valueQuery($sql, $libraryIDs, $shardID);
			if ($time > $lastModified) {
				$lastModified = $time;
			}
		}
		
		return $lastModified;
	}
	
	
	/**
	 * Find user by userID, username, or email address
	 *
	 * Used for admin scripts
	 *
	 * @return {Integer} - userID
	 */
	public static function find($q) {
		if (is_numeric($q)) {
			return $q;
		}
		// Email
		if (strpos($q, '@') !== false) {
			$sql = "SELECT userID FROM users_email WHERE email=?";
		}
		// Username
		else {
			$sql = "SELECT userID FROM users WHERE username=?";
		}
		$userID = Zotero_WWW_DB_2::valueQuery($sql, $q);
		Zotero_WWW_DB_2::close();
		return $userID;
	}
	
	
	public static function isDeletedUser($userID) {
		if (!$userID) {
			throw new Exception("Invalid user");
		}
		
		if (isset(self::$deletedUsers[$userID])) {
			return self::$deletedUsers[$userID];
		}
		
		$cacheKey = "deletedUser_" . $userID;
		$valid = Z_Core::$MC->get($cacheKey);
		if ($valid === 1) {
			return true;
		}
		else if ($valid === 0) {
			return false;
		}
		
		$sql = "SELECT COUNT(*) FROM users WHERE userID=? AND role = 'deleted'";
		try {
			$deleted = Zotero_WWW_DB_2::valueQuery($sql, $userID);
			Zotero_WWW_DB_2::close();
		}
		catch (Exception $e) {
			Z_Core::logError("WARNING: $e -- retrying on primary");
			$deleted = Zotero_WWW_DB_1::valueQuery($sql, $userID);
			Zotero_WWW_DB_1::close();
		}
		
		Z_Core::$MC->set($cacheKey, $deleted ? 1 : 0, 60);
		self::$deletedUsers[$userID] = !!$deleted;
		
		return $deleted;
	}
	
	
	public static function isValidUser($userID) {
		if (!$userID) {
			throw new Exception("Invalid user");
		}
		$valid = self::getValidUserCached($userID);
		if ($valid === 1) {
			return true;
		}
		if ($valid === 0) {
			return false;
		}
		$valid = !!self::getValidUsersDB([$userID]);
		return $valid;
	}
	
	
	public static function getValidUsers($userIDs) {
		$validUserIDs = [];
		$toCheck = [];
		// First check memcached
		foreach ($userIDs as $userID) {
			$valid = self::getValidUserCached($userID);
			if ($valid === 1) {
				$validUserIDs[] = $userID;
				continue;
			}
			else if ($valid === 0) {
				continue;
			}
			$toCheck[] = $userID;
		}
		// And check DB for any that aren't cached
		if ($toCheck) {
			$validUserIDs = array_merge($validUserIDs, self::getValidUsersDB($toCheck));
		}
		return $validUserIDs;
	}
	
	
	private static function getValidUserCached($userID) {
		if (isset(self::$validUsers[$userID])) {
			return self::$validUsers[$userID];
		}
		$cacheKey = "validUser_" . $userID;
		$valid = Z_Core::$MC->get($cacheKey);
		if ($valid === 1 || $valid === 0) {
			self::$validUsers[$userID] = $valid;
		}
		return $valid;
	}
	
	private static function setValidUserCached($userID, $valid, $overwrite) {
		self::$validUsers[$userID] = $valid ? 1 : 0;
		self::setCached("validUser_" . $userID, $valid ? 1 : 0, 300, $overwrite);
	}
	
	
	private static function getValidUsersDB($userIDs) {
		if (!$userIDs) {
			return [];
		}
		
		$invalidUserIDs = [];
		
		// Get any of these users that are known to be invalid
		$sql = "SELECT UserID FROM GDN_User WHERE Banned=1 AND UserID IN ("
			. implode(', ', array_fill(0, sizeOf($userIDs), '?'))
			. ")";
		
		try {
			$started = microtime(true);
			$invalidUserIDs = Zotero_WWW_DB_2::columnQuery($sql, $userIDs);
			$timing = microtime(true) - $started;
			if ($timing > 1) {
				error_log("Banned-user check took " . round($timing, 2) . " seconds");
			}
			StatsD::timing("api.db.invalidUsers", $timing * 1000);
			Zotero_WWW_DB_2::close();
		}
		catch (Exception $e) {
			try {
				Z_Core::logError("WARNING: $e -- retrying on primary");
				$invalidUserIDs = Zotero_WWW_DB_1::columnQuery($sql, $userIDs);
				Zotero_WWW_DB_1::close();
			}
			catch (Exception $e2) {
				Z_Core::logError("WARNING: " . $e2);
				
				// If not available, assume valid
			}
		}
		
		if ($invalidUserIDs) {
			$userIDs = array_diff($userIDs, $invalidUserIDs);
			
			// Cache invalid users
			foreach ($invalidUserIDs as $userID) {
				self::setValidUserCached($userID, false, false);
			}
		}
		
		// Cache valid users
		foreach ($userIDs as $userID) {
			self::setValidUserCached($userID, true, false);
		}
		
		return $userIDs;
	}
	
	
	public static function clearAllData($userID) {
		if (empty($userID)) {
			throw new Exception("userID not provided");
		}
		
		Zotero_DB::beginTransaction();
		
		// No FK constraint on keyAccessLog
		$keyIDs = Zotero_DB::columnQuery("SELECT keyID FROM `keys` WHERE userID=?", $userID);
		if ($keyIDs) {
			Zotero_DB::query("DELETE FROM keyAccessLog WHERE keyID IN (" . implode(",", $keyIDs) . ")");
		}
		
		Zotero_DB::query("DELETE FROM storageUploadQueue WHERE userID=?", $userID);
		
		$libraryID = self::getLibraryIDFromUserID($userID, 'publications');
		if ($libraryID) {
			Zotero_Libraries::clearAllData($libraryID);
		}
		
		$libraryID = self::getLibraryIDFromUserID($userID);
		Zotero_Libraries::clearAllData($libraryID);
		
		Zotero_DB::commit();
	}
	
	
	public static function deleteUser($userID) {
		if (empty($userID)) {
			throw new Exception("userID not provided");
		}
		
		// Don't read values from memcached, just to be extra safe
		Z_Core::$MC->writeOnly = true;
		
		$username = Zotero_Users::getUsername($userID, true);
		
		$sql = "SELECT role='deleted' FROM users WHERE userID=?";
		try {
			$deleted = Zotero_WWW_DB_2::valueQuery($sql, $userID);
			Zotero_WWW_DB_2::close();
		}
		catch (Exception $e) {
			Z_Core::logError("WARNING: $e -- retrying on primary");
			$deleted = Zotero_WWW_DB_1::valueQuery($sql, $userID);
			Zotero_WWW_DB_1::close();
		}
		if (!$deleted) {
			throw new Exception("User '$username' has not been deleted in user table");
		}
		
		// Check that user still exists
		if (!Zotero_DB::valueQuery("SELECT COUNT(*) FROM users WHERE userID=?", $userID)) {
			return false;
		}
		
		Zotero_DB::beginTransaction();
		
		// Delete owned groups without members. Owned groups with members shouldn't exist for
		// deleted users.
		$ownedGroups = Zotero_Groups::getUserOwnedGroups($userID);
		foreach ($ownedGroups as $groupID) {
			$group = Zotero_Groups::get($groupID);
			if (sizeOf($group->getUsers()) > 1) {
				throw new Exception("Cannot delete user '$username' with owned group $groupID with other members");
			}
			$group->erase();
		}
		
		// Remove user from any groups they're a member of
		//
		// This isn't strictly necessary thanks to foreign key cascades,
		// but it removes some extra keyPermissions rows
		$groupIDs = Zotero_Groups::getUserGroups($userID);
		foreach ($groupIDs as $groupID) {
			$group = Zotero_Groups::get($groupID, true);
			$group->removeUser($userID);
		}
		
		// Remove all data
		self::clearAllData($userID);
		
		// Remove old user publications library
		$libraryID = self::getLibraryIDFromUserID($userID, 'publications');
		if ($libraryID) {
			$shardID = Zotero_Shards::getByLibraryID($libraryID);
			Zotero_DB::query("DELETE FROM shardLibraries WHERE libraryID=?", $libraryID, $shardID);
			Zotero_DB::query("DELETE FROM libraries WHERE libraryID=?", $libraryID);
		}
		
		// Remove user/library rows
		$libraryID = self::getLibraryIDFromUserID($userID);
		$shardID = Zotero_Shards::getByLibraryID($libraryID);
		Zotero_DB::query("DELETE FROM shardLibraries WHERE libraryID=?", $libraryID, $shardID);
		Zotero_DB::query("DELETE FROM libraries WHERE libraryID=?", $libraryID);
		
		Zotero_DB::commit();
		
		Z_Core::$MC->delete('userExists_' . $userID);
		
		return true;
	}
	
	
	public static function hasPublicationsInUserLibrary($userID) {
		$sql = "SELECT COUNT(*) > 0 FROM publicationsItems JOIN items USING (itemID) WHERE libraryID=?";
		$libraryID = self::getLibraryIDFromUserID($userID);
		$shardID = Zotero_Shards::getByLibraryID($libraryID);
		return !!Zotero_DB::valueQuery($sql, $libraryID, $shardID);
	}
	
	
	public static function hasPublicationsInLegacyLibrary($userID) {
		$libraryID = Zotero_Users::getLibraryIDFromUserID($userID, 'publications');
		if (!$libraryID) {
			return false;
		}
		$sql = "SELECT COUNT(*) > 0 FROM items WHERE libraryID=?";
		$shardID = Zotero_Shards::getByLibraryID($libraryID);
		return !!Zotero_DB::valueQuery($sql, $libraryID, $shardID);
	}
	
	
	private static function getUsernameFromWWW($userID) {
		$sql = "SELECT username FROM users WHERE userID=?";
		try {
			$username = Zotero_WWW_DB_2::valueQuery($sql, $userID);
			Zotero_WWW_DB_2::close();
		}
		catch (Exception $e) {
			Z_Core::logError("WARNING: $e -- retrying on primary");
			$username = Zotero_WWW_DB_1::valueQuery($sql, $userID);
			Zotero_WWW_DB_1::close();
		}
		if (!$username) {
			throw new Exception("User $userID not found", Z_ERROR_USER_NOT_FOUND);
		}
		return $username;
	}
}
?>
