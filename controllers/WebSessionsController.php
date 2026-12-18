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

require('ApiController.php');

class WebSessionsController extends ApiController {
	/**
	 * POST /users/:userID/websession
	 *
	 * Create a one-time token that www redeems to open a web page for the user. The request
	 * must be authenticated with the user's own API key, and the key must meet the scope's
	 * requirements.
	 *
	 * Request body: {"scope": "storage"}
	 * Response: 201 {"token": "<token>"}
	 */
	public function create() {
		$this->allowMethods(['POST']);
		
		if (!$this->apiKey || $this->userID != $this->objectUserID) {
			$this->e403();
		}
		
		$json = json_decode($this->body, true);
		if (!is_array($json) || !isset($json['scope'])) {
			$this->e400("'scope' not provided");
		}
		$scope = $json['scope'];
		if (!Zotero_WebSessions::isValidScope($scope)) {
			$this->e400("Invalid scope");
		}
		
		$keyObj = Zotero_Keys::getByKey($this->apiKey);
		if (!$keyObj || !Zotero_WebSessions::canCreate($keyObj, $this->permissions)) {
			$this->e403("Key cannot create web sessions");
		}
		
		$ttl = null;
		if (Z_ENV_TESTING_SITE && isset($_SERVER['HTTP_ZOTERO_TEST_WEB_SESSION_TTL'])) {
			$ttl = (int) $_SERVER['HTTP_ZOTERO_TEST_WEB_SESSION_TTL'];
		}
		$token = Zotero_WebSessions::create($scope, $keyObj, $ttl);
		if (!$token) {
			$this->e503("Web sessions are not available");
		}
		StatsD::increment("websession.create.$scope", 1);
		
		header('Content-Type: application/json');
		header('Cache-Control: no-store');
		header("HTTP/1.1 201 Created");
		echo Zotero_Utilities::formatJSON(['token' => $token]);
		$this->end();
	}
	
	
	/**
	 * POST /websession/redeem
	 *
	 * Consume a token created by create(). Super-user only.
	 *
	 * Request body: {"token": "<token>", "scope": "storage"}
	 * Response: 200 {"userID": 123, "username": "...", "scope": "storage"}, or 404 if the
	 * token is unknown, expired, already redeemed, or for a different scope
	 */
	public function redeem() {
		if (!$this->permissions->isSuper()) {
			$this->e404();
		}
		
		$this->allowMethods(['POST']);
		
		$json = json_decode($this->body, true);
		if (!is_array($json) || !isset($json['token']) || !is_string($json['token'])) {
			$this->e400("'token' not provided");
		}
		if (!isset($json['scope']) || !Zotero_WebSessions::isValidScope($json['scope'])) {
			$this->e400("Invalid scope");
		}
		$scope = $json['scope'];
		
		$data = Zotero_WebSessions::redeem($json['token'], $scope);
		if (!$data) {
			$this->e404("Token not found");
		}
		StatsD::increment("websession.redeem.$scope", 1);
		
		header('Content-Type: application/json');
		header('Cache-Control: no-store');
		echo Zotero_Utilities::formatJSON([
			'userID' => $data['userID'],
			'username' => Zotero_Users::getUsername($data['userID']),
			'scope' => $scope
		]);
		$this->end();
	}
}
