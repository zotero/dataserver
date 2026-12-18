<?php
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

namespace APIv3;
use API3 as API, HTTP;
require_once 'APITests.inc.php';
require_once 'include/bootstrap.inc.php';

class WebSessionTests extends APITests {
	const STORAGE_BODY = '{"scope":"storage"}';
	
	private static $keysToDelete = [];
	private static $clientKey;
	
	public function setUp(): void {
		parent::setUp();
		if (!self::$clientKey) {
			self::$clientKey = $this->createKey(
				self::$config['userID'],
				['library' => true, 'notes' => true, 'write' => true]
			);
		}
	}
	
	public static function tearDownAfterClass(): void {
		parent::tearDownAfterClass();
		foreach (self::$keysToDelete as $key) {
			API::superDelete("keys/$key");
		}
	}
	
	
	public function test_should_create_and_redeem_token_once() {
		$response = $this->createSession(self::$config['userID'], self::$clientKey);
		$this->assert201($response);
		$this->assertEquals('no-store', $response->getHeader('Cache-Control'));
		$json = API::getJSONFromResponse($response);
		$this->assertEquals(['token'], array_keys($json));
		$token = $json['token'];
		$this->assertRegExp('/^[0-9a-f]{48}$/', $token);
		
		$response = $this->redeem($token);
		$this->assert200($response);
		$json = API::getJSONFromResponse($response);
		$this->assertSame(
			[
				'userID' => (int) self::$config['userID'],
				'username' => self::$config['username'],
				'scope' => 'storage'
			],
			$json
		);
		
		// Second redemption fails
		$response = $this->redeem($token);
		$this->assert404($response);
	}
	
	
	public function test_should_create_different_tokens() {
		$token1 = $this->createToken(self::$config['userID'], self::$clientKey);
		$token2 = $this->createToken(self::$config['userID'], self::$clientKey);
		$this->assertNotEquals($token1, $token2);
		$this->assert200($this->redeem($token2));
		$this->assert200($this->redeem($token1));
	}
	
	
	public function test_should_not_redeem_expired_token() {
		$token = $this->createToken(
			self::$config['userID'],
			self::$clientKey,
			["Zotero-Test-Web-Session-TTL: 1"]
		);
		sleep(2);
		$this->assert404($this->redeem($token));
	}
	
	
	public function test_should_not_redeem_unknown_or_invalid_token() {
		$this->assert404($this->redeem(bin2hex(random_bytes(24))));
		$this->assert404($this->redeem('invalid'));
		
		$response = API::superPost(
			"websession/redeem",
			json_encode(['userID' => self::$config['userID'], 'scope' => 'storage'])
		);
		$this->assert400($response);
		$response = API::superPost("websession/redeem", json_encode(['token' => 123, 'scope' => 'storage']));
		$this->assert400($response);
	}
	
	
	public function test_should_require_valid_scope_to_create_token() {
		foreach (['', '{}', '{"scope":"invalid"}', '{"scope":["storage"]}'] as $body) {
			$response = HTTP::post(
				self::$config['apiURLPrefix'] . "users/" . self::$config['userID'] . "/websession",
				$body,
				["Zotero-API-Key: " . self::$clientKey]
			);
			$this->assert400($response);
		}
	}
	
	
	public function test_should_require_valid_scope_to_redeem_token() {
		$token = $this->createToken(self::$config['userID'], self::$clientKey);
		
		$response = API::superPost("websession/redeem", json_encode(['token' => $token]));
		$this->assert400($response, "Invalid scope");
		$this->assert400($this->redeem($token, 'invalid'), "Invalid scope");
		
		// The failed attempts didn't consume the token
		$this->assert200($this->redeem($token));
	}
	
	
	public function test_should_not_redeem_token_after_key_is_deleted() {
		$key = $this->createKey(self::$config['userID'], ['library' => true, 'write' => true]);
		$token = $this->createToken(self::$config['userID'], $key);
		$this->assert204(API::superDelete("keys/$key"));
		$this->assert404($this->redeem($token));
	}
	
	
	public function test_redeem_should_require_super_user() {
		$token = $this->createToken(self::$config['userID'], self::$clientKey);
		
		// User key
		$response = HTTP::post(
			self::$config['apiURLPrefix'] . "websession/redeem",
			json_encode(['token' => $token, 'scope' => 'storage']),
			["Zotero-API-Key: " . self::$clientKey]
		);
		$this->assert404($response);
		
		// The failed attempt didn't consume the token
		$this->assert200($this->redeem($token));
	}
	
	
	public function test_should_not_create_token_for_another_user() {
		$response = $this->createSession(self::$config['userID2'], self::$clientKey);
		$this->assert403($response);
		$user2Key = $this->createKey(self::$config['userID2'], ['library' => true, 'write' => true]);
		$response = $this->createSession(self::$config['userID'], $user2Key);
		$this->assert403($response);
	}
	
	
	public function test_should_not_create_token_without_user_library_write_access() {
		// Read-only key
		$key = $this->createKey(self::$config['userID'], ['library' => true]);
		$this->assert403($this->createSession(self::$config['userID'], $key));
		
		// Key with only group access
		$key = $this->createKey(self::$config['userID'], null, ['all' => ['library' => true, 'write' => true]]);
		$this->assert403($this->createSession(self::$config['userID'], $key));
	}
	
	
	public function test_should_only_create_token_for_automatic_client_key() {
		foreach ([
			'Automatic Zotero Client Key',
			'Automatic Zotero iOS Client Key',
			'Automatic Zotero Android Client Key',
			'Automatic Zotero Client Key (Windows)'
		] as $name) {
			$key = $this->createKey(self::$config['userID'], ['library' => true, 'write' => true], null, $name);
			$this->assert201($this->createSession(self::$config['userID'], $key));
		}
		
		$key = $this->createKey(
			self::$config['userID'],
			['library' => true, 'notes' => true, 'write' => true],
			['all' => ['library' => true, 'write' => true]],
			"My Zotero Client Key"
		);
		$response = $this->createSession(self::$config['userID'], $key);
		$this->assert403($response, "Key cannot create web sessions");
	}
	
	
	public function test_should_require_user_api_key() {
		// No key
		$response = HTTP::post(
			self::$config['apiURLPrefix'] . "users/" . self::$config['userID'] . "/websession",
			self::STORAGE_BODY
		);
		$this->assert403($response);
		
		// Super-user
		$response = API::superPost("users/" . self::$config['userID'] . "/websession", self::STORAGE_BODY);
		$this->assert403($response);
	}
	
	
	private function createSession($userID, $key, $headers = []) {
		return HTTP::post(
			self::$config['apiURLPrefix'] . "users/$userID/websession",
			self::STORAGE_BODY,
			array_merge(["Zotero-API-Key: $key"], $headers)
		);
	}
	
	
	private function createToken($userID, $key, $headers = []) {
		$response = $this->createSession($userID, $key, $headers);
		$this->assert201($response);
		return API::getJSONFromResponse($response)['token'];
	}
	
	
	private function redeem($token, $scope = 'storage') {
		return API::superPost("websession/redeem", json_encode(['token' => $token, 'scope' => $scope]));
	}
	
	
	/**
	 * Create a key the way its name implies: automatic client keys with platform suffixes via
	 * a login session, legacy automatic client keys with credentials, and other keys as root
	 */
	private function createKey($userID, $userAccess, $groupAccess = null, $name = 'Automatic Zotero Client Key (macOS)') {
		$access = [];
		if ($userAccess) {
			$access['user'] = $userAccess;
		}
		if ($groupAccess) {
			$access['groups'] = $groupAccess;
		}
		
		$userAgents = [
			'Automatic Zotero Client Key (macOS)' => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10.15) Zotero/7.0',
			'Automatic Zotero Client Key (Windows)' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Zotero/7.0'
		];
		if (isset($userAgents[$name])) {
			$response = HTTP::post(
				self::$config['apiURLPrefix'] . "keys/sessions",
				"",
				["User-Agent: " . $userAgents[$name]]
			);
			$this->assert201($response);
			$sessionToken = API::getJSONFromResponse($response)['sessionToken'];
			
			$response = API::superPost(
				"keys/sessions/complete",
				json_encode([
					'sessionToken' => $sessionToken,
					'userID' => $userID,
					'access' => $access
				])
			);
			$this->assert204($response);
			
			$response = HTTP::get(self::$config['apiURLPrefix'] . "keys/sessions/$sessionToken");
			$this->assert200($response);
			$key = API::getJSONFromResponse($response)['apiKey'];
		}
		else if (strpos($name, 'Automatic Zotero ') === 0) {
			$suffix = $userID == self::$config['userID2'] ? '2' : '';
			$response = HTTP::post(
				self::$config['apiURLPrefix'] . "keys",
				json_encode([
					'username' => self::$config['username' . $suffix],
					'password' => self::$config['password' . $suffix],
					'name' => $name,
					'access' => $access
				]),
				["Zotero-API-Version: 3"]
			);
			$this->assert201($response);
			$key = API::getJSONFromResponse($response)['key'];
		}
		else {
			$response = API::superPost(
				"users/$userID/keys",
				json_encode([
					'name' => $name,
					'access' => $access
				])
			);
			$this->assert201($response);
			$key = API::getJSONFromResponse($response)['key'];
		}
		self::$keysToDelete[] = $key;
		return $key;
	}
}
