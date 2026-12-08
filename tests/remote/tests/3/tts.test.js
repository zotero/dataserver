/**
 * TTS API tests
 * Tests for /tts/speak, /tts/voices, and /tts/credits endpoints
 */

import { assert } from 'chai';
import config from 'config';
import crypto from 'crypto';
import { API } from '../../api3.js';
import {
	assert200,
	assert302,
	assert400,
	assert403,
	assert429,
} from '../../assertions3.js';
import { setup } from '../../setup.js';

describe('TTS', function () {
	this.timeout(60000);

	let testKey;
	// Populated from /tts/voices in before() -- keyed by locale
	let voices = {};
	// One default en-US voice from each provider entry in /tts/voices, in the
	// order they appear under standard then premium. Used by the timestamps
	// tests, which iterate every provider rather than naming any of them.
	let perProviderVoices = [];

	before(async function () {
		testKey = config.get('ttsTestKey');
		if (!testKey) {
			this.skip();
		}
		await setup();
		API.useAPIKey(config.get('apiKey'));
		API.useAPIVersion(3);

		// Fetch the voice list and pick the first default voice per locale
		let response = await API.get('tts/voices');
		assert200(response);
		let json = JSON.parse(response.getBody());
		assert.property(json, 'standard');
		assert.property(json, 'premium');
		let provider = json.standard[0];
		for (let [locale, groups] of Object.entries(provider.locales)) {
			let defaults = groups.default || [];
			if (defaults.length >= 2) {
				voices[locale] = defaults.slice(0, 2);
			}
			else if (defaults.length === 1) {
				voices[locale] = defaults;
			}
		}
		assert.isAbove(Object.keys(voices).length, 0, 'Expected at least one locale with voices');
		assert.property(voices, 'en-US', 'Expected en-US voices');

		// One default en-US voice per provider entry for the timestamps tests.
		for (let p of [...(json.standard || []), ...(json.premium || [])]) {
			let voice = p?.locales?.['en-US']?.default?.[0];
			if (voice) perProviderVoices.push(voice);
		}
	});

	beforeEach(function () {
		API.useAPIKey(config.get('apiKey'));
	});

	/**
	 * Helper to POST to /tts/speak with the test key and given params.
	 */
	function speak(params) {
		let body = JSON.stringify({ test: testKey, ...params });
		return API.post(
			'tts/speak',
			body,
			[['Content-Type', 'application/json']]
		);
	}

	/**
	 * Generate random text to force cache misses.
	 */
	function randomText(prefix = 'Test synthesis') {
		return `${prefix} ${crypto.randomBytes(8).toString('hex')}`;
	}

	describe('/voices', function () {
		it('should expose cacheVersion on each provider group', async function () {
			let response = await API.get('tts/voices');
			assert200(response);
			let json = JSON.parse(response.getBody());
			let groups = [...(json.standard || []), ...(json.premium || [])];
			assert.isAbove(groups.length, 0, 'Expected at least one provider group');
			for (let group of groups) {
				assert.property(group, 'cacheVersion');
				assert.isNumber(group.cacheVersion);
			}
		});
	});

	describe('/credits', function () {
		it('should return remaining credits', async function () {
			let response = await API.get('tts/credits');
			assert200(response);
			let json = JSON.parse(response.getBody());
			assert.property(json, 'standardCreditsRemaining');
			assert.property(json, 'premiumCreditsRemaining');
			assert.isNumber(json.standardCreditsRemaining);
			assert.isNumber(json.premiumCreditsRemaining);
			assert.oneOf(json.plan, ['free', 'personal', 'lab', 'institutional']);
		});
	});

	describe('Resume Premium', function () {
		function setStorage(userID, quota, expiration) {
			return API.post(
				`users/${userID}/storageadmin`,
				`quota=${quota}&expiration=${expiration}`,
				['Content-Type: application/x-www-form-urlencoded'],
				{
					username: config.get('rootUsername'),
					password: config.get('rootPassword')
				}
			);
		}
		
		async function getCredits() {
			let response = await API.get('tts/credits');
			assert200(response);
			return JSON.parse(response.getBody());
		}
		
		it('should resume Premium for a personal plan', async function () {
			let expiration = Math.floor(Date.now() / 1000) + 86400 * 365;
			assert200(await setStorage(config.get('userID'), 2000, expiration));
			try {
				let response = await API.get('tts/voices');
				assert200(response);
				assert.equal(response.getHeader('Zotero-TTS-Resume-Premium'), '1');
				// The voice list stays keyed only by tier
				assert.sameMembers(Object.keys(JSON.parse(response.getBody())), ['standard', 'premium']);
				
				let json = await getCredits();
				assert.equal(json.plan, 'personal');
				assert.isTrue(json.resumePremium);
			}
			finally {
				assert200(await setStorage(config.get('userID'), 0, 0));
			}
		});
		
		it("shouldn't resume Premium for a free plan", async function () {
			let response = await API.get('tts/voices');
			assert200(response);
			assert.isNull(response.getHeader('Zotero-TTS-Resume-Premium'));
			
			let json = await getCredits();
			assert.equal(json.plan, 'free');
			assert.notProperty(json, 'resumePremium');
		});
	});
	
	describe('/credits -- plan limits', function () {
		const UNLIMITED = 1000000;
		
		async function setPersonalPlan(userID, quota) {
			let expiration = quota ? Math.floor(Date.now() / 1000) + 86400 * 365 : 0;
			let response = await API.post(
				`users/${userID}/storageadmin`,
				`quota=${quota}&expiration=${expiration}`,
				['Content-Type: application/x-www-form-urlencoded'],
				{
					username: config.get('rootUsername'),
					password: config.get('rootPassword')
				}
			);
			assert200(response);
		}
		
		async function getCredits(apiKey) {
			API.useAPIKey(apiKey);
			let response = await API.get('tts/credits');
			assert200(response);
			return JSON.parse(response.getBody());
		}
		
		// Get the remaining Premium credits and reported plan for each personal plan quota
		async function getCreditsByPlan(userID, apiKey, quotas) {
			let results = {};
			for (let quota of quotas) {
				await setPersonalPlan(userID, quota);
				let json = await getCredits(apiKey);
				results[quota] = {
					premium: json.premiumCreditsRemaining,
					plan: json.plan,
				};
			}
			return results;
		}
		
		after(async function () {
			await setPersonalPlan(config.get('userID'), 0);
			if (config.has('ttsInstitutionalUserID') && config.get('ttsInstitutionalUserID')) {
				await setPersonalPlan(config.get('ttsInstitutionalUserID'), 0);
			}
		});
		
		it('should give personal plans Premium credits by storage quota', async function () {
			let credits = await getCreditsByPlan(
				config.get('userID'),
				config.get('apiKey'),
				[2000, 6000, 10000, UNLIMITED, 1500000]
			);
			for (let quota in credits) {
				assert.equal(credits[quota].plan, 'personal', `plan for ${quota} MB`);
			}
			// 2 GB: 12000, 6 GB: 24000, unlimited: 48000
			assert.equal(credits[6000].premium - credits[2000].premium, 24000 - 12000);
			assert.equal(credits[UNLIMITED].premium - credits[2000].premium, 48000 - 12000);
			// Legacy quotas get the largest tier at or below them
			assert.equal(credits[10000].premium, credits[6000].premium);
			assert.equal(credits[1500000].premium, credits[UNLIMITED].premium);
		});
		
		it('should keep the default personal Premium credits for a 2 GB plan', async function () {
			let credits = await getCreditsByPlan(
				config.get('userID'),
				config.get('apiKey'),
				[0, 2000, 1000]
			);
			assert.equal(credits[0].plan, 'free');
			assert.equal(credits[2000].plan, 'personal');
			// A quota below every configured tier gets the default personal limit too
			assert.equal(credits[1000].premium, credits[2000].premium);
			assert.isAbove(credits[2000].premium, credits[0].premium);
		});
		
		// Needs a user covered by an institutional or lab storage plan on the test
		// server, set as ttsInstitutionalUserID and ttsInstitutionalAPIKey in the config
		it('should give institutional users the higher personal Premium credits', async function () {
			let userID = config.has('ttsInstitutionalUserID') && config.get('ttsInstitutionalUserID');
			let apiKey = config.has('ttsInstitutionalAPIKey') && config.get('ttsInstitutionalAPIKey');
			if (!userID || !apiKey) {
				this.skip();
			}
			let credits = await getCreditsByPlan(userID, apiKey, [0, 2000, 6000, UNLIMITED]);
			for (let quota in credits) {
				assert.oneOf(credits[quota].plan, ['institutional', 'lab'], `plan for ${quota} MB`);
			}
			// The institutional limit is at most the 2 GB plan's, so each larger plan adds the
			// difference between the personal limits
			assert.isAtLeast(credits[2000].premium, credits[0].premium);
			assert.equal(credits[6000].premium - credits[2000].premium, 24000 - 12000);
			assert.equal(credits[UNLIMITED].premium - credits[2000].premium, 48000 - 12000);
		});
	});
	
	describe('/speak -- basics', function () {
		it('should synthesize and return 302 with Location header', async function () {
			let voice = voices['en-US'][0];
			let text = randomText();
			let response = await speak({ voice, text });
			assert302(response);
			let location = response.getHeader('location');
			assert.isOk(location, 'Expected Location header');
			assert.match(location, /^https?:\/\//, 'Location should be a URL');
		});

		it('should return valid audio at redirect URL', async function () {
			let voice = voices['en-US'][0];
			let text = randomText();
			let response = await speak({ voice, text });
			assert302(response);
			let location = response.getHeader('location');

			// Follow the redirect manually
			let audioResponse = await fetch(location);
			assert.equal(audioResponse.status, 200);
			let contentType = audioResponse.headers.get('content-type');
			assert.match(contentType, /^audio\//, 'Expected audio content type');
			let buffer = await audioResponse.arrayBuffer();
			assert.isAbove(buffer.byteLength, 100, 'Audio should be non-trivial');
		});

		it('should return 302 on cache hit with same Location', async function () {
			let voice = voices['en-US'][0];
			let text = randomText();
			let response1 = await speak({ voice, text });
			assert302(response1);
			let location1 = response1.getHeader('location');

			let response2 = await speak({ voice, text });
			assert302(response2);
			let location2 = response2.getHeader('location');

			assert.equal(location1, location2, 'Cache hit should return same URL');
		});
	});

	describe('/speak -- error handling', function () {
		it('should return 400 without voice param', async function () {
			let response = await speak({ text: 'Hello' });
			assert400(response);
		});

		it('should return 400 without text param', async function () {
			let voice = voices['en-US'][0];
			let response = await speak({ voice });
			assert400(response);
		});

		it('should return 400 with invalid voice ID', async function () {
			let response = await speak({ voice: 'zz_invalid', text: 'Hello' });
			assert400(response);
		});

		it('should return 403 with wrong test key', async function () {
			let voice = voices['en-US'][0];
			let body = JSON.stringify({
				test: 'wrong_key',
				voice,
				text: 'Hello',
			});
			let response = await API.post(
				'tts/speak',
				body,
				[['Content-Type', 'application/json']]
			);
			assert403(response);
		});

		it('should return 403 without API key', async function () {
			API.useAPIKey('');
			let voice = voices['en-US'][0];
			let response = await speak({ voice, text: 'Hello' });
			assert403(response);
		});
	});

	describe('/speak -- voices and locales', function () {
		it('should synthesize with multiple en-US voices', async function () {
			for (let voice of voices['en-US']) {
				let response = await speak({
					voice,
					text: randomText(),
				});
				assert302(response);
				assert.isOk(response.getHeader('location'));
			}
		});

		let localeTexts = {
			'es-ES': 'Prueba de síntesis',
			'ja-JP': '合成テスト',
			'fr-FR': 'Test de synthèse',
			'zh-CN': '合成测试',
		};

		for (let [locale, prefix] of Object.entries(localeTexts)) {
			it(`should synthesize with ${locale} voice`, async function () {
				if (!voices[locale]) {
					this.skip();
				}
				let response = await speak({
					voice: voices[locale][0],
					text: randomText(prefix),
				});
				assert302(response);
				assert.isOk(response.getHeader('location'));
			});
		}
	});

	describe('/speak -- timestamps', function () {
		// Validate the shape of a single timestamps entry.
		function assertEntryShape(t, sourceText) {
			assert.isNumber(t.start);
			assert.isNumber(t.end);
			assert.isAtLeast(t.end, t.start);
			assert.isNumber(t.charStart);
			assert.isNumber(t.charEnd);
			assert.isAtLeast(t.charStart, 0);
			assert.isAbove(t.charEnd, t.charStart);
			assert.isAtMost(t.charEnd, sourceText.length);
			assert.notProperty(t, 'word', 'Server response should not include `word`');
		}

		// Run the same JSON-shape check against every provider.
		for (let i = 0; i < 3; i++) {
			it(`should return JSON with audioURL for provider #${i}`, async function () {
				if (!perProviderVoices[i]) this.skip();
				let voice = perProviderVoices[i];
				let text = randomText();
				let response = await speak({ voice, text, timestamps: 1 });
				assert200(response);
				assert.match(response.getHeader('Content-Type'), /^application\/json/);
				let json = JSON.parse(response.getBody());
				assert.property(json, 'audioURL');
				assert.match(json.audioURL, /^https?:\/\//);
				// `timestamps` may be absent (provider can't produce alignment)
				// or a (possibly empty) array; both are valid.
				if (json.timestamps !== undefined) {
					assert.isArray(json.timestamps);
					let prevStart = -Infinity;
					for (let t of json.timestamps) {
						assertEntryShape(t, text);
						assert.isAtLeast(t.start, prevStart, 'starts must be non-decreasing');
						prevStart = t.start;
					}
				}
			});
		}

		it('at least one provider should produce timestamps', async function () {
			if (perProviderVoices.length === 0) this.skip();
			let saw = false;
			for (let voice of perProviderVoices) {
				let text = randomText();
				let response = await speak({ voice, text, timestamps: 1 });
				assert200(response);
				let json = JSON.parse(response.getBody());
				if (Array.isArray(json.timestamps) && json.timestamps.length > 0) {
					saw = true;
					break;
				}
			}
			assert.isTrue(saw, 'Expected at least one provider to return non-empty timestamps');
		});

		it('should preserve existing 302 behavior when flag is omitted', async function () {
			let voice = perProviderVoices[0] || voices['en-US'][0];
			let text = randomText();
			let response = await speak({ voice, text });
			assert302(response);
			assert.isOk(response.getHeader('location'));
		});

		it('should hit cache and return identical timestamps on repeat call', async function () {
			// Find a provider that returns timestamps (skip if none).
			let voice = null;
			let firstJSON = null;
			let text = randomText();
			for (let v of perProviderVoices) {
				let response = await speak({ voice: v, text, timestamps: 1 });
				assert200(response);
				let json = JSON.parse(response.getBody());
				if (Array.isArray(json.timestamps) && json.timestamps.length > 0) {
					voice = v;
					firstJSON = json;
					break;
				}
			}
			if (!voice) this.skip();
			let response2 = await speak({ voice, text, timestamps: 1 });
			assert200(response2);
			let secondJSON = JSON.parse(response2.getBody());
			assert.equal(secondJSON.audioURL, firstJSON.audioURL);
			assert.deepEqual(secondJSON.timestamps, firstJSON.timestamps);
		});

		it('should populate sibling on no-flag synth so later flag request hits cache', async function () {
			// Seed the cache without the flag, then request with it. If the
			// provider supports timestamps, the second call must be a cache
			// hit (same audioURL) AND return non-empty timestamps from the
			// sibling written during the seed call.
			let seeded = false;
			for (let v of perProviderVoices) {
				let text = randomText();
				let r1 = await speak({ voice: v, text });
				assert302(r1);
				let firstURL = r1.getHeader('location');

				let r2 = await speak({ voice: v, text, timestamps: 1 });
				assert200(r2);
				let json = JSON.parse(r2.getBody());
				assert.equal(json.audioURL, firstURL, 'Cache hit must reuse the same audio URL');
				if (Array.isArray(json.timestamps) && json.timestamps.length > 0) {
					seeded = true;
					break;
				}
			}
			assert.isTrue(seeded, 'Expected at least one provider to populate sibling on first synth');
		});
	});

	describe('/speak -- live rate limit', function () {
		// Test requests skip the live bucket unless they pass 'rateLimit', which
		// selects an isolated, always-enforced bucket. A small capacity and slow
		// refill let a single synthesis of the long text below exhaust it.
		let capacity = 5;
		let replenishRate = 0.01;
		let longText = 'The quick brown fox jumps over the lazy dog, and then it runs '
			+ 'all the way across the field to the river, where it stops to drink.';

		function speakLimited(bucket, params) {
			return speak({ ...params, rateLimit: { bucket, capacity, replenishRate } });
		}

		function randomBucket() {
			return crypto.randomBytes(8).toString('hex');
		}

		it('should debit a cache miss and return 429 with Retry-After once exhausted', async function () {
			let voice = voices['en-US'][0];
			let bucket = randomBucket();

			let response = await speakLimited(bucket, { voice, text: randomText(longText) });
			assert302(response);

			response = await speakLimited(bucket, { voice, text: randomText() });
			assert429(response);
			let retryAfter = response.getHeader('Retry-After');
			assert.match(retryAfter, /^[1-9][0-9]*$/, 'Expected Retry-After in whole seconds');
			// The long text produces more than 'capacity' seconds of audio, so the
			// balance is negative and refilling to 1 takes over 1/replenishRate seconds
			assert.isAbove(parseInt(retryAfter), 1 / replenishRate);
		});

		it('should not debit or block a cache hit', async function () {
			let voice = voices['en-US'][0];
			let cachedText = randomText(longText);
			// Prime the cache without a bucket
			let response = await speak({ voice, text: cachedText });
			assert302(response);

			// Repeated hits on audio longer than the capacity leave the bucket full
			let bucket = randomBucket();
			for (let i = 0; i < 3; i++) {
				response = await speakLimited(bucket, { voice, text: cachedText });
				assert302(response);
			}
			response = await speakLimited(bucket, { voice, text: randomText(longText) });
			assert302(response);

			// The bucket is now exhausted: misses are rejected, hits still succeed
			response = await speakLimited(bucket, { voice, text: randomText() });
			assert429(response);
			response = await speakLimited(bucket, { voice, text: cachedText });
			assert302(response);
		});

		it('should return 400 with invalid rateLimit', async function () {
			let voice = voices['en-US'][0];
			let response = await speak({
				voice,
				text: randomText(),
				rateLimit: { bucket: randomBucket(), capacity, replenishRate: 0 },
			});
			assert400(response);
		});
	});

	describe('/speak -- empty/unspeakable audio', function () {
		// Whitespace-only input normalizes to an empty string server-side, so
		// the provider produces no audio. The server must serve a silent
		// placeholder -- inline audio without timestamps, or an audioURL
		// pointing at a fixed placeholder key with timestamps -- mark the
		// response no-store, and never cache it under the request's cache key,
		// so a transient backend failure self-heals on the next request instead
		// of pinning silence to the cache key.
		//
		// The empty-audio path is identified by `Cache-Control: no-store`; a
		// normal synthesis (real audio) is cached and returns `immutable`. We
		// can't key off the status code, since a real synthesis with
		// timestamps=1 also returns 200. If some provider ever synthesizes real
		// audio for empty input, the case doesn't apply and we skip.
		let unspeakable = '   ';

		function isEmptyAudioResponse(response) {
			return /no-store/.test(response.getHeader('Cache-Control') || '');
		}

		it('should serve silent audio inline without caching', async function () {
			let voice = voices['en-US'][0];
			let response = await speak({ voice, text: unspeakable });
			if (!isEmptyAudioResponse(response)) {
				this.skip();
			}
			assert200(response);
			assert.match(response.getHeader('Content-Type'), /^audio\//, 'Expected inline audio');
			assert.notOk(response.getHeader('Location'), 'Empty audio must not redirect to cache');
			assert.isAbove(response.getBody().length, 0, 'Expected a non-empty silent placeholder');

			// A repeat call must also be served inline and uncached (no-store,
			// no Location), proving nothing was cached during the first call.
			let response2 = await speak({ voice, text: unspeakable });
			assert200(response2);
			assert.match(response2.getHeader('Cache-Control'), /no-store/, 'Repeat request must not be cached');
			assert.notOk(response2.getHeader('Location'), 'Repeat request must not hit a cache');
		});

		it('should return JSON with a fetchable silent audio URL when timestamps requested', async function () {
			let voice = perProviderVoices[0] || voices['en-US'][0];
			let response = await speak({ voice, text: unspeakable, timestamps: 1 });
			if (!isEmptyAudioResponse(response)) {
				this.skip();
			}
			assert200(response);
			assert.match(response.getHeader('Content-Type'), /^application\/json/);
			let json = JSON.parse(response.getBody());
			assert.property(json, 'audioURL');
			// Clients fetch audioURL via an HTTP layer that only handles http(s)
			// URLs, so the silent placeholder must be served from a real URL
			assert.match(json.audioURL, /^https:\/\//, 'audioURL should be an https URL');
			let audioResponse = await fetch(json.audioURL);
			assert.equal(audioResponse.status, 200);
			assert.match(audioResponse.headers.get('content-type'), /^audio\//, 'Expected audio content type');
			let buffer = await audioResponse.arrayBuffer();
			assert.isAbove(buffer.byteLength, 0, 'Expected a non-empty silent placeholder');
			// `timestamps` is absent for providers that can't align, or an empty
			// array for those that can -- never populated for empty audio.
			if (json.timestamps !== undefined) {
				assert.isArray(json.timestamps);
				assert.lengthOf(json.timestamps, 0);
			}
		});
	});
});
