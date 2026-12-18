<?
/*
    ***** BEGIN LICENSE BLOCK *****

    This file is part of the Zotero Data Server.

    Copyright © 2026 Corporation for Digital Scholarship
                     Vienna, Virginia, USA
                     https://digitalscholar.org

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

/**
 * One-time tokens that let a client open a web page on behalf of the user its API key
 * belongs to
 *
 * A client exchanges its API key for a token for a given scope and passes the token to the
 * browser in a link. www redeems the token for the same scope to learn which user it was
 * created for. Tokens are stored in Redis under a hash of the token, expire automatically,
 * and are deleted when redeemed.
 */
class Zotero_WebSessions {
	/**
	 * Allowed scopes
	 *
	 * 'ttl' -- seconds until an unredeemed token expires
	 */
	private static $scopes = [
		'storage' => [
			'ttl' => 60
		]
	];
	
	private static $redisName = 'web-sessions';
	private static $keyPrefix = 'webSession:';
	
	
	public static function isValidScope($scope) {
		return is_string($scope) && isset(self::$scopes[$scope]);
	}
	
	
	/**
	 * Check whether a key can create tokens in its own user's name
	 *
	 * Only automatic client keys that can write to the user library qualify.
	 *
	 * @param Zotero_Key $keyObj
	 * @param Zotero_Permissions $permissions Permissions of the key
	 * @return bool
	 */
	public static function canCreate(Zotero_Key $keyObj, Zotero_Permissions $permissions) {
		if (!Zotero_Keys::isAutomaticClientKeyName($keyObj->name)) {
			return false;
		}
		$libraryID = Zotero_Users::getLibraryIDFromUserID($keyObj->userID);
		return $permissions->canAccess($libraryID) && $permissions->canWrite($libraryID);
	}
	
	
	/**
	 * Create a token for a scope, the key's user, and the key
	 *
	 * @param string $scope
	 * @param Zotero_Key $keyObj
	 * @param int|null $ttl Seconds until the token expires, instead of the scope's default
	 * @return string|false Token, or false if the token store is unavailable
	 */
	public static function create($scope, Zotero_Key $keyObj, $ttl = null) {
		$redis = Z_Redis::get(self::$redisName);
		if (!$redis) {
			Z_Core::logError("Web session store unavailable");
			return false;
		}
		$token = bin2hex(random_bytes(24));
		$value = json_encode([
			'scope' => $scope,
			'userID' => (int) $keyObj->userID,
			'keyID' => (int) $keyObj->id
		]);
		$saved = $redis->set(
			self::getRedisKey($token),
			$value,
			['nx', 'ex' => $ttl ?: self::$scopes[$scope]['ttl']]
		);
		if (!$saved) {
			Z_Core::logError("Web session token could not be stored: " . $redis->getLastError());
			$redis->clearLastError();
			return false;
		}
		return $token;
	}
	
	
	/**
	 * Consume a token
	 *
	 * The token is deleted atomically, so it can be redeemed only once, and it's consumed
	 * even if it was created for a different scope. Tokens whose key has since been deleted
	 * or whose user is no longer valid don't redeem.
	 *
	 * @param string $token
	 * @param string $scope Scope the token must have been created for
	 * @return array|false ['userID' => int, 'keyID' => int], or false if the token is
	 *     unknown, expired, already used, or for a different scope
	 */
	public static function redeem($token, $scope) {
		if (!is_string($token) || !preg_match('/^[0-9a-f]{48}$/', $token)) {
			return false;
		}
		$redis = Z_Redis::get(self::$redisName);
		if (!$redis) {
			throw new Exception("Web session store unavailable");
		}
		$value = $redis->getDel(self::getRedisKey($token));
		if (!$value) {
			if ($error = $redis->getLastError()) {
				$redis->clearLastError();
				throw new Exception("Error redeeming web session token: $error");
			}
			return false;
		}
		$data = json_decode($value, true);
		if (!isset($data['scope']) || $data['scope'] !== $scope
				|| empty($data['userID']) || empty($data['keyID'])) {
			return false;
		}
		
		$sql = "SELECT userID FROM `keys` WHERE keyID=?";
		$keyUserID = Zotero_DB::valueQuery($sql, $data['keyID']);
		if ($keyUserID != $data['userID'] || !Zotero_Users::isValidUser($data['userID'])) {
			return false;
		}
		
		return [
			'userID' => $data['userID'],
			'keyID' => $data['keyID']
		];
	}
	
	
	private static function getRedisKey($token) {
		return self::$keyPrefix . hash('sha256', $token);
	}
}
