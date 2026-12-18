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

require('ApiController.php');

class KeysController extends ApiController {
	public function keys() {
		$syncStart = false;
		
		$userID = $this->objectUserID;
		$key = $this->objectName;
		if ($key == 'current') {
			$key = $this->apiKey;
			
			if (!empty($_SERVER['HTTP_USER_AGENT'])
					&& strpos($_SERVER['HTTP_USER_AGENT'], 'Zotero/') !== false) {
				$syncStart = true;
			}
		}
		
		$this->allowMethods(['GET', 'POST', 'PUT', 'DELETE']);
		
		$isSuper = $this->permissions->isSuper();
		
		if ($key) {
			$keyObj = Zotero_Keys::getByKey($key);
			if (!$keyObj) {
				$this->e404("Key '$key' not found");
			}
			$isWebsite = $isSuper
				|| ($this->apiVersion >= 3 && $this->cookieAuth && $keyObj->userID == $this->userID);
		}
		else {
			$keyObj = null;
			$isWebsite = $isSuper
				|| ($this->apiVersion >= 3 && $this->cookieAuth && $userID == $this->userID);
		}
		
		$options = [
			'website' => $isWebsite,
			'super' => $isSuper,
			'includeEmails' => !empty($_GET['includeEmails'])
		];
		
		if ($this->method == 'GET') {
			// Single key
			if ($key) {
				// /users/<userID>/keys/<keyID> (deprecated)
				if ($userID) {
					// If we have a userID, make sure it matches
					if ($keyObj->userID != $userID) {
						$this->e404("Key not found");
					}
				}
				// /keys/<keyID>
				else {
					if ($this->apiVersion < 3) {
						$this->e404();
					}
				}
				
				if ($this->apiVersion >= 3) {
					$json = $keyObj->toJSON($options);
					
					if (!$isWebsite) {
						unset($json['name']);
					}
					
					header('Content-Type: application/json');
					echo Zotero_Utilities::formatJSON($json);
					
					if ($syncStart) {
						StatsD::increment("sync.start");
					}
				}
				else {
					$this->responseXML = $keyObj->toXML($options);
					
					if (!$isSuper) {
						unset($this->responseXML->name);
					}
				}
			}
			
			// All of the user's keys
			else {
				if (!$isWebsite) {
					$this->e403();
				}
				
				$keyObjs = Zotero_Keys::getUserKeys($userID);
				if ($keyObjs) {
					if ($this->apiVersion >= 3) {
						$json = [];
						foreach ($keyObjs as $keyObj) {
							$json[] = $keyObj->toJSON($options);
						}
						echo Zotero_Utilities::formatJSON($json);
					}
					else {
						$xml = new SimpleXMLElement('<keys/>');
						$domXML = dom_import_simplexml($xml);
						foreach ($keyObjs as $keyObj) {
							$keyXML = $keyObj->toXML($options);
							$domKeyXML = dom_import_simplexml($keyXML);
							$node = $domXML->ownerDocument->importNode($domKeyXML, true);
							$domXML->appendChild($node);
						}
						$this->responseXML = $xml;
					}
				}
			}
		}
		
		else if ($this->method == 'DELETE') {
			if (!$key) {
				$this->e400("DELETE requests must include a key");
			}
			
			Zotero_DB::beginTransaction();
			
			$keyObj = Zotero_Keys::getByKey($key);
			if (!$keyObj) {
				$this->e404("Key '$key' does not exist");
			}
			$keyObj->erase();
			Zotero_DB::commit();
			
			header("HTTP/1.1 204 No Content");
			exit;
		}
		
		else {
			if ($this->method == 'POST') {
				if ($key) {
					$this->e400("POST requests cannot include a key (did you mean PUT?)");
				}
				
				if ($this->apiVersion >= 3) {
					$json = json_decode($this->body, true);
					if (!$json) {
						$this->e400("$this->method data is not valid JSON");
					}
					
					if (!empty($json['key'])) {
						$this->e400("POST requests cannot contain a key in '" . $this->body . "'");
					}
					
					// If not website and not /users/:userID/keys, check for 'username'/'password'
					// in JSON
					if (!$isWebsite) {
						if ($userID) {
							$this->e403();
						}
						$userID = $this->authenticateKeyJSON($json);
						$withCredentials = true;
					}
					
					$fields = $this->getFieldsFromJSON($json);
				}
				else {
					if (!$isWebsite) {
						$this->e403();
					}
					
					try {
						$keyXML = @new SimpleXMLElement($this->body);
					}
					catch (Exception $e) {
						$this->e400("$this->method data is not valid XML");
					}
					
					if (!empty($key['key'])) {
						$this->e400("POST requests cannot contain a key in '" . $this->body . "'");
					}
					
					$fields = $this->getFieldsFromKeyXML($keyXML);
				}
				
				// Automatic client keys are created by clients -- with credentials, using the
				// legacy names, or via login sessions -- and can't be created directly
				if (isset($fields['name']) && Zotero_Keys::isAutomaticClientKeyName($fields['name'])) {
					$legacyNames = [
						'Automatic Zotero Client Key',
						'Automatic Zotero iOS Client Key',
						'Automatic Zotero Android Client Key'
					];
					if (empty($withCredentials) || !in_array($fields['name'], $legacyNames)) {
						$this->e400("Invalid key name");
					}
				}
				
				Zotero_DB::beginTransaction();
				
				try {
					$keyObj = new Zotero_Key;
					$keyObj->userID = $userID;
					foreach ($fields as $field=>$val) {
						if ($field == 'accessJSON') {
							// JSON format -- use setPermissionsFromAccessJSON
							$keyObj->setPermissionsFromAccessJSON($userID, $val);
						}
						else if ($field == 'access') {
							// XML format -- use intermediate format
							foreach ($val as $access) {
								$this->setKeyPermissions($keyObj, $access);
							}
						}
						else {
							$keyObj->$field = $val;
						}
					}
					$keyObj->save();
				}
				catch (Exception $e) {
					if ($e->getCode() == Z_ERROR_KEY_NAME_TOO_LONG) {
						$this->e400($e->getMessage());
					}
					$this->handleException($e);
				}

				if ($this->apiVersion >= 3) {
					header('Content-Type: application/json');
					echo Zotero_Utilities::formatJSON($keyObj->toJSON($options));
				}
				else {
					$this->responseXML = $keyObj->toXML($options);
				}
				
				Zotero_DB::commit();
				
				$url = Zotero_API::getKeyURI($keyObj);
				$this->responseCode = 201;
				header("Location: " . $url, false, 201);
			}
			
			else if ($this->method == 'PUT') {
				if (!$key) {
					$this->e400("PUT requests must include a key (did you mean POST?)");
				}
				
				if ($this->apiVersion >= 3) {
					$json = json_decode($this->body, true);
					if (!$json) {
						$this->e400("$this->method data is not valid JSON");
					}
					
					// If not website and not /users/:userID/keys/:key, check for
					// 'username'/'password' in JSON
					if (!$isWebsite) {
						if ($userID) {
							$this->e403();
						}
						$userID = $this->authenticateKeyJSON($json);
					}
					
					$fields = $this->getFieldsFromJSON($json);
				}
				else {
					if (!$isWebsite) {
						$this->e403();
					}
					
					try {
						$keyXML = @new SimpleXMLElement($this->body);
					}
					catch (Exception $e) {
						$this->e400("$this->method data is not valid XML");
					}
					
					$fields = $this->getFieldsFromKeyXML($keyXML);
				}
				
				// Key attribute is optional, but, if it's there, make sure it matches
				if (isset($fields['key']) && $fields['key'] != $key) {
					$this->e400("Key '{$fields['key']}' does not match key '$key' from URI");
				}
				
				Zotero_DB::beginTransaction();
				
				try {
					$keyObj = Zotero_Keys::getByKey($key);
					if (!$keyObj) {
						$this->e404("Key '$key' does not exist");
					}
					// Credentialed requests can only modify the authenticated user's own keys
					if (!$isWebsite && $userID != $keyObj->userID) {
						$this->e403();
					}
					// Automatic client keys are managed by the client (via login sessions) and
					// can't be edited directly, and other keys can't be given an automatic name
					if (Zotero_Keys::isAutomaticClientKeyName($keyObj->name)) {
						$this->e403("Automatic client keys cannot be modified");
					}
					if (isset($fields['name']) && Zotero_Keys::isAutomaticClientKeyName($fields['name'])) {
						$this->e400("Invalid key name");
					}
					foreach ($fields as $field=>$val) {
						if ($field == 'accessJSON') {
							// JSON format -- use setPermissionsFromAccessJSON
							$keyObj->setPermissionsFromAccessJSON($keyObj->userID, $val);
						}
						else if ($field == 'access') {
							// XML format -- use intermediate format
							foreach ($val as $access) {
								$this->setKeyPermissions($keyObj, $access);
							}
						}
						else {
							$keyObj->$field = $val;
						}
					}
					$keyObj->save();
				}
				catch (Exception $e) {
					if ($e->getCode() == Z_ERROR_KEY_NAME_TOO_LONG) {
						$this->e400($e->getMessage());
					}
					$this->handleException($e);
				}
				
				if ($this->apiVersion >= 3) {
					echo Zotero_Utilities::formatJSON($keyObj->toJSON($options));
				}
				else {
					$this->responseXML = $keyObj->toXML($options);
				}
				
				Zotero_DB::commit();
			}
		}
		
		if ($this->apiVersion >= 3) {
			$this->end();
		}                             
		else {
			header('Content-Type: application/xml');
			$xmlstr = $this->responseXML->asXML();
			
			$doc = new DOMDocument('1.0');
			
			$doc->loadXML($xmlstr);
			$doc->formatOutput = true;
			echo $doc->saveXML();
			exit;
		}
	}
	
	
	private function authenticateKeyJSON($json) {
		if (empty($json['username']) || empty($json['password'])) {
			$this->e403();
		}
		
		// Authenticate username/password
		$userID = Zotero_Users::authenticate(
			'password',
			[
				'username' => $json['username'],
				'password' => $json['password']
			]
		);
		if (!$userID) {
			$this->e403('Invalid username/password');
		}
		return $userID;
	}
	
	
	protected function getFieldsFromJSON($json) {
		if (!isset($json['name'])) {
			throw new Exception("Key name not provided", Z_ERROR_INVALID_INPUT);
		}

		$fields = [];
		$fields['name'] = $json['name'];
		// Return original access JSON format for use with setPermissionsFromAccessJSON()
		if (!empty($json['access'])) {
			$fields['accessJSON'] = $json['access'];
		}
		return $fields;
	}
	
	
	protected function getFieldsFromKeyXML(SimpleXMLElement $xml) {
		$fields = array();
		$fields['name'] = (string) $xml->name;
		$fields['access'] = array();
		foreach ($xml->access as $access) {
			$a = array();
			if (isset($access['group'])) {
				$a['group'] = $access['group'] == 'all' ? 0 : (int) $access['group'];
			}
			else {
				$a['library'] = (int) $access['library'];
				$a['notes'] = (int) $access['notes'];
			}
			$a['write'] = isset($access['write']) ? (bool) (int) $access['write'] : false;
			$fields['access'][] = $a;
		}
		return $fields;
	}
	
	
	protected function setKeyPermissions($keyObj, $accessElement) {
		foreach ($accessElement as $accessField=>$accessVal) {
			// 'write' is handled below
			if ($accessField == 'write') {
				continue;
			}
			
			// Group library access (<access group="23456"/>)
			if ($accessField == 'group') {
				// Grant access to all groups
				if ($accessVal === 0) {
					$keyObj->setPermission(0, 'group', true);
					$keyObj->setPermission(0, 'write', $accessElement['write']);
				}
				else {
					$group = Zotero_Groups::get($accessVal);
					if (!$group) {
						$this->e400("Group not found");
					}
					if (!$group->hasUser($keyObj->userID)) {
						$this->e400("User $this->id is not a member of group $group->id");
					}
					$keyObj->setPermission($group->libraryID, 'library', true);
					$keyObj->setPermission($group->libraryID, 'write', $accessElement['write']);
				}
			}
			// Personal library access (<access library="1" notes="0"/>)
			else {
				$libraryID = Zotero_Users::getLibraryIDFromUserID($keyObj->userID);
				$keyObj->setPermission($libraryID, $accessField, $accessVal);
				$keyObj->setPermission($libraryID, 'write', $accessElement['write']);
			}
		}
	}
}
