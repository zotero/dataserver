/**
 * Cache API tests
 * Port of tests/remote/tests/API/3/CacheTest.php
 */

import { assert } from 'chai';
import config from 'config';
import { API } from '../../api3.js';
import { setup } from '../../setup.js';

describe('Caching', function () {
	this.timeout(30000);

	before(async function () {
		await setup();
		API.useAPIKey(config.get('apiKey'));
		API.useAPIVersion(3);
		await API.userClear(config.get('userID'));
	});

	after(async function () {
		await API.userClear(config.get('userID'));
	});

	// PHP: testCacheCreatorPrimaryData
	it('should cache creator primary data', async function () {
		let data = {
			title: 'Title',
			creators: [
				{
					creatorType: 'author',
					firstName: 'First',
					lastName: 'Last'
				},
				{
					creatorType: 'editor',
					firstName: 'Ed',
					lastName: 'McEditor'
				}
			]
		};

		let key = await API.createItem('book', data, 'key');

		let response = await API.userGet(
			config.get('userID'),
			`items/${key}?content=csljson`
		);
		let json = JSON.parse(API.getContentFromResponse(response));
		assert.equal(json.author[0].given, 'First');
		assert.equal(json.author[0].family, 'Last');
		assert.equal(json.editor[0].given, 'Ed');
		assert.equal(json.editor[0].family, 'McEditor');
	});

	describe('Item searches', function () {
		// Request each list twice, so that the second request can use a list cached by the first
		async function getKeys(path) {
			let lists = [];
			for (let i = 0; i < 2; i++) {
				let response = await API.userGet(config.get('userID'), path);
				assert.equal(response.getStatus(), 200);
				let body = response.getBody().trim();
				lists.push(
					path.includes('format=keys')
						? (body ? body.split('\n') : [])
						: JSON.parse(body).map(x => x.key)
				);
			}
			assert.deepEqual(lists[1], lists[0]);
			return lists[1];
		}

		async function patchItem(key, json) {
			let version = await API.getLibraryVersion();
			let response = await API.userPatch(
				config.get('userID'),
				`items/${key}`,
				JSON.stringify(json),
				[
					'Content-Type: application/json',
					`If-Unmodified-Since-Version: ${version}`
				]
			);
			assert.equal(response.getStatus(), 204);
		}

		beforeEach(async function () {
			await API.userClear(config.get('userID'));
		});

		it('should return the same items for pages and for format=keys', async function () {
			// Empty library
			assert.deepEqual(await getKeys('items/top'), []);
			assert.deepEqual(await getKeys('items/top?format=keys'), []);
			
			let keys = [];
			for (let title of ['C', 'A', 'E', 'B', 'D']) {
				keys.push(await API.createItem('book', { title }, 'key'));
			}
			let [c, a, e, b, d] = keys;

			let sort = 'sort=title&direction=asc';
			assert.deepEqual(await getKeys(`items/top?format=keys&${sort}`), [a, b, c, d, e]);
			assert.deepEqual(await getKeys(`items/top?${sort}&limit=2`), [a, b]);
			assert.deepEqual(await getKeys(`items/top?${sort}&start=2&limit=2`), [c, d]);
			assert.deepEqual(await getKeys(`items/top?${sort}&start=4&limit=2`), [e]);
			assert.deepEqual(await getKeys(`items/top?${sort}&start=6&limit=2`), []);
			assert.deepEqual(
				await getKeys('items/top?format=keys&sort=title&direction=desc'),
				[e, d, c, b, a]
			);

			let response = await API.userGet(
				config.get('userID'), `items/top?${sort}&start=2&limit=2`
			);
			assert.equal(response.getHeader('Total-Results'), 5);
		});

		it('should reflect added, renamed, trashed, and deleted items', async function () {
			let path = 'items/top?sort=title&direction=asc';
			let a = await API.createItem('book', { title: 'A' }, 'key');
			let b = await API.createItem('book', { title: 'B' }, 'key');
			assert.deepEqual(await getKeys(path), [a, b]);

			let c = await API.createItem('book', { title: 'C' }, 'key');
			assert.deepEqual(await getKeys(path), [a, b, c]);

			await patchItem(a, { title: 'D' });
			assert.deepEqual(await getKeys(path), [b, c, a]);

			await patchItem(b, { deleted: 1 });
			assert.deepEqual(await getKeys(path), [c, a]);
			assert.deepEqual(await getKeys(path + '&includeTrashed=1'), [b, c, a]);

			let response = await API.userDelete(
				config.get('userID'),
				`items/${c}`,
				[`If-Unmodified-Since-Version: ${await API.getLibraryVersion()}`]
			);
			assert.equal(response.getStatus(), 204);
			assert.deepEqual(await getKeys(path), [a]);
		});
	});
});
