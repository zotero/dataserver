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

use Aws\DynamoDb\DynamoDbClient;

class TTSController extends ApiController {
	private bool $testMode = false;
	private ?array $liveRateLimit = null;

	// Must match ExpirationInDays in cloudformation/tts/template.yaml.j2
	const AUDIO_CACHE_DAYS = 90;

	// Retention of per-user records and per-day markers in the TTS table, via
	// DynamoDB TTL on 'expiresAt'. Totals without user IDs (DAILY_STATS,
	// LOCALE_STATS) and credit bundles don't expire.
	const USER_DATA_RETENTION_DAYS = 395; // ~13 months
	const MARKER_RETENTION_DAYS = 62;

	// Minimal valid silent audio files (~50ms) for unspeakable input
	private static $silentAudio = [
		'audio/mpeg' => '//sQxAADwAABpAAAACAAADSAAAAETEFNRTMuMTAwVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVX/+xLEKYPAAAGkAAAAIAAANIAAAARVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVX/+xDEU4PAAAGkAAAAIAAANIAAAARVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVQ==',
		'audio/ogg' => 'T2dnUwACAAAAAAAAAADmyJxRAAAAADIdjKABE09wdXNIZWFkAQE4AYC7AAAAAABPZ2dTAAAAAAAAAAAAAObInFEBAAAAvMkyTgE9T3B1c1RhZ3MMAAAATGF2ZjYyLjMuMTAwAQAAAB0AAABlbmNvZGVyPUxhdmM2Mi4xMS4xMDAgbGlib3B1c09nZ1MABJgKAAAAAAAA5sicUQIAAACSXv09AwcGBggL5jsjq2AICKyzDsYICKyzDsY=',
	];

	// Arena config is loaded from model/tts/ArenaConfig.inc.php
	// If absent, arena mode is disabled and core TTS functionality is unaffected.
	private static $arenaConfig = null;
	private static $arenaConfigLoaded = false;

	private static function getArenaConfig(): ?array {
		if (!self::$arenaConfigLoaded) {
			$path = Z_ENV_MODEL_PATH . 'tts/ArenaConfig.inc.php';
			self::$arenaConfig = file_exists($path) ? require($path) : null;
			self::$arenaConfigLoaded = true;
		}
		return self::$arenaConfig;
	}

	private static function getTestKey(): ?string {
		$path = Z_ENV_BASE_PATH . 'tests/remote/config/local.json';
		if (!file_exists($path)) return null;
		$config = json_decode(file_get_contents($path), true);
		return $config['ttsTestKey'] ?? null;
	}

	private static $providerClasses = null;

	public function voices() {
		$this->allowMethods(['GET']);

		if (!empty($this->userID)) {
			$standardUsage = $this->getCreditsRemaining($this->userID, 'standard');
			$premiumUsage = $this->getCreditsRemaining($this->userID, 'premium');
		}

		header("Content-Type: application/json");
		if (!empty($this->userID)) {
			header("Zotero-TTS-Standard-Credits-Remaining: {$standardUsage['monthlyRemaining']}");
			header("Zotero-TTS-Premium-Credits-Remaining: {$premiumUsage['monthlyRemaining']}");
			if ($this->shouldResumePremium($this->userID)) {
				header("Zotero-TTS-Resume-Premium: 1");
			}
		}

		if (!empty($this->userID) && in_array($this->userID, Z_CONFIG::$TTS_DEV_USERS)) {
			header("Zotero-TTS-Dev: 1");
		}
		$lang = $_GET['lang'] ?? 'en-US';
		$isPrerelease = self::detectPrereleaseClient($_SERVER['HTTP_USER_AGENT'] ?? '');
		echo json_encode(self::getVoices($this->userID, $lang, false, $isPrerelease), JSON_PRETTY_PRINT);
	}


	public function sample() {
		$hexID = $_GET['voice'] ?? '';
		if (empty($hexID)) {
			$this->e400("'voice' not provided");
		}

		// Resolve hex ID to provider voice
		$resolved = self::resolveVoice($hexID);
		if (!$resolved) {
			$this->e400("Invalid voice '$hexID'");
		}
		$lang = $resolved['locale'] ?? 'en-US';

		$langPrefix = explode('-', $lang)[0];
		$templates = self::$sampleTexts[$langPrefix] ?? self::$sampleTexts['en'];
		$text = sprintf($templates[$resolved['tier']], $resolved['number']);

		$cacheKey = $this->computeCacheKey(
			$resolved['voiceID'], $text, null, $lang,
			$resolved['cacheVersion'], $resolved['audioFormat'],
			$resolved['speakingRate'] ?? null
		);

		// Check S3 cache
		$cached = $this->checkS3Cache($cacheKey);
		if ($cached) {
			header("Location: " . $this->getCloudFrontURL($cacheKey), true, 302);
			return;
		}

		// Cache miss -- synthesize, upload, redirect
		$options = array_merge($resolved, ['locale' => $lang]);
		try {
			$result = $resolved['class']::synthesize($resolved['voice'], $text, $options);
		}
		catch (\Exception $e) {
			$this->logProviderError($resolved['provider']);
			throw $e;
		}
		$duration = $this->getAudioDuration($result['audio']);
		$timestamps = null;
		if ($resolved['class']::SUPPORTS_WORD_TIMESTAMPS && isset($result['timestamps'])) {
			$timestamps = $resolved['class']::coalesceAlignment($result['timestamps'], $text);
		}
		$this->uploadToS3Cache($cacheKey, $result['audio'], $result['mimeType'], $duration, $timestamps);

		header("Location: " . $this->getCloudFrontURL($cacheKey), true, 302);
	}


	public function speak() {
		$this->allowMethods(['GET', 'POST']);

		// Arena mode (GET only) -- disabled if ArenaConfig.inc.php is absent
		if ($_GET['arena'] ?? null) {
			$arenaConfig = self::getArenaConfig();
			if (!$arenaConfig || $_GET['arena'] !== $arenaConfig['token']) {
				$this->e403();
			}
			$this->speakArena($arenaConfig['sampleTexts']);
			return;
		}

		// For POST, read params from JSON body; for GET, use query string
		if ($this->method == 'POST') {
			$params = json_decode($this->body, true) ?? [];
		}
		else {
			$params = $_GET;
		}

		// Test mode -- bypasses quota enforcement
		if ($params['test'] ?? null) {
			$testKey = self::getTestKey();
			if (!$testKey || $params['test'] !== $testKey) {
				$this->e403();
			}
			$this->testMode = true;
		}

		if (empty($this->userID)) {
			$this->e400("API key not provided");
		}

		$this->liveRateLimit = $this->getLiveRateLimit($params);

		$client = self::detectClientPlatform($_SERVER['HTTP_USER_AGENT'] ?? '');

		$hexID = $params['voice'] ?? '';
		$text = $params['text'] ?? '';
		$prompt = $params['prompt'] ?? null;
		$timestampsRequested = !empty($params['timestamps']);

		if (empty($hexID)) {
			$this->e400("'voice' not provided");
		}
		if (empty($text)) {
			$this->e400("'text' not provided");
		}
		if (strlen($text) > 5000) {
			$this->e400("'text' must not exceed 5000 bytes");
		}

		$text = self::normalizeText($text);

		// Resolve hex ID to provider voice
		$resolved = self::resolveVoice($hexID);
		if (!$resolved) {
			$this->e400("Invalid voice '$hexID'");
		}
		$lang = $resolved['locale'] ?? 'en-US';
		$tier = $resolved['tier'];
		$creditRate = $resolved['creditsPerMinute'];

		$providerSupportsTimestamps = (bool) $resolved['class']::SUPPORTS_WORD_TIMESTAMPS;
		// Only emit a 'timestamps' key in the JSON response when the provider
		// can produce alignment. Other providers just get audioURL.
		$emitTimestampsKey = $timestampsRequested && $providerSupportsTimestamps;

		// Provider-specific text adjustments (e.g., pronunciation fixes).
		// The provider returns the transformed text plus a segment list that
		// records each substitution, so the alignment for the transformed
		// text can later be coalesced back onto the original-text words.
		// Keep $originalText for char-offset computation in the response.
		$originalText = $text;
		$segments = null;
		if (method_exists($resolved['class'], 'fixPronunciation')) {
			$fixed = $resolved['class']::fixPronunciation($text, $lang);
			$text = $fixed['text'];
			$segments = $fixed['segments'];
		}

		$cacheKey = $this->computeCacheKey(
			$resolved['voiceID'], $text, $prompt, $lang,
			$resolved['cacheVersion'], $resolved['audioFormat'],
			$resolved['speakingRate'] ?? null
		);

		// Check S3 cache. When timestamps are requested and the provider
		// supports them, also fetch the sibling alignment object; treat a
		// missing sibling as a miss (shouldn't occur post-deploy due to the
		// CACHE_VERSION bump, but handle for safety).
		$cached = $this->checkS3Cache($cacheKey);
		$cachedTimestamps = null;
		$haveCacheHit = false;
		if ($cached) {
			if ($emitTimestampsKey) {
				$cachedTimestamps = $this->fetchTimestampsSibling($cacheKey);
				$haveCacheHit = $cachedTimestamps !== null;
			}
			else {
				$haveCacheHit = true;
			}
		}

		if ($haveCacheHit) {
			// Cache hit -- use stored duration for exact credit cost
			$duration = $cached['duration'];
			$creditCost = $duration * $creditRate / 60;

			// Quota check
			$this->checkQuota($this->userID, $tier, $creditCost, $duration);

			$this->logUsage($this->userID, $tier, $creditCost, [
				'voiceID' => $resolved['voiceID'],
				'provider' => $resolved['provider'],

				'creditsPerMinute' => $creditRate,
				'duration' => $duration,
				'lang' => $lang,
				'text' => $text,
				'cacheHit' => true,
				'client' => $client,
			]);
			$maxAge = self::AUDIO_CACHE_DAYS * 86400 - (time() - $cached['lastModified']);
			if ($maxAge > 0) {
				header("Cache-Control: private, max-age=$maxAge, immutable");
			}
			if ($timestampsRequested) {
				$this->emitTimestampsResponse($cacheKey, $cachedTimestamps, $emitTimestampsKey);
			}
			else {
				header("Location: " . $this->getCloudFrontURL($cacheKey), true, 302);
			}
			return;
		}

		// Cache miss -- pre-flight quota check (estimate ~15 chars/sec)
		$estimatedDuration = strlen($text) / 15;
		$estimatedCreditCost = $estimatedDuration * $creditRate / 60;
		$this->checkQuota($this->userID, $tier, $estimatedCreditCost, $estimatedDuration);
		$this->checkLiveRateLimit();

		// Synthesize audio
		$options = array_merge($resolved, [
			'prompt' => $prompt,
			'locale' => $lang,
		]);
		$synthesisStart = hrtime(true);
		try {
			$result = $resolved['class']::synthesize($resolved['voice'], $text, $options);
		}
		catch (\Exception $e) {
			$this->logProviderError($resolved['provider']);
			throw $e;
		}
		$synthesisMS = (hrtime(true) - $synthesisStart) / 1e6;

		// Emit synthesis latency to CloudWatch for percentile analysis
		$this->emitSynthesisLatency($resolved['provider'], $synthesisMS, mb_strlen($text));

		// If the provider returned empty audio, serve a minimal valid silent audio file
		// without caching it under the request's cache key or charging credits. Empty
		// audio is indistinguishable between a transient backend failure and genuinely
		// unspeakable input (punctuation/whitespace), so rather than classify the cause
		// we just refuse to persist the result. Caching it would pin silence to the
		// cache key for AUDIO_CACHE_DAYS; a no-store response lets the next request
		// self-heal once synthesis recovers, and an unspeakable input is simply
		// re-synthesized (cheaply) next time. When timestamps are requested, audioURL
		// must be an http(s) URL -- clients fetch it via an HTTP layer that can't
		// handle other schemes -- so it points at a silent placeholder stored at a
		// fixed S3 key. Emit an EmptyAudio CloudWatch metric so a real outage shows up
		// as a spike.
		if (empty($result['audio'])) {
			$this->emitEmptyAudioMetric($resolved['provider']);
			header("Cache-Control: no-store");
			if ($timestampsRequested) {
				header("Content-Type: application/json");
				$body = [
					'audioURL' => $this->getSilentAudioURL($result['mimeType']),
				];
				if ($emitTimestampsKey) {
					$body['timestamps'] = [];
				}
				echo json_encode($body, JSON_UNESCAPED_UNICODE);
			}
			else {
				$silentAudio = base64_decode(self::$silentAudio[$result['mimeType']] ?? self::$silentAudio['audio/mpeg']);
				header("Content-Type: " . $result['mimeType']);
				echo $silentAudio;
			}
			return;
		}

		// Parse audio duration
		$audioDuration = $this->getAudioDuration($result['audio']);
		if ($audioDuration > 0) {
			$creditCost = $audioDuration * $creditRate / 60;
		}
		else {
			$creditCost = $estimatedCreditCost;
		}

		// Convert provider alignment to the public {start,end,charStart,charEnd}
		// shape with offsets into $originalText, coalescing any substituted
		// spans (pp., ISBN, DOI, ranges) back onto their original substrings.
		$timestamps = null;
		if ($providerSupportsTimestamps && isset($result['timestamps'])) {
			$timestamps = $resolved['class']::coalesceAlignment(
				$result['timestamps'], $originalText, $segments
			);
		}

		// Upload audio + timestamps sibling. The sibling is written for every
		// supporting-provider synthesis (independent of $timestampsRequested)
		// so cache entries stay self-consistent.
		$this->uploadToS3Cache(
			$cacheKey, $result['audio'], $result['mimeType'], $audioDuration, $timestamps
		);
		$this->logUsage($this->userID, $tier, $creditCost, [
			'voiceID' => $resolved['voiceID'],
			'provider' => $resolved['provider'],

			'creditsPerMinute' => $creditRate,
			'duration' => $audioDuration,
			'lang' => $lang,
			'text' => $text,
			'cacheHit' => false,
			'synthesisMS' => $synthesisMS,
			'client' => $client,
		]);
		$this->debitLiveRateLimit($audioDuration > 0 ? $audioDuration : $estimatedDuration);

		header("Cache-Control: private, max-age=" . (self::AUDIO_CACHE_DAYS * 86400) . ", immutable");
		if ($timestampsRequested) {
			$this->emitTimestampsResponse($cacheKey, $timestamps, $emitTimestampsKey);
		}
		else {
			header("Location: " . $this->getCloudFrontURL($cacheKey), true, 302);
		}
	}


	/**
	 * Emit the JSON response shape used when the client passed `timestamps=1`.
	 * Always includes `audioURL`. Includes `timestamps` only when the provider
	 * is capable of alignment ($emitKey true) -- present even if the array is
	 * empty (so callers can distinguish "no support" from "supported but no
	 * words"); omitted entirely for providers without alignment support.
	 */
	private function emitTimestampsResponse(string $cacheKey, ?array $timestamps, bool $emitKey): void {
		header("Content-Type: application/json");
		$body = ['audioURL' => $this->getCloudFrontURL($cacheKey)];
		if ($emitKey) {
			$body['timestamps'] = $timestamps ?? [];
		}
		echo json_encode($body, JSON_UNESCAPED_UNICODE);
	}


	/**
	 * Upload the silent placeholder for the given MIME type to a fixed S3 key
	 * and return its CloudFront URL. The bucket's lifecycle rule deletes
	 * objects AUDIO_CACHE_DAYS after creation, so the placeholder has to be
	 * re-uploaded periodically to keep the URL resolving -- at most once a
	 * week, tracked in memcached.
	 */
	private function getSilentAudioURL(string $mimeType): string {
		if (!isset(self::$silentAudio[$mimeType])) {
			$mimeType = 'audio/mpeg';
		}
		$key = 'silent.' . ($mimeType === 'audio/mpeg' ? 'mp3' : 'ogg');
		$mcKey = "ttsSilentAudioUploaded_$key";
		if (!Z_Core::$MC->get($mcKey)) {
			$this->uploadToS3Cache($key, base64_decode(self::$silentAudio[$mimeType]), $mimeType, 0);
			Z_Core::$MC->set($mcKey, 1, 7 * 86400);
		}
		return $this->getCloudFrontURL($key);
	}


	/**
	 * Arena mode for speak() -- no auth, no quota, fixed sample texts.
	 */
	private function speakArena(array $sampleTexts) {
		$hexID = $_GET['voice'] ?? '';

		if (empty($hexID)) {
			$this->e400("'voice' not provided");
		}

		$resolved = self::resolveVoice($hexID);
		if (!$resolved) {
			$this->e400("Invalid voice '$hexID'");
		}
		$lang = $resolved['locale'] ?? 'en-US';

		// Look up sample texts by language prefix, falling back to English
		$langPrefix = explode('-', $lang)[0];
		$samples = $sampleTexts[$langPrefix] ?? $sampleTexts['en'];
		$sampleIndex = (int) ($_GET['sample'] ?? 0);
		$sampleIndex = max(0, min($sampleIndex, count($samples) - 1));
		$text = $samples[$sampleIndex];

		$cacheKey = $this->computeCacheKey(
			$resolved['voiceID'], $text, null, $lang,
			$resolved['cacheVersion'], $resolved['audioFormat'],
			$resolved['speakingRate'] ?? null
		);

		// Check S3 cache
		$cached = $this->checkS3Cache($cacheKey);
		if ($cached) {
			$maxAge = self::AUDIO_CACHE_DAYS * 86400 - (time() - $cached['lastModified']);
			if ($maxAge > 0) {
				header("Cache-Control: private, max-age=$maxAge, immutable");
			}
			header("Location: " . $this->getCloudFrontURL($cacheKey), true, 302);
			return;
		}

		// Synthesize, upload, redirect
		$options = array_merge($resolved, ['locale' => $lang]);
		try {
			$result = $resolved['class']::synthesize($resolved['voice'], $text, $options);
		}
		catch (\Exception $e) {
			$this->logProviderError($resolved['provider']);
			throw $e;
		}
		$audioDuration = $this->getAudioDuration($result['audio']);
		$timestamps = null;
		if ($resolved['class']::SUPPORTS_WORD_TIMESTAMPS && isset($result['timestamps'])) {
			$timestamps = $resolved['class']::coalesceAlignment($result['timestamps'], $text);
		}
		$this->uploadToS3Cache($cacheKey, $result['audio'], $result['mimeType'], $audioDuration, $timestamps);

		header("Cache-Control: private, max-age=" . (self::AUDIO_CACHE_DAYS * 86400) . ", immutable");
		header("Location: " . $this->getCloudFrontURL($cacheKey), true, 302);
	}


	public function credits() {
		$this->allowMethods(['GET']);

		if (empty($this->userID)) {
			$this->e400("API key not provided");
		}

		$standardUsage = $this->getCreditsRemaining($this->userID, 'standard');
		$premiumUsage = $this->getCreditsRemaining($this->userID, 'premium');

		$json = [
			'standardCreditsRemaining' => $standardUsage['monthlyRemaining'],
			'premiumCreditsRemaining' => $premiumUsage['monthlyRemaining'],
			// Plan type: free, personal, lab, or institutional. Users covered by an
			// institution are reported as institutional/lab even if they also have a
			// personal subscription, though their limits are the higher of the two.
			'plan' => $premiumUsage['subType'],
		];
		if ($this->shouldResumePremium($this->userID)) {
			$json['resumePremium'] = true;
		}
		
		header("Content-Type: application/json");
		echo json_encode($json);
	}
	
	
	/**
	 * Whether the reader should switch the user back to Premium voices once
	 * Premium voice time is available again
	 *
	 * True for paid plans
	 */
	private function shouldResumePremium(int $userID): bool {
		return $this->getTTSCreditLimits($userID)['subType'] !== 'free';
	}


	public function addCredits() {
		$this->allowMethods(['POST']);

		if (!$this->permissions->isSuper()) {
			$this->e403();
		}

		if (empty($this->userID)) {
			$this->e400("Zotero-User header not provided");
		}

		$json = json_decode($this->body, true);
		if (!$json || !isset($json['credits'])) {
			$this->e400("'credits' not provided");
		}

		$credits = $json['credits'];
		if (!is_int($credits) || $credits <= 0) {
			$this->e400("'credits' must be a positive integer");
		}

		$type = $json['type'] ?? null;
		if (!in_array($type, ['support', 'purchase'], true)) {
			$this->e400("'type' must be 'support' or 'purchase'");
		}

		$note = $json['note'] ?? '';
		if (!is_string($note)) {
			$this->e400("'note' must be a string");
		}

		$tableName = Z_CONFIG::$TTS_TABLE;
		$now = gmdate('c');

		$ddb = Z_Core::$AWS->createDynamoDb();

		$ddb->putItem([
			'TableName' => $tableName,
			'Item' => [
				'PK' => ['S' => "USER#$this->userID"],
				'SK' => ['S' => "BUNDLE#PREMIUM#$now"],
				'creditsRemaining' => ['N' => (string) $credits],
				'creditsOriginal' => ['N' => (string) $credits],
				'createdAt' => ['S' => $now],
			],
		]);

		// Bundles are deleted once used up, so record each one permanently, per
		// user and in a global log for monthly counts
		$record = [
			'type' => ['S' => $type],
			'credits' => ['N' => (string) $credits],
			'createdAt' => ['S' => $now],
		];
		if ($note !== '') {
			$record['note'] = ['S' => $note];
		}
		$ddb->putItem([
			'TableName' => $tableName,
			'Item' => [
				'PK' => ['S' => "USER#$this->userID"],
				'SK' => ['S' => "BUNDLE_HISTORY#PREMIUM#$now"],
			] + $record,
		]);
		$ddb->putItem([
			'TableName' => $tableName,
			'Item' => [
				'PK' => ['S' => 'BUNDLE_HISTORY'],
				'SK' => ['S' => "$now#$this->userID"],
				'userID' => ['N' => (string) $this->userID],
			] + $record,
		]);

		$premiumUsage = $this->getCreditsRemaining($this->userID, 'premium');

		header("Content-Type: application/json");
		echo json_encode([
			'creditsAdded' => $credits,
			'premiumCreditsRemaining' => $premiumUsage['monthlyRemaining'],
		]);
	}


	//
	// Provider loading and aggregation
	//

	private static function loadProviders(): void {
		if (self::$providerClasses !== null) return;
		self::$providerClasses = [];
		foreach (glob(Z_ENV_MODEL_PATH . 'tts/*.inc.php') as $file) {
			require_once($file);
			$className = 'Zotero_TTS_' . basename($file, '.inc.php');
			if (class_exists($className, false) && method_exists($className, 'getVoices')) {
				self::$providerClasses[] = $className;
			}
		}
	}


	private static function getVoices(?int $userID = null, string $lang = 'en-US',
			bool $includeArenaOnly = false, bool $isPrerelease = false): array {
		self::loadProviders();
		$isDev = $userID && in_array($userID, Z_CONFIG::$TTS_DEV_USERS);
		// Localized label templates
		$langPrefix = explode('-', $lang)[0];
		$labels = self::$voiceLabels[$lang] ?? self::$voiceLabels[$langPrefix] ?? self::$voiceLabels['en'];
		$result = [];
		foreach (self::$providerClasses as $class) {
			if ($class::PRERELEASE_ONLY && !$isPrerelease) continue;
			$classIncludeArenaOnly = $includeArenaOnly || ($isDev && $class::DEV_PREVIEW);
			$provider = $class::getVoices($userID, $classIncludeArenaOnly);
			// Skip providers with no voices available to this user
			if (!$provider['voices']) continue;
			$tier = $provider['tier'];
			// Expose the provider's cache version so the client can fold it into
			// its own cache key, letting a server-side CACHE_VERSION bump
			// invalidate client caches too. Provider-group placement only --
			// the version is uniform across a provider's voices.
			$provider['cacheVersion'] = $class::CACHE_VERSION;
			// Add labels to each voice and remove number/gender
			foreach ($provider['voices'] as $hexID => &$v) {
				$v['label'] = sprintf($labels[$tier], $v['number']);
				if ($isDev) {
					$resolved = self::resolveVoice($hexID);
					if ($resolved) {
						$v['label'] .= ' (' . $resolved['voiceID'] . ')';
					}
				}
				unset($v['number']);
				unset($v['gender']);
			}
			unset($v);
			// Remove tier from provider object -- it's already the key
			unset($provider['tier']);
			$provider['_priority'] = $class::SORT_PRIORITY;
			$result[$tier][] = $provider;
		}
		// Sort providers within each tier by creditsPerMinute, then by
		// SORT_PRIORITY
		foreach ($result as &$providers) {
			usort($providers, function ($a, $b) {
				return ($a['creditsPerMinute'] <=> $b['creditsPerMinute'])
					?: ($a['_priority'] <=> $b['_priority']);
			});
			foreach ($providers as &$p) {
				unset($p['_priority']);
			}
			unset($p);
		}
		unset($providers);
		return $result;
	}


	private static function resolveVoice(string $hexID): ?array {
		self::loadProviders();
		foreach (self::$providerClasses as $class) {
			$resolved = $class::resolveVoiceID($hexID);
			if ($resolved !== null) {
				$resolved['class'] = $class;
				return $resolved;
			}
		}
		return null;
	}


	//
	// Quota and usage
	//

	private function getMonthlyPeriodKey(): string {
		$now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
		return $now->format('Y-m'); // e.g. "2025-12"
	}


	private function getDailyPeriodKey(): string {
		$now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
		return $now->format('Y-m-d'); // e.g. "2025-12-18"
	}


	/**
	 * Get the user's monthly credit limits and the subscription type to report in usage stats
	 *
	 * A user with both institutional or lab access and a personal plan gets the higher of the
	 * two limits for each tier but is still reported as institutional or lab.
	 *
	 * @return array{standard:int, premium:int, subType:string, institutionID:?int}
	 */
	private function getTTSCreditLimits(int $userID): array {
		static $cache = [];
		if (isset($cache[$userID])) {
			return $cache[$userID];
		}

		$personalQuota = Zotero_Storage::getUserValues($userID);
		$hasPersonal = $personalQuota && $personalQuota['expiration'] >= time();

		$instQuota = Zotero_Storage::getInstitutionalUserQuota($userID);
		$hasInstitutional = !empty($instQuota);

		$limits = Z_CONFIG::$TTS_CREDIT_LIMITS;

		$institution = $hasInstitutional ? self::getInstitution($userID) : null;

		$candidates = [];
		if ($hasInstitutional) {
			$candidates[] = [
				'standard' => $limits['standard']['institutional'],
				'premium' => $limits['premium']['institutional'],
			];
			// Lab plans use the institutional limits but are counted separately
			// in usage stats
			$subType = $institution && $institution['lab'] ? 'lab' : 'institutional';
		}
		if ($hasPersonal) {
			$candidates[] = [
				'standard' => $limits['standard']['personal'],
				'premium' => self::getPersonalPremiumCreditLimit((int) $personalQuota['quota']),
			];
			if (!$hasInstitutional) {
				$subType = 'personal';
			}
		}
		if (!$candidates) {
			$candidates[] = [
				'standard' => $limits['standard']['free'],
				'premium' => $limits['premium']['free'],
			];
			$subType = 'free';
		}

		return $cache[$userID] = [
			'standard' => max(array_column($candidates, 'standard')),
			'premium' => max(array_column($candidates, 'premium')),
			'subType' => $subType,
			'institutionID' => $institution['institutionID'] ?? null,
		];
	}
	
	
	/**
	 * Get the monthly Premium credits for a personal plan with the given storage quota (in MB)
	 *
	 * Uses the $TTS_PREMIUM_CREDITS_BY_QUOTA entry with the largest quota at or below the
	 * plan's, or the default personal limit if there isn't one.
	 */
	private static function getPersonalPremiumCreditLimit(int $quota): int {
		$limit = Z_CONFIG::$TTS_CREDIT_LIMITS['premium']['personal'];
		$bestQuota = null;
		foreach (Z_CONFIG::$TTS_PREMIUM_CREDITS_BY_QUOTA as $minQuota => $credits) {
			if ($quota >= $minQuota && ($bestQuota === null || $minQuota > $bestQuota)) {
				$bestQuota = $minQuota;
				$limit = $credits;
			}
		}
		return $limit;
	}


	/**
	 * Get the institutional plan covering the user, for usage stats: a lab plan
	 * (an email list with no domain) if the user is on one, so lab usage can be
	 * counted separately, and otherwise the plan with the largest storage quota,
	 * as in Zotero_Storage::getInstitutionalUserQuota()
	 *
	 * @return array{institutionID:int, lab:bool}|null
	 */
	private static function getInstitution(int $userID): ?array {
		$dev = Z_ENV_TESTING_SITE ? "_dev" : "";
		$databaseName = "zotero_www{$dev}";
		// Domain match, from Zotero_Storage::getInstitutionalUserQuota()
		$sql = "SELECT institutionID, domain = '' AS lab, storageQuota "
			. "FROM $databaseName.users_email "
			. "JOIN $databaseName.storage_institutions "
			. "ON (domain != '' "
				. "AND SUBSTRING_INDEX(email, '@', -1) REGEXP CONCAT('^(.+\\\.)?', domain, '$')"
				. "AND (domainBlacklist = '' "
					. "OR SUBSTRING_INDEX(email, '@', -1) NOT REGEXP domainBlacklist)"
			. ") WHERE userID=? AND validated=1 "
			. "UNION ALL "
			// Email match
			. "SELECT institutionID, domain = '' AS lab, storageQuota "
			. "FROM $databaseName.users_email "
			. "JOIN $databaseName.storage_institution_email USING (email) "
			. "JOIN $databaseName.storage_institutions USING (institutionID) "
			. "WHERE userID=? AND validated=1";
		try {
			$rows = Zotero_WWW_DB_2::query($sql, [$userID, $userID]);
			Zotero_WWW_DB_2::close();
		}
		catch (Exception $e) {
			Z_Core::logError("WARNING: $e -- retrying on primary");
			$rows = Zotero_WWW_DB_1::query($sql, [$userID, $userID]);
			Zotero_WWW_DB_1::close();
		}
		$best = null;
		foreach ($rows ?: [] as $row) {
			$rank = [(bool) $row['lab'], (int) $row['storageQuota']];
			if (!$best || $rank > $best['rank']) {
				$best = [
					'institutionID' => (int) $row['institutionID'],
					'lab' => (bool) $row['lab'],
					'rank' => $rank,
				];
			}
		}
		if (!$best) {
			return null;
		}
		unset($best['rank']);
		return $best;
	}


	/**
	 * @return array{monthlyUsed:int, monthlyRemaining:int, limit:int, subType:string}
	 */
	private function getCreditsRemaining(int $userID, string $tier): array {
		$tableName = Z_CONFIG::$TTS_TABLE;
		$monthlyKey = $this->getMonthlyPeriodKey();
		$feature = $tier === 'standard' ? 'STANDARD' : 'PREMIUM';

		$ddb = Z_Core::$AWS->createDynamoDb();

		$result = $ddb->getItem([
			'TableName' => $tableName,
			'Key' => [
				'PK' => ['S' => "USER#$userID"],
				'SK' => ['S' => "COUNTER#{$feature}#{$monthlyKey}"],
			],
			'ConsistentRead' => true,
		]);

		$monthlyUsed = isset($result['Item']['creditsUsed']['N'])
			? (float) $result['Item']['creditsUsed']['N']
			: 0;

		$limits = $this->getTTSCreditLimits($userID);
		$subscriptionRemaining = (int) floor(max($limits[$tier] - $monthlyUsed, 0));

		// For premium tier, also include bundle credits
		$bundleCredits = 0;
		if ($tier === 'premium') {
			$bundleCredits = $this->getBundleCredits($ddb, $userID);
		}

		return [
			'monthlyUsed' => $monthlyUsed,
			'monthlyRemaining' => $subscriptionRemaining + $bundleCredits,
			'limit' => $limits[$tier],
			'subType' => $limits['subType'],
		];
	}


	/**
	 * Query all active bundles for a user and return total remaining credits.
	 */
	private function getBundleCredits(DynamoDbClient $ddb, int $userID): int {
		$tableName = Z_CONFIG::$TTS_TABLE;

		$result = $ddb->query([
			'TableName' => $tableName,
			'KeyConditionExpression' => 'PK = :pk AND begins_with(SK, :skPrefix)',
			'ExpressionAttributeValues' => [
				':pk' => ['S' => "USER#$userID"],
				':skPrefix' => ['S' => 'BUNDLE#PREMIUM#'],
			],
			'ConsistentRead' => true,
		]);

		$total = 0;
		foreach ($result['Items'] as $item) {
			$total += (int) $item['creditsRemaining']['N'];
		}
		return $total;
	}


	/**
	 * Deduct credits from the oldest bundles (FIFO).
	 */
	private function deductFromBundles(DynamoDbClient $ddb, int $userID, float $toDeduct): void {
		$tableName = Z_CONFIG::$TTS_TABLE;

		// Get all bundles sorted by SK (oldest first -- default DynamoDB sort)
		$result = $ddb->query([
			'TableName' => $tableName,
			'KeyConditionExpression' => 'PK = :pk AND begins_with(SK, :skPrefix)',
			'ExpressionAttributeValues' => [
				':pk' => ['S' => "USER#$userID"],
				':skPrefix' => ['S' => 'BUNDLE#PREMIUM#'],
			],
			'ConsistentRead' => true,
		]);

		$remaining = $toDeduct;
		foreach ($result['Items'] as $item) {
			if ($remaining <= 0) break;

			$sk = $item['SK']['S'];
			$bundleRemaining = (int) $item['creditsRemaining']['N'];
			$deductFromThis = min($remaining, $bundleRemaining);

			if ($deductFromThis >= $bundleRemaining) {
				// Bundle will be fully depleted -- delete it
				$ddb->deleteItem([
					'TableName' => $tableName,
					'Key' => [
						'PK' => ['S' => "USER#$userID"],
						'SK' => ['S' => $sk],
					],
				]);
			}
			else {
				// Deduct partial amount with conditional update
				try {
					$ddb->updateItem([
						'TableName' => $tableName,
						'Key' => [
							'PK' => ['S' => "USER#$userID"],
							'SK' => ['S' => $sk],
						],
						'UpdateExpression' => 'ADD creditsRemaining :neg',
						'ConditionExpression' => 'creditsRemaining >= :cost',
						'ExpressionAttributeValues' => [
							':neg' => ['N' => (string) -$deductFromThis],
							':cost' => ['N' => (string) $deductFromThis],
						],
					]);
				}
				catch (\Aws\DynamoDb\Exception\DynamoDbException $e) {
					if ($e->getAwsErrorCode() === 'ConditionalCheckFailedException') {
						// Bundle was depleted concurrently -- delete and continue
						$ddb->deleteItem([
							'TableName' => $tableName,
							'Key' => [
								'PK' => ['S' => "USER#$userID"],
								'SK' => ['S' => $sk],
							],
						]);
					}
					else {
						throw $e;
					}
				}
			}

			$remaining -= $deductFromThis;
		}
	}


	private function getDailyMinutesRemaining(int $userID): int {
		$tableName = Z_CONFIG::$TTS_TABLE;
		$dailyKey = $this->getDailyPeriodKey();

		$ddb = Z_Core::$AWS->createDynamoDb();

		$result = $ddb->getItem([
			'TableName' => $tableName,
			'Key' => [
				'PK' => ['S' => "USER#$userID"],
				'SK' => ['S' => "COUNTER#DAILY#$dailyKey"],
			],
			'ConsistentRead' => true,
		]);

		$minutesUsed = isset($result['Item']['minutesUsed']['N'])
			? (int) $result['Item']['minutesUsed']['N']
			: 0;

		return max(Z_CONFIG::$TTS_DAILY_LIMIT_MINUTES - $minutesUsed, 0);
	}


	/**
	 * Get the per-user bucket that caps synthesis throughput, in seconds of
	 * audio, for live listening
	 *
	 * Test requests skip the bucket unless they pass 'rateLimit' with
	 * 'bucket', 'capacity', and 'replenishRate', which selects an isolated,
	 * always-enforced bucket for testing.
	 */
	private function getLiveRateLimit(array $params): ?array {
		if ($this->testMode) {
			$rateLimit = $params['rateLimit'] ?? null;
			if ($rateLimit === null) {
				return null;
			}
			if (!is_array($rateLimit)
					|| !preg_match('/^[A-Za-z0-9]{1,32}$/', $rateLimit['bucket'] ?? '')
					|| !is_numeric($rateLimit['capacity'] ?? null)
					|| !is_numeric($rateLimit['replenishRate'] ?? null)
					|| $rateLimit['replenishRate'] <= 0) {
				$this->e400("Invalid 'rateLimit'");
			}
			return [
				'logOnly' => false,
				'bucket' => 'tts-live-test-' . $this->userID . '-' . $rateLimit['bucket'],
				'replenishRate' => (float) $rateLimit['replenishRate'],
				'capacity' => (float) $rateLimit['capacity'],
			];
		}
		return $this->buildRateLimit(
			'tts_live', 'tts-live-' . $this->userID, $this->isRateLimitEnforced()
		);
	}


	/**
	 * Reject a cache miss with a 429 if the live bucket has less than one
	 * second of audio left
	 *
	 * Allows the request if the limiter is unavailable.
	 */
	private function checkLiveRateLimit(): void {
		$limit = $this->liveRateLimit;
		if (!$limit) {
			return;
		}
		try {
			if (!Z_RequestLimiter::init()) return;
		}
		catch (Exception $e) {
			Z_Core::logError("Warning: " . $e->getMessage());
			return;
		}
		$balance = Z_RequestLimiter::getBucketBalance($limit);
		if ($balance === null || $balance >= 1) {
			return;
		}
		$retryAfter = max(1, (int) ceil((1 - $balance) / $limit['replenishRate']));
		StatsD::increment('api.request.limit.tts_live.rejected', 1);
		Z_Core::logError(($limit['logOnly'] ? '(WARN) ' : '')
			. 'TTS live rate limit exceeded for ' . $limit['bucket']
			. ' (balance ' . round($balance) . ', retry after ' . $retryAfter . 's)'
			. ' (' . ($_SERVER['HTTP_USER_AGENT'] ?? '') . ')');
		if (!$limit['logOnly']) {
			header('Retry-After: ' . $retryAfter);
			$this->e429('TTS rate limit exceeded');
		}
	}


	private function debitLiveRateLimit(float $duration): void {
		if (!$this->liveRateLimit || !Z_RequestLimiter::isInitialized()) {
			return;
		}
		Z_RequestLimiter::debitBucket($this->liveRateLimit, $duration);
	}


	private function checkQuota(int $userID, string $tier, float $estimatedCreditCost, float $estimatedDuration): void {
		$usage = $this->getCreditsRemaining($userID, $tier);
		if ($estimatedCreditCost > $usage['monthlyRemaining'] && !$this->testMode) {
			$this->logFirstCapHit($userID, $tier, $usage);
			$this->e402("quota_exceeded");
		}
		$estimatedMinutes = (int) ceil($estimatedDuration / 60);
		$dailyMinutes = $this->getDailyMinutesRemaining($userID);
		if ($estimatedMinutes > $dailyMinutes && !$this->testMode) {
			$this->logDailyLimitHit($userID, $tier, $usage['subType']);
			$this->e402("daily_limit_exceeded");
		}
	}


	/**
	 * Count unique users per day who hit the daily minutes limit, to see whether
	 * the safety valve ever affects real usage
	 */
	private function logDailyLimitHit(int $userID, string $tier, string $subType): void {
		$tableName = Z_CONFIG::$TTS_TABLE;
		$dailyKey = $this->getDailyPeriodKey();
		$client = self::detectClientPlatform($_SERVER['HTTP_USER_AGENT'] ?? '');
		try {
			$ddb = Z_Core::$AWS->createDynamoDb();
			$ddb->putItem([
				'TableName' => $tableName,
				'Item' => [
					'PK' => ['S' => 'DAILY_LIMIT_HIT'],
					'SK' => ['S' => "$dailyKey#$userID"],
					'timestamp' => ['S' => gmdate('c')],
					'tier' => ['S' => $tier],
					'subType' => ['S' => $subType],
					'client' => ['S' => $client],
					'expiresAt' => self::expiresAt(self::USER_DATA_RETENTION_DAYS),
				],
				'ConditionExpression' => 'attribute_not_exists(PK)',
			]);
			// $client is from a fixed set (desktop/ios/android/other), so the
			// attribute name is safe to interpolate
			$ddb->updateItem([
				'TableName' => $tableName,
				'Key' => [
					'PK' => ['S' => 'DAILY_STATS'],
					'SK' => ['S' => $dailyKey],
				],
				'UpdateExpression' => 'ADD dailyLimitUsers :one, client' . ucfirst($client) . 'DailyLimitUsers :one',
				'ExpressionAttributeValues' => [
					':one' => ['N' => '1'],
				],
			]);
		}
		catch (\Aws\DynamoDb\Exception\DynamoDbException $e) {
			if ($e->getAwsErrorCode() !== 'ConditionalCheckFailedException') {
				Z_Core::logError("WARNING: Failed to log TTS daily limit hit: $e");
			}
		}
	}


	/**
	 * Record the first time each month a user hits the monthly cap for a
	 * tier/subscription type, for measuring cap-to-subscription conversion. Later
	 * hits in the same month are no-ops.
	 */
	private function logFirstCapHit(int $userID, string $tier, array $usage): void {
		$tableName = Z_CONFIG::$TTS_TABLE;
		$subType = $usage['subType'];
		$now = gmdate('c');
		try {
			$ddb = Z_Core::$AWS->createDynamoDb();
			$ddb->putItem([
				'TableName' => $tableName,
				'Item' => [
					'PK' => ['S' => 'CAP_HIT'],
					'SK' => ['S' => "{$this->getMonthlyPeriodKey()}#$tier#$subType#$userID"],
					'firstHitAt' => ['S' => $now],
					'limit' => ['N' => (string) $usage['limit']],
					'client' => ['S' => self::detectClientPlatform($_SERVER['HTTP_USER_AGENT'] ?? '')],
					'expiresAt' => self::expiresAt(self::USER_DATA_RETENTION_DAYS),
				],
				'ConditionExpression' => 'attribute_not_exists(PK)',
			]);
			$ddb->updateItem([
				'TableName' => $tableName,
				'Key' => [
					'PK' => ['S' => 'DAILY_STATS'],
					'SK' => ['S' => $this->getDailyPeriodKey()],
				],
				'UpdateExpression' => 'ADD #hits :one',
				'ExpressionAttributeNames' => [
					'#hits' => "capFirstHits#$tier#$subType",
				],
				'ExpressionAttributeValues' => [
					':one' => ['N' => '1'],
				],
			]);
		}
		catch (\Aws\DynamoDb\Exception\DynamoDbException $e) {
			if ($e->getAwsErrorCode() !== 'ConditionalCheckFailedException') {
				Z_Core::logError("WARNING: Failed to log TTS cap hit: $e");
			}
		}
	}


	private function emitSynthesisLatency(string $provider, float $latencyMS, int $textLength): void {
		try {
			$metricData = [
				[
					'MetricName' => 'SynthesisLatency',
					'Value' => $latencyMS,
					'Unit' => 'Milliseconds',
					'Dimensions' => [
						[
							'Name' => 'Provider',
							'Value' => $provider,
						],
					],
				],
			];
			if ($textLength > 0) {
				$metricData[] = [
					'MetricName' => 'SynthesisLatencyPerChar',
					'Value' => $latencyMS / $textLength,
					'Unit' => 'Milliseconds',
					'Dimensions' => [
						[
							'Name' => 'Provider',
							'Value' => $provider,
						],
					],
				];
			}
			$cw = Z_Core::$AWS->createCloudWatch();
			$cw->putMetricData([
				'Namespace' => 'Zotero/TTS',
				'MetricData' => $metricData,
			]);
		}
		catch (\Exception $e) {
			error_log("Failed to emit TTS CloudWatch metric: " . $e->getMessage());
		}
	}


	private function emitEmptyAudioMetric(string $provider): void {
		try {
			$cw = Z_Core::$AWS->createCloudWatch();
			$cw->putMetricData([
				'Namespace' => 'Zotero/TTS',
				'MetricData' => [
					[
						'MetricName' => 'EmptyAudio',
						'Value' => 1,
						'Unit' => 'Count',
						'Dimensions' => [
							[
								'Name' => 'Provider',
								'Value' => $provider,
							],
						],
					],
				],
			]);
		}
		catch (\Exception $e) {
			error_log("Failed to emit TTS EmptyAudio metric: " . $e->getMessage());
		}
	}


	private function logProviderError(string $provider): void {
		if (!$provider) return;
		try {
			$ddb = Z_Core::$AWS->createDynamoDb();
			$dailyKey = $this->getDailyPeriodKey();
			$ddb->updateItem([
				'TableName' => Z_CONFIG::$TTS_TABLE,
				'Key' => [
					'PK' => ['S' => 'DAILY_STATS'],
					'SK' => ['S' => $dailyKey],
				],
				'UpdateExpression' => 'ADD #err :one',
				'ExpressionAttributeNames' => [
					'#err' => "{$provider}Errors",
				],
				'ExpressionAttributeValues' => [
					':one' => ['N' => '1'],
				],
			]);
		}
		catch (\Exception $e) {
			// Don't let stats logging prevent the original error from propagating
			error_log("Failed to log TTS provider error: " . $e->getMessage());
		}
	}


	/**
	 * Detect the client platform from the User-Agent for usage stats
	 *
	 *   - iOS:     "Zotero/2.x (org.zotero.ios.Zotero; build:N; iOS <ver>) Alamofire/..."
	 *   - Android: "Zotero/1.0.0[-build] (Android <api>)"
	 *   - Desktop: "Mozilla/5.0 (<OS>...) ... Zotero/<ver>" (OS = Macintosh/Windows/X11)
	 *
	 * Anything else (bots, mobile browsers, curl) is 'other'.
	 *
	 * Returns one of: 'desktop', 'ios', 'android', 'other'
	 */
	private static function detectClientPlatform(string $ua): string {
		if ($ua === '') {
			return 'other';
		}
		if (strpos($ua, 'org.zotero.ios') !== false) {
			return 'ios';
		}
		if (strpos($ua, 'Zotero/') !== false && preg_match('/\bAndroid\b/', $ua)) {
			return 'android';
		}
		if (strpos($ua, 'Zotero/') !== false
				&& (strpos($ua, 'Macintosh') !== false
					|| strpos($ua, 'Windows') !== false
					|| strpos($ua, 'X11') !== false)) {
			return 'desktop';
		}
		return 'other';
	}


	/**
	 * Detect a desktop client on the beta or source channel from the User-Agent
	 *
	 * The version follows "Zotero/" and carries the same markers the client tests for in
	 * Zotero.isBetaBuild/isSourceBuild: "-beta" for beta builds
	 * ("Zotero/7.1.0-beta.12+a1b2c3d") and ".SOURCE" for source builds
	 * ("Zotero/10.0.2.SOURCE"). iOS and Android builds carry no channel marker.
	 */
	private static function detectPrereleaseClient(string $ua): bool {
		if (!preg_match('#\bZotero/(\S+)#', $ua, $matches)) {
			return false;
		}
		$version = $matches[1];
		return stripos($version, '-beta') !== false || stripos($version, '.SOURCE') !== false;
	}


	/**
	 * DynamoDB TTL value for an item that should expire after the given number
	 * of days
	 */
	private static function expiresAt(int $days): array {
		return ['N' => (string) (time() + $days * 86400)];
	}


	private function logUsage(int $userID, string $tier, float $creditCost, array $meta = []): void {
		$creditCost = round($creditCost, 4);
		$tableName = Z_CONFIG::$TTS_TABLE;
		$monthlyKey = $this->getMonthlyPeriodKey();
		$dailyKey = $this->getDailyPeriodKey();
		$feature = $tier === 'standard' ? 'STANDARD' : 'PREMIUM';
		$now = gmdate('c');
		$durationMinutes = isset($meta['duration']) ? round($meta['duration'] / 60, 4) : 0;

		$ddb = Z_Core::$AWS->createDynamoDb();

		// Create event log entry
		$eventTime = (new DateTime('now', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.uP');
		$item = [
			'PK' => ['S' => "USER#$userID"],
			'SK' => ['S' => "EVENT#$eventTime"],
			'timestamp' => ['S' => $now],
			'creditCost' => ['N' => (string) $creditCost],
			'tier' => ['S' => $tier],
			'expiresAt' => self::expiresAt(self::USER_DATA_RETENTION_DAYS),
		];
		if (!empty($meta['voiceID'])) {
			$item['voiceID'] = ['S' => $meta['voiceID']];
		}
		if (!empty($meta['provider'])) {
			$item['provider'] = ['S' => $meta['provider']];
		}
		if (isset($meta['creditsPerMinute'])) {
			$item['creditsPerMinute'] = ['N' => (string) $meta['creditsPerMinute']];
		}
		if (isset($meta['duration'])) {
			$item['duration'] = ['N' => (string) round($meta['duration'], 2)];
		}
		if (!empty($meta['lang'])) {
			$item['lang'] = ['S' => $meta['lang']];
		}
		if (isset($meta['cacheHit'])) {
			$item['cacheHit'] = ['BOOL' => $meta['cacheHit']];
		}
		if (!empty($meta['synthesisMS'])) {
			$item['synthesisMS'] = ['N' => (string) round($meta['synthesisMS'])];
		}
		if (!empty($meta['client'])) {
			$item['client'] = ['S' => $meta['client']];
		}
		$ddb->putItem([
			'TableName' => $tableName,
			'Item' => $item,
		]);

		// Update monthly credit counter
		$counterResult = $ddb->updateItem([
			'TableName' => $tableName,
			'Key' => [
				'PK' => ['S' => "USER#$userID"],
				'SK' => ['S' => "COUNTER#{$feature}#{$monthlyKey}"],
			],
			'UpdateExpression' => 'SET updatedAt = :now, expiresAt = :exp ADD creditsUsed :creditCost, requests :one',
			'ExpressionAttributeValues' => [
				':now' => ['S' => $now],
				':exp' => self::expiresAt(self::USER_DATA_RETENTION_DAYS),
				':creditCost' => ['N' => (string) $creditCost],
				':one' => ['N' => '1'],
			],
			'ReturnValues' => 'ALL_NEW',
		]);

		// For premium tier, deduct from bundles if subscription credits exhausted
		if ($tier === 'premium') {
			$newMonthlyUsed = (float) $counterResult['Attributes']['creditsUsed']['N'];
			$limits = $this->getTTSCreditLimits($userID);
			$subscriptionLimit = $limits['premium'];
			$overage = $newMonthlyUsed - $subscriptionLimit;
			if ($overage > 0) {
				$toDeduct = min($creditCost, $overage);
				$this->deductFromBundles($ddb, $userID, $toDeduct);
			}
		}

		// Update daily minutes counter (across all tiers)
		$ddb->updateItem([
			'TableName' => $tableName,
			'Key' => [
				'PK' => ['S' => "USER#$userID"],
				'SK' => ['S' => "COUNTER#DAILY#$dailyKey"],
			],
			'UpdateExpression' => 'SET updatedAt = :now, expiresAt = :exp ADD minutesUsed :minutes, requests :one',
			'ExpressionAttributeValues' => [
				':now' => ['S' => $now],
				':exp' => self::expiresAt(self::USER_DATA_RETENTION_DAYS),
				':minutes' => ['N' => (string) $durationMinutes],
				':one' => ['N' => '1'],
			],
		]);

		//
		// Aggregate stats -- skip for dev users so internal testing doesn't skew metrics
		//
		if (in_array($userID, Z_CONFIG::$TTS_DEV_USERS)) {
			return;
		}

		$voiceID = $meta['voiceID'] ?? '';
		$lang = $meta['lang'] ?? '';
		$provider = $meta['provider'] ?? '';
		$durationSeconds = isset($meta['duration']) ? round($meta['duration'], 2) : 0;
		$cacheHit = !empty($meta['cacheHit']);

		// Daily unique users per voice -- stored as fields on DAILY_STATS
		if ($voiceID && $lang) {
			try {
				$ddb->putItem([
					'TableName' => $tableName,
					'Item' => [
						'PK' => ['S' => 'VOICE_DAILY_FIRST'],
						'SK' => ['S' => "$dailyKey#$lang#$voiceID#$userID"],
						'expiresAt' => self::expiresAt(self::MARKER_RETENTION_DAYS),
					],
					'ConditionExpression' => 'attribute_not_exists(PK)',
				]);
				$ddb->updateItem([
					'TableName' => $tableName,
					'Key' => [
						'PK' => ['S' => 'DAILY_STATS'],
						'SK' => ['S' => $dailyKey],
					],
					'UpdateExpression' => 'ADD #vu :one',
					'ExpressionAttributeNames' => [
						'#vu' => "vu#$lang#$voiceID",
					],
					'ExpressionAttributeValues' => [
						':one' => ['N' => '1'],
					],
				]);
			}
			catch (\Aws\DynamoDb\Exception\DynamoDbException $e) {
				if ($e->getAwsErrorCode() !== 'ConditionalCheckFailedException') {
					throw $e;
				}
			}
		}

		// Per-locale monthly stats
		if ($lang) {
			$localeUpdateExpr = 'SET updatedAt = :now'
				. ' ADD requests :one, totalDurationSeconds :dur';
			if ($provider) {
				$localeUpdateExpr .= ", {$provider}Requests :one, {$provider}DurationSeconds :dur";
			}
			$ddb->updateItem([
				'TableName' => $tableName,
				'Key' => [
					'PK' => ['S' => 'LOCALE_STATS'],
					'SK' => ['S' => "$monthlyKey#$lang"],
				],
				'UpdateExpression' => $localeUpdateExpr,
				'ExpressionAttributeValues' => [
					':now' => ['S' => $now],
					':one' => ['N' => '1'],
					':dur' => ['N' => (string) $durationSeconds],
				],
			]);
		}

		// Global daily stats
		$synthesisMS = isset($meta['synthesisMS']) ? round($meta['synthesisMS']) : 0;
		$dailyUpdateExpr = 'SET updatedAt = :now'
			. " ADD requests :one, totalDurationSeconds :dur";
		$dailyValues = [
			':now' => ['S' => $now],
			':one' => ['N' => '1'],
			':dur' => ['N' => (string) $durationSeconds],
		];
		// Per-platform audio duration (seconds). $client is from a fixed set
		// (desktop/ios/android/other), so the attribute name is safe to interpolate.
		$client = $meta['client'] ?? '';
		if ($client) {
			$dailyUpdateExpr .= ", client" . ucfirst($client) . "DurationSeconds :dur";
		}
		// Per-plan audio duration (seconds), total and premium. Plan types are from
		// a fixed set (free/personal/lab/institutional), so the attribute names are
		// safe to interpolate.
		$plan = ucfirst($this->getTTSCreditLimits($userID)['subType']);
		$dailyUpdateExpr .= ", plan{$plan}DurationSeconds :dur";
		if ($tier === 'premium') {
			$dailyUpdateExpr .= ", plan{$plan}PremiumDurationSeconds :dur";
		}
		if ($provider) {
			$dailyUpdateExpr .= ", {$provider}Requests :one, {$provider}DurationSeconds :dur";
			if (!$cacheHit && $synthesisMS > 0) {
				$dailyUpdateExpr .= ", {$provider}SynthesisMS :ms, {$provider}SynthesisCalls :one";
				$dailyValues[':ms'] = ['N' => (string) $synthesisMS];
				// Characters sent to the provider, which is what most providers bill by
				if (!empty($meta['text'])) {
					$dailyUpdateExpr .= ", {$provider}SynthesisChars :chars";
					$dailyValues[':chars'] = ['N' => (string) mb_strlen($meta['text'])];
				}
			}
		}
		$ddb->updateItem([
			'TableName' => $tableName,
			'Key' => [
				'PK' => ['S' => 'DAILY_STATS'],
				'SK' => ['S' => $dailyKey],
			],
			'UpdateExpression' => $dailyUpdateExpr,
			'ExpressionAttributeValues' => $dailyValues,
		]);

		// Daily unique users
		try {
			$ddb->putItem([
				'TableName' => $tableName,
				'Item' => [
					'PK' => ['S' => 'DAILY_FIRST'],
					'SK' => ['S' => "$dailyKey#$userID"],
					'expiresAt' => self::expiresAt(self::MARKER_RETENTION_DAYS),
				],
				'ConditionExpression' => 'attribute_not_exists(PK)',
			]);
			// New user for today -- increment unique user counts, overall and for
			// the user's plan
			$ddb->updateItem([
				'TableName' => $tableName,
				'Key' => [
					'PK' => ['S' => 'DAILY_STATS'],
					'SK' => ['S' => $dailyKey],
				],
				'UpdateExpression' => "ADD uniqueUsers :one, plan{$plan}Users :one",
				'ExpressionAttributeValues' => [
					':one' => ['N' => '1'],
				],
			]);
		}
		catch (\Aws\DynamoDb\Exception\DynamoDbException $e) {
			if ($e->getAwsErrorCode() !== 'ConditionalCheckFailedException') {
				throw $e;
			}
		}

		// Per-user monthly usage by provider (for setting credit limits), with the
		// user's plan and institution for usage by plan type and per institution
		if ($provider) {
			$limits = $this->getTTSCreditLimits($userID);
			$monthlyValues = [
				':now' => ['S' => $now],
				':one' => ['N' => '1'],
				':dur' => ['N' => (string) $durationSeconds],
				':subType' => ['S' => $limits['subType']],
				':exp' => self::expiresAt(self::USER_DATA_RETENTION_DAYS),
			];
			// 'subType' is a DynamoDB reserved word
			$monthlySet = 'SET updatedAt = :now, #subType = :subType, expiresAt = :exp';
			if ($limits['institutionID']) {
				$monthlySet .= ', institutionID = :inst';
				$monthlyValues[':inst'] = ['N' => (string) $limits['institutionID']];
			}
			$ddb->updateItem([
				'TableName' => $tableName,
				'Key' => [
					'PK' => ['S' => 'MONTHLY_USERS'],
					'SK' => ['S' => "$monthlyKey#$userID"],
				],
				'UpdateExpression' => $monthlySet
					. " ADD {$provider}Requests :one, {$provider}DurationSeconds :dur",
				'ExpressionAttributeNames' => ['#subType' => 'subType'],
				'ExpressionAttributeValues' => $monthlyValues,
			]);
		}

		// Text deduplication stats (cache ceiling analysis) -- only on cache misses
		if (!$cacheHit && $lang && $provider && !empty($meta['text'])) {
			$textHash = hash('sha256', json_encode([
				'text' => $meta['text'],
				'lang' => $lang,
			], JSON_UNESCAPED_UNICODE));
			try {
				$ddb->putItem([
					'TableName' => $tableName,
					'Item' => [
						'PK' => ['S' => 'TEXT_SEEN'],
						'SK' => ['S' => "$monthlyKey#$lang#$provider#$textHash"],
						'expiresAt' => self::expiresAt(self::MARKER_RETENTION_DAYS),
					],
					'ConditionExpression' => 'attribute_not_exists(PK)',
				]);
			}
			catch (\Aws\DynamoDb\Exception\DynamoDbException $e) {
				if ($e->getAwsErrorCode() === 'ConditionalCheckFailedException') {
					// Text already synthesized for a different voice -- track as duplicate
					$ddb->updateItem([
						'TableName' => $tableName,
						'Key' => [
							'PK' => ['S' => 'DAILY_STATS'],
							'SK' => ['S' => $dailyKey],
						],
						'UpdateExpression' => 'ADD #dup :one, #dupDur :dur',
						'ExpressionAttributeNames' => [
							'#dup' => "{$provider}DuplicateSyntheses",
							'#dupDur' => "{$provider}DuplicateDurationSeconds",
						],
						'ExpressionAttributeValues' => [
							':one' => ['N' => '1'],
							':dur' => ['N' => (string) $durationSeconds],
						],
					]);
				}
				else {
					throw $e;
				}
			}
		}
	}


	//
	// Cache
	//

	/**
	 * Compute a cache key for the given synthesis parameters.
	 * Returns "{hash}.{ext}" where ext is based on the provider's output format.
	 */
	/**
	 * Normalize text before cache-key computation and synthesis so that
	 * equivalent inputs share the same cache entry.
	 */
	private static function normalizeText(string $text): string {
		// Unicode NFC normalization
		if (class_exists('Normalizer')) {
			$text = \Normalizer::normalize($text, \Normalizer::FORM_C);
		}
		// Normalize line endings to \n
		$text = str_replace("\r\n", "\n", $text);
		$text = str_replace("\r", "\n", $text);
		// Collapse runs of whitespace (excluding newlines) to a single space
		$text = preg_replace('/[^\S\n]+/', ' ', $text);
		// Collapse runs of blank lines to a single newline
		$text = preg_replace('/\n{3,}/', "\n\n", $text);
		// Trim leading/trailing whitespace
		$text = trim($text);
		return $text;
	}


	private function computeCacheKey(
		string $voiceID, string $text, ?string $prompt, string $lang,
		int $cacheVersion, string $audioFormat, ?float $speakingRate = null
	): string {
		$fields = [
			'v' => $cacheVersion,
			'voice' => $voiceID,
			'text' => $text,
			'prompt' => $prompt,
			'lang' => $lang,
		];
		// Only voices with a speaking rate get the extra field, so other keys
		// stay unchanged
		if ($speakingRate !== null) {
			$fields['rate'] = $speakingRate;
		}
		$canonical = json_encode($fields, JSON_UNESCAPED_UNICODE);
		$hash = hash('sha256', $canonical);

		$ext = $audioFormat === 'mp3' ? 'mp3' : 'ogg';

		return "$hash.$ext";
	}


	/**
	 * Check S3 for a cached audio file.
	 * Returns ['duration' => float, 'lastModified' => int] on hit, null on miss.
	 */
	private function checkS3Cache(string $key): ?array {
		$s3Client = Z_Core::$AWS->createS3();
		try {
			$result = $s3Client->headObject([
				'Bucket' => Z_CONFIG::$S3_BUCKET_TTS,
				'Key' => $key,
			]);
			$duration = (float) ($result['Metadata']['duration'] ?? 0);
			$lastModified = $result['LastModified']->getTimestamp();
			return ['duration' => $duration, 'lastModified' => $lastModified];
		}
		catch (\Aws\S3\Exception\S3Exception $e) {
			if ($e->getAwsErrorCode() == 'NoSuchKey' || $e->getAwsErrorCode() == 'NotFound') {
				return null;
			}
			throw $e;
		}
	}


	/**
	 * Upload synthesized audio to S3 with duration metadata. If $timestamps
	 * is non-null, also write a sibling JSON object at <key>.timestamps.json
	 * so that subsequent /speak?timestamps=1 requests get a clean cache hit.
	 */
	private function uploadToS3Cache(
		string $key, string $audioData, string $mimeType, float $duration, ?array $timestamps = null
	): void {
		$s3Client = Z_Core::$AWS->createS3();
		$s3Client->putObject([
			'Bucket' => Z_CONFIG::$S3_BUCKET_TTS,
			'Key' => $key,
			'Body' => $audioData,
			'ContentType' => $mimeType,
			'Metadata' => [
				'duration' => (string) $duration,
			],
		]);
		if ($timestamps !== null) {
			$s3Client->putObject([
				'Bucket' => Z_CONFIG::$S3_BUCKET_TTS,
				'Key' => $key . '.timestamps.json',
				'Body' => json_encode($timestamps, JSON_UNESCAPED_UNICODE),
				'ContentType' => 'application/json',
			]);
		}
	}


	/**
	 * Fetch the alignment sibling for a cached audio key. Returns the decoded
	 * timestamps array on hit, or null if absent. We GET directly (rather than
	 * HEAD-then-GET) since the body is needed to embed in the JSON response
	 * anyway.
	 */
	private function fetchTimestampsSibling(string $audioKey): ?array {
		$s3Client = Z_Core::$AWS->createS3();
		try {
			$result = $s3Client->getObject([
				'Bucket' => Z_CONFIG::$S3_BUCKET_TTS,
				'Key' => $audioKey . '.timestamps.json',
			]);
			$body = (string) $result['Body'];
			$decoded = json_decode($body, true);
			return is_array($decoded) ? $decoded : null;
		}
		catch (\Aws\S3\Exception\S3Exception $e) {
			if ($e->getAwsErrorCode() == 'NoSuchKey' || $e->getAwsErrorCode() == 'NotFound') {
				return null;
			}
			throw $e;
		}
	}


	private function getCloudFrontURL(string $key): string {
		return 'https://' . Z_CONFIG::$TTS_AUDIO_DOMAIN . '/' . $key;
	}


	private function getAudioDuration(string $audioData): float {
		$getID3 = new \getID3();
		$tmpFile = tempnam(sys_get_temp_dir(), 'tts');
		file_put_contents($tmpFile, $audioData);
		$info = $getID3->analyze($tmpFile);
		unlink($tmpFile);
		$duration = (float) ($info['playtime_seconds'] ?? 0);
		// getID3 occasionally returns a wildly inflated playtime, which would
		// otherwise poison aggregate stats and burn the user's quota. Cap at
		// 10 minutes -- a 5000-byte input (the per-call limit) is at most ~6
		// minutes of audio at slow speech rates, so anything beyond this
		// ceiling is garbage. On overflow, fall through to the text-length
		// estimate for billing.
		if ($duration > 600) {
			error_log("getAudioDuration: implausible playtime_seconds=$duration, returning 0");
			return 0;
		}
		return $duration;
	}


	//
	// Localized sample text
	//

	// "I'm [Standard/Premium] Voice N." keyed by language prefix and tier.
	// %d is the voice number.
	private static $sampleTexts = [
		'af' => [
			'standard' => "Ek is standaardstem %d.",
			'premium' => "Ek is premiumstem %d.",
		],
		'am' => [
			'standard' => "እኔ መደበኛ ድምጽ %d ነኝ።",
			'premium' => "እኔ ፕሪሚየም ድምጽ %d ነኝ።",
		],
		'ar' => [
			'standard' => "أنا الصوت القياسي %d.",
			'premium' => "أنا الصوت المميز %d.",
		],
		'az' => [
			'standard' => "Mən standart səs %d-əm.",
			'premium' => "Mən premium səs %d-əm.",
		],
		'bg' => [
			'standard' => "Аз съм стандартен глас %d.",
			'premium' => "Аз съм премиум глас %d.",
		],
		'bn' => [
			'standard' => "আমি স্ট্যান্ডার্ড ভয়েস %d।",
			'premium' => "আমি প্রিমিয়াম ভয়েস %d।",
		],
		'bs' => [
			'standard' => "Ja sam standardni glas %d.",
			'premium' => "Ja sam premium glas %d.",
		],
		'ca' => [
			'standard' => "Sóc la veu estàndard %d.",
			'premium' => "Sóc la veu premium %d.",
		],
		'cs' => [
			'standard' => "Jsem standardní hlas číslo %d.",
			'premium' => "Jsem prémiový hlas číslo %d.",
		],
		'cy' => [
			'standard' => "Fi yw'r llais safonol %d.",
			'premium' => "Fi yw'r llais premium %d.",
		],
		'da' => [
			'standard' => "Jeg er standardstemme %d.",
			'premium' => "Jeg er premiumstemme %d.",
		],
		'de' => [
			'standard' => "Ich bin Standardstimme %d.",
			'premium' => "Ich bin Premiumstimme %d.",
		],
		'el' => [
			'standard' => "Είμαι η τυπική φωνή νούμερο %d.",
			'premium' => "Είμαι η premium φωνή νούμερο %d.",
		],
		'en' => [
			'standard' => "I'm Standard Voice %d.",
			'premium' => "I'm Premium Voice %d.",
		],
		'es' => [
			'standard' => "Soy la voz estándar %d.",
			'premium' => "Soy la voz premium %d.",
		],
		'et' => [
			'standard' => "Olen standardhääl %d.",
			'premium' => "Olen premiumhääl %d.",
		],
		'eu' => [
			'standard' => "Ahots estandarra %d naiz.",
			'premium' => "Premium ahotsa %d naiz.",
		],
		'fa' => [
			'standard' => "من صدای استاندارد شماره %d هستم.",
			'premium' => "من صدای پریمیوم شماره %d هستم.",
		],
		'fi' => [
			'standard' => "Olen standardiääni %d.",
			'premium' => "Olen premium-ääni %d.",
		],
		'fil' => [
			'standard' => "Ako ang karaniwang boses %d.",
			'premium' => "Ako ang premium na boses %d.",
		],
		'fr' => [
			'standard' => "Je suis la voix standard %d.",
			'premium' => "Je suis la voix premium %d.",
		],
		'ga' => [
			'standard' => "Is mise gnáthghuth %d.",
			'premium' => "Is mise príomhghuth %d.",
		],
		'gl' => [
			'standard' => "Son a voz estándar %d.",
			'premium' => "Son a voz premium %d.",
		],
		'gu' => [
			'standard' => "હું સ્ટાન્ડર્ડ વૉઇસ %d છું.",
			'premium' => "હું પ્રીમિયમ વૉઇસ %d છું.",
		],
		'he' => [
			'standard' => "אני קול רגיל %d.",
			'premium' => "אני קול פרימיום %d.",
		],
		'hi' => [
			'standard' => "मैं स्टैंडर्ड वॉइस %d हूँ।",
			'premium' => "मैं प्रीमियम वॉइस %d हूँ।",
		],
		'hr' => [
			'standard' => "Ja sam standardni glas %d.",
			'premium' => "Ja sam premium glas %d.",
		],
		'hu' => [
			'standard' => "Standard hang %d vagyok.",
			'premium' => "Prémium hang %d vagyok.",
		],
		'hy' => [
			'standard' => "Ես ստանդարտ ձայնն եմ՝ %d։",
			'premium' => "Ես պրեմիում ձայնն եմ՝ %d։",
		],
		'id' => [
			'standard' => "Saya suara standar nomor %d.",
			'premium' => "Saya suara premium nomor %d.",
		],
		'is' => [
			'standard' => "Ég er staðalrödd %d.",
			'premium' => "Ég er úrvalsrödd %d.",
		],
		'it' => [
			'standard' => "Sono la voce standard %d.",
			'premium' => "Sono la voce premium %d.",
		],
		'ja' => [
			'standard' => "スタンダードボイス%dです。",
			'premium' => "プレミアムボイス%dです。",
		],
		'jv' => [
			'standard' => "Aku swara standar %d.",
			'premium' => "Aku swara premium %d.",
		],
		'ka' => [
			'standard' => "მე ვარ სტანდარტული ხმა %d.",
			'premium' => "მე ვარ პრემიუმ ხმა %d.",
		],
		'kk' => [
			'standard' => "Мен стандартты дауыс %d.",
			'premium' => "Мен премиум дауыс %d.",
		],
		'km' => [
			'standard' => "ខ្ញុំជាសំឡេងស្តង់ដារ %d។",
			'premium' => "ខ្ញុំជាសំឡេងព្រីមៀម %d។",
		],
		'kn' => [
			'standard' => "ನಾನು ಸ್ಟ್ಯಾಂಡರ್ಡ್ ವಾಯ್ಸ್ %d.",
			'premium' => "ನಾನು ಪ್ರೀಮಿಯಂ ವಾಯ್ಸ್ %d.",
		],
		'ko' => [
			'standard' => "저는 스탠다드 음성 %d입니다.",
			'premium' => "저는 프리미엄 음성 %d입니다.",
		],
		'lo' => [
			'standard' => "ຂ້ອຍແມ່ນສຽງມາດຕະຖານ %d.",
			'premium' => "ຂ້ອຍແມ່ນສຽງພຣີມຽມ %d.",
		],
		'lt' => [
			'standard' => "Aš esu standartinis balsas %d.",
			'premium' => "Aš esu premium balsas %d.",
		],
		'lv' => [
			'standard' => "Es esmu standarta balss %d.",
			'premium' => "Es esmu premium balss %d.",
		],
		'mk' => [
			'standard' => "Јас сум стандарден глас %d.",
			'premium' => "Јас сум премиум глас %d.",
		],
		'ml' => [
			'standard' => "ഞാൻ സ്റ്റാൻഡേർഡ് വോയ്‌സ് %d ആണ്.",
			'premium' => "ഞാൻ പ്രീമിയം വോയ്‌സ് %d ആണ്.",
		],
		'mr' => [
			'standard' => "मी स्टँडर्ड व्हॉइस %d आहे.",
			'premium' => "मी प्रीमियम व्हॉइस %d आहे.",
		],
		'ms' => [
			'standard' => "Saya suara standard nombor %d.",
			'premium' => "Saya suara premium nombor %d.",
		],
		'mt' => [
			'standard' => "Jien il-vuċi standard %d.",
			'premium' => "Jien il-vuċi premium %d.",
		],
		'my' => [
			'standard' => "ကျွန်ုပ်သည် စံအသံ %d ဖြစ်ပါသည်။",
			'premium' => "ကျွန်ုပ်သည် ပရီမီယံအသံ %d ဖြစ်ပါသည်။",
		],
		'nb' => [
			'standard' => "Jeg er standardstemme %d.",
			'premium' => "Jeg er premiumstemme %d.",
		],
		'ne' => [
			'standard' => "म स्ट्यान्डर्ड भ्वाइस %d हुँ।",
			'premium' => "म प्रिमियम भ्वाइस %d हुँ।",
		],
		'nl' => [
			'standard' => "Ik ben standaardstem %d.",
			'premium' => "Ik ben premiumstem %d.",
		],
		'pa' => [
			'standard' => "ਮੈਂ ਸਟੈਂਡਰਡ ਵੌਇਸ %d ਹਾਂ।",
			'premium' => "ਮੈਂ ਪ੍ਰੀਮੀਅਮ ਵੌਇਸ %d ਹਾਂ।",
		],
		'pl' => [
			'standard' => "Jestem standardowy głos numer %d.",
			'premium' => "Jestem głos premium numer %d.",
		],
		'pt' => [
			'standard' => "Eu sou a voz padrão %d.",
			'premium' => "Eu sou a voz premium %d.",
		],
		'ro' => [
			'standard' => "Eu sunt vocea standard %d.",
			'premium' => "Eu sunt vocea premium %d.",
		],
		'ru' => [
			'standard' => "Я — стандартный голос номер %d.",
			'premium' => "Я — премиум голос номер %d.",
		],
		'si' => [
			'standard' => "මම සම්මත කටහඬ %d වෙමි.",
			'premium' => "මම ප්‍රිමියම් කටහඬ %d වෙමි.",
		],
		'sk' => [
			'standard' => "Som štandardný hlas číslo %d.",
			'premium' => "Som prémiový hlas číslo %d.",
		],
		'sl' => [
			'standard' => "Jaz sem standardni glas številka %d.",
			'premium' => "Jaz sem premium glas številka %d.",
		],
		'so' => [
			'standard' => "Waxaan ahay codka caadiga ah %d.",
			'premium' => "Waxaan ahay codka premium %d.",
		],
		'sr' => [
			'standard' => "Ја сам стандардни глас број %d.",
			'premium' => "Ја сам премиум глас број %d.",
		],
		'sv' => [
			'standard' => "Jag är standardröst %d.",
			'premium' => "Jag är premiumröst %d.",
		],
		'sw' => [
			'standard' => "Mimi ni sauti ya kawaida nambari %d.",
			'premium' => "Mimi ni sauti ya premium nambari %d.",
		],
		'ta' => [
			'standard' => "நான் ஸ்டாண்டர்ட் குரல் %d.",
			'premium' => "நான் பிரீமியம் குரல் %d.",
		],
		'te' => [
			'standard' => "నేను స్టాండర్డ్ వాయిస్ %dని.",
			'premium' => "నేను ప్రీమియం వాయిస్ %dని.",
		],
		'th' => [
			'standard' => "ฉันคือเสียงมาตรฐานหมายเลข %d",
			'premium' => "ฉันคือเสียงพรีเมียมหมายเลข %d",
		],
		'tr' => [
			'standard' => "Ben standart ses %d.",
			'premium' => "Ben premium ses %d.",
		],
		'uk' => [
			'standard' => "Я — стандартний голос номер %d.",
			'premium' => "Я — преміум голос номер %d.",
		],
		'ur' => [
			'standard' => "میں معیاری آواز %d ہوں۔",
			'premium' => "میں پریمیم آواز %d ہوں۔",
		],
		'uz' => [
			'standard' => "Men standart ovoz %d.",
			'premium' => "Men premium ovoz %d.",
		],
		'vi' => [
			'standard' => "Tôi là giọng tiêu chuẩn số %d.",
			'premium' => "Tôi là giọng cao cấp số %d.",
		],
		'wuu' => [
			'standard' => "我是标准语音%d。",
			'premium' => "我是高端语音%d。",
		],
		'yue' => [
			'standard' => "我係標準語音%d。",
			'premium' => "我係高端語音%d。",
		],
		'zh' => [
			'standard' => "我是标准语音%d。",
			'premium' => "我是高端语音%d。",
		],
		'zu' => [
			'standard' => "Mina ngiyizwi le-standard %d.",
			'premium' => "Mina ngiyizwi le-premium %d.",
		],
	];

	// Localized voice labels for the /voices endpoint, keyed by language prefix
	// (or full locale where needed, e.g. zh-TW). %d is the voice number.
	private static $voiceLabels = [
		'af' => [
			'standard' => "Standaard Stem %d",
			'premium' => "Premium Stem %d",
		],
		'ar' => [
			'standard' => "الصوت القياسي %d",
			'premium' => "الصوت المميز %d",
		],
		'bg' => [
			'standard' => "Стандартен глас %d",
			'premium' => "Премиум глас %d",
		],
		'br' => [
			'standard' => "Mouezh standart %d",
			'premium' => "Mouezh premium %d",
		],
		'ca' => [
			'standard' => "Veu estàndard %d",
			'premium' => "Veu premium %d",
		],
		'cs' => [
			'standard' => "Standardní hlas číslo %d",
			'premium' => "Prémiový hlas číslo %d",
		],
		'da' => [
			'standard' => "Standardstemme %d",
			'premium' => "Premiumstemme %d",
		],
		'de' => [
			'standard' => "Standardstimme %d",
			'premium' => "Premiumstimme %d",
		],
		'el' => [
			'standard' => "Τυπική φωνή νούμερο %d",
			'premium' => "Premium φωνή νούμερο %d",
		],
		'en' => [
			'standard' => "Standard Voice %d",
			'premium' => "Premium Voice %d",
		],
		'es' => [
			'standard' => "Voz estándar %d",
			'premium' => "Voz premium %d",
		],
		'et' => [
			'standard' => "Standardhääl %d",
			'premium' => "Premiumhääl %d",
		],
		'eu' => [
			'standard' => "Ahots estandarra %d",
			'premium' => "Premium ahotsa %d",
		],
		'fa' => [
			'standard' => "صدای استاندارد شماره %d",
			'premium' => "صدای پریمیوم شماره %d",
		],
		'fi' => [
			'standard' => "Standardiääni %d",
			'premium' => "Premium-ääni %d",
		],
		'fr' => [
			'standard' => "Voix standard %d",
			'premium' => "Voix premium %d",
		],
		'gl' => [
			'standard' => "Voz estándar %d",
			'premium' => "Voz premium %d",
		],
		'he' => [
			'standard' => "קול רגיל %d",
			'premium' => "קול פרימיום %d",
		],
		'hr' => [
			'standard' => "Standardni glas %d",
			'premium' => "Premium glas %d",
		],
		'hu' => [
			'standard' => "Standard hang %d",
			'premium' => "Prémium hang %d",
		],
		'id' => [
			'standard' => "Suara standar nomor %d",
			'premium' => "Suara premium nomor %d",
		],
		'is' => [
			'standard' => "Staðalrödd %d",
			'premium' => "Úrvalsrödd %d",
		],
		'it' => [
			'standard' => "Voce standard %d",
			'premium' => "Voce premium %d",
		],
		'ja' => [
			'standard' => "スタンダードボイス%d",
			'premium' => "プレミアムボイス%d",
		],
		'km' => [
			'standard' => "សំឡេងស្តង់ដារ លេខ %d",
			'premium' => "សំឡេងព្រីមៀម លេខ %d",
		],
		'ko' => [
			'standard' => "스탠다드 음성 %d",
			'premium' => "프리미엄 음성 %d",
		],
		'lt' => [
			'standard' => "Standartinis balsas %d",
			'premium' => "Premium balsas %d",
		],
		'mn' => [
			'standard' => "Стандарт дуу хоолой %d",
			'premium' => "Премиум дуу хоолой %d",
		],
		'nb' => [
			'standard' => "Standardstemme %d",
			'premium' => "Premiumstemme %d",
		],
		'nl' => [
			'standard' => "Standaardstem %d",
			'premium' => "Premiumstem %d",
		],
		'nn' => [
			'standard' => "Standardrøyst %d",
			'premium' => "Premiumrøyst %d",
		],
		'pl' => [
			'standard' => "Standardowy głos numer %d",
			'premium' => "Głos premium numer %d",
		],
		'pt' => [
			'standard' => "Voz padrão %d",
			'premium' => "Voz premium %d",
		],
		'ro' => [
			'standard' => "Voce standard %d",
			'premium' => "Voce premium %d",
		],
		'ru' => [
			'standard' => "Стандартный голос номер %d",
			'premium' => "Премиум-голос номер %d",
		],
		'sk' => [
			'standard' => "Štandardný hlas číslo %d",
			'premium' => "Prémiový hlas číslo %d",
		],
		'sl' => [
			'standard' => "Standardni glas številka %d",
			'premium' => "Premium glas številka %d",
		],
		'sr' => [
			'standard' => "Стандардни глас број %d",
			'premium' => "Премиум глас број %d",
		],
		'sv' => [
			'standard' => "Standardröst %d",
			'premium' => "Premiumröst %d",
		],
		'ta' => [
			'standard' => "ஸ்டாண்டர்ட் குரல் %d",
			'premium' => "பிரீமியம் குரல் %d",
		],
		'th' => [
			'standard' => "เสียงมาตรฐานหมายเลข %d",
			'premium' => "เสียงพรีเมียมหมายเลข %d",
		],
		'tr' => [
			'standard' => "Standart ses %d",
			'premium' => "Premium ses %d",
		],
		'uk' => [
			'standard' => "Стандартний голос номер %d",
			'premium' => "Преміум-голос номер %d",
		],
		'vi' => [
			'standard' => "Giọng tiêu chuẩn số %d",
			'premium' => "Giọng cao cấp số %d",
		],
		'zh' => [
			'standard' => "标准语音%d",
			'premium' => "高端语音%d",
		],
		'zh-TW' => [
			'standard' => "標準語音%d",
			'premium' => "高端語音%d",
		],
	];
}
