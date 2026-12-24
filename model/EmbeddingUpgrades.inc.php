<?php

// Candidates are disposable. Only admission by a worker creates demand for the new model.
class Zotero_EmbeddingUpgrades {
	private const MAX_CANDIDATES = 1000;
	private const MAX_CANDIDATES_PER_REQUEST = 5;
	private const CANDIDATE_TTL = 86400;
	public const RETRY_SECONDS = 86400;

	public static function needsBackfill($row, $now) {
		return !isset($row['coveredLibraryVersion'])
			&& (int)($row['clientDemand'] ?? 0) <= $now - self::RETRY_SECONDS;
	}

	public static function nominate($userID, $permissions, $target, $row) {
		if (Z_CONFIG::$READ_ONLY) return;
		try {
			if (!self::needsBackfill($row,time()) || !$permissions->hasAllLibraryAccess()) return;
			// One member per user across devices and groups. Expire inactive targets too.
			Z_Redis::get()?->eval(<<<'LUA'
				redis.call('ZADD', KEYS[1], ARGV[1], ARGV[2])
				redis.call('ZREMRANGEBYRANK', KEYS[1], 0, -tonumber(ARGV[3])-1)
				redis.call('EXPIRE', KEYS[1], ARGV[4])
				return 1
				LUA, ["embeddingUpgradeCandidates:$target",time(),$userID,self::MAX_CANDIDATES,self::CANDIDATE_TTL], 1);
		}
		catch (Throwable $e) {
			// An unavailable candidate set must never interrupt current-model sync.
			Z_Core::logError('Embedding upgrade nomination failed: ' . get_class($e));
		}
	}

	public static function admit(): string {
		$target = Zotero_LibraryEmbeddingModels::desktopUpgradeTarget();
		if (!$target || Z_CONFIG::$READ_ONLY || !Zotero_LibraryEmbeddingModels::generationEnabled()) return 'empty';
		Zotero_ItemEmbeddings::validateModelConfig();
		$redis = Z_Redis::get();
		if (!$redis) return 'empty';
		$key = "embeddingUpgradeCandidates:$target";
		$redis->zRemRangeByScore($key, '-inf', (string)(time() - self::CANDIDATE_TTL));
		for ($i = 0; $i < self::MAX_CANDIDATES_PER_REQUEST; $i++) {
			$candidate = $redis->zPopMax($key);
			if (!$candidate) return 'empty';
			$userID = (int)array_key_first($candidate);
			// Recheck membership at admission. Only current group members have file access.
			if (!Zotero_Users::exists($userID)) continue;
			$queued = false;
			foreach (Zotero_Libraries::getUserLibraries($userID) as $libraryID) {
				try {
					if (Zotero_LibraryEmbeddingModels::request((int)$libraryID,$target,automatic: true)) $queued = true;
				}
				catch (Throwable $e) {
					// A moving or unavailable library can nominate the user again on a later sync.
					Z_Core::logError("Embedding upgrade failed for library $libraryID: " . get_class($e));
				}
			}
			if ($queued) return 'queued';
		}
		// Shared groups can leave many redundant candidates ahead of useful work.
		// Recheck the FIFOs before trying another batch.
		return 'retry';
	}
}
