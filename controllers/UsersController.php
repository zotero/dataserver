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

class UsersController extends ApiController {
	/**
	 * POST /users/:userID/refresh
	 *
	 * Update stored and cached data for a user -- username, real name, and whether the user is
	 * banned -- after a change on the website. Super-user only.
	 *
	 * Response: 204, or 404 if the user doesn't exist on the website
	 */
	public function refresh() {
		if (!$this->permissions->isSuper()) {
			$this->e404();
		}
		
		$this->allowMethods(['POST']);
		
		if (!$this->objectID || !is_int($this->objectID)) {
			$this->e400("Invalid user ID");
		}
		
		try {
			Zotero_Users::refreshFromWWW($this->objectID);
		}
		catch (Exception $e) {
			if ($e->getCode() == Z_ERROR_USER_NOT_FOUND) {
				$this->e404("User not found");
			}
			throw $e;
		}
		
		$this->e204();
	}
}
