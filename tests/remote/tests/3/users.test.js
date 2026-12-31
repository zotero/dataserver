/**
 * User API tests
 */

import config from 'config';
import { API } from '../../api3.js';
import {
	assert204,
	assert400,
	assert404,
	assert405
} from '../../assertions3.js';
import { setup } from '../../setup.js';

describe('Users', function () {
	this.timeout(30000);
	
	before(async function () {
		await setup();
		API.useAPIKey(config.get('apiKey'));
		API.useAPIVersion(3);
	});
	
	describe('POST /users/:userID/refresh', function () {
		it('should refresh a user for a super-user request', async function () {
			let response = await API.superPost(`users/${config.get('userID')}/refresh`, '');
			assert204(response);
		});
		
		it('should return 404 for a user who does not exist', async function () {
			let response = await API.superPost('users/4294967295/refresh', '');
			assert404(response);
		});
		
		it('should reject an invalid user ID', async function () {
			let response = await API.superPost(`users/${config.get('userID')}abc/refresh`, '');
			assert400(response);
		});
		
		it('should reject GET requests', async function () {
			let response = await API.superGet(`users/${config.get('userID')}/refresh`);
			assert405(response);
		});
		
		it('should not be available with an API key', async function () {
			let response = await API.userPost(config.get('userID'), 'refresh', '');
			assert404(response);
		});
	});
});
