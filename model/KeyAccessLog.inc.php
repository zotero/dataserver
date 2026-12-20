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
 * Buffers key accesses in an instance-local file and writes them to keyAccessLog
 * in batches (via admin/flush_key_access_log, run every minute by cron)
 */
class Zotero_KeyAccessLog {
	const CHUNK_SIZE = 500;
	// Maximum distinct accesses held in memory during a flush
	const BATCH_SIZE = 50000;
	
	public static function getBufferFile() {
		return Z_ENV_TMP_PATH . 'key_access_log_buffer';
	}
	
	
	public static function getProcessingFile() {
		return self::getBufferFile() . '.processing';
	}
	
	
	/**
	 * Record an access in the buffer file. Never throws.
	 */
	public static function append($keyID, $ip, $time = null) {
		$file = self::getBufferFile();
		$line = (int) $keyID . "\t" . $ip . "\t" . ($time ?? time()) . "\n";
		$created = !file_exists($file);
		if (@file_put_contents($file, $line, FILE_APPEND | LOCK_EX) === false) {
			error_log("WARNING: Couldn't write to key access log buffer");
			return;
		}
		// The buffer contains client IP addresses
		if ($created) {
			@chmod($file, 0640);
		}
	}
	
	
	/**
	 * Write buffered accesses to keyAccessLog
	 *
	 * If a previous flush failed, its file is retried and new entries stay in the buffer for
	 * the next run. The processing file is deleted only after every chunk has been written.
	 *
	 * @param bool $wait Wait for a running flush to finish instead of returning false
	 * @return int|false Number of rows written, or false if another flush is running
	 */
	public static function flush($wait = false) {
		$processingFile = self::getProcessingFile();
		
		// Only one flush at a time, so a slow flush's file is never processed twice
		$lockHandle = fopen($processingFile . '.lock', 'c');
		if (!$lockHandle) {
			throw new Exception("Couldn't open key access log lock file");
		}
		if (!flock($lockHandle, $wait ? LOCK_EX : LOCK_EX | LOCK_NB)) {
			fclose($lockHandle);
			return false;
		}
		
		try {
			if (!file_exists($processingFile)) {
				$bufferFile = self::getBufferFile();
				if (!file_exists($bufferFile)) {
					return 0;
				}
				if (!rename($bufferFile, $processingFile)) {
					throw new Exception("Couldn't rotate key access log buffer");
				}
			}
			
			$written = self::processFile($processingFile);
			
			if (!unlink($processingFile)) {
				throw new Exception("Couldn't delete $processingFile");
			}
			return $written;
		}
		finally {
			flock($lockHandle, LOCK_UN);
			fclose($lockHandle);
		}
	}
	
	
	/**
	 * Read a buffer file and write its accesses in batches, so memory use doesn't grow with
	 * the size of the file
	 *
	 * Accesses are de-duplicated by key and IP address within each batch, keeping the latest
	 * time. Writing an access again in a later batch is harmless.
	 *
	 * @return int Number of rows written
	 */
	private static function processFile($file) {
		$fh = fopen($file, 'r');
		if (!$fh) {
			throw new Exception("Couldn't open $file");
		}
		
		try {
			// Wait for any append that locked the file before it was rotated
			flock($fh, LOCK_SH);
			
			$maxTime = time() + 86400;
			$written = 0;
			$accesses = [];
			while (($line = fgets($fh)) !== false) {
				$parts = explode("\t", rtrim($line, "\n"));
				// Skip anything that would make the INSERT fail, so a bad line can't block the file
				if (count($parts) != 3
						|| !ctype_digit($parts[0])
						|| !filter_var($parts[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
						|| !ctype_digit($parts[2])) {
					continue;
				}
				$time = (int) $parts[2];
				if ($time < 1 || $time > $maxTime) {
					continue;
				}
				$id = $parts[0] . "\t" . $parts[1];
				if (!isset($accesses[$id]) || $time > $accesses[$id]) {
					$accesses[$id] = $time;
				}
				
				if (count($accesses) >= self::BATCH_SIZE) {
					$written += self::writeBatch($accesses);
					$accesses = [];
				}
			}
			if (!feof($fh)) {
				throw new Exception("Couldn't read $file");
			}
			if ($accesses) {
				$written += self::writeBatch($accesses);
			}
			return $written;
		}
		finally {
			flock($fh, LOCK_UN);
			fclose($fh);
		}
	}
	
	
	/**
	 * @param array $accesses Times keyed by "keyID\tip"
	 * @return int Number of rows written
	 */
	private static function writeBatch(array $accesses) {
		// Write rows in primary key order, so concurrent flushes from other instances
		// lock overlapping rows in the same order and can't deadlock
		uksort($accesses, function ($a, $b) {
			list($keyA, $ipA) = explode("\t", $a);
			list($keyB, $ipB) = explode("\t", $b);
			return [(int) $keyA, ip2long($ipA)] <=> [(int) $keyB, ip2long($ipB)];
		});
		
		$written = 0;
		foreach (array_chunk($accesses, self::CHUNK_SIZE, true) as $chunk) {
			$written += self::writeChunk($chunk);
		}
		return $written;
	}
	
	
	private static function writeChunk(array $chunk) {
		$rows = [];
		foreach ($chunk as $id => $time) {
			list($keyID, $ip) = explode("\t", $id);
			$rows[] = [(int) $keyID, $ip, $time];
		}
		
		// Skip keys deleted since the access, so their log entries aren't recreated
		$keyIDs = array_values(array_unique(array_column($rows, 0)));
		$sql = "SELECT keyID FROM `keys` WHERE keyID IN ("
			. implode(', ', array_fill(0, count($keyIDs), '?')) . ")";
		$existingKeyIDs = Zotero_DB::columnQuery($sql, $keyIDs, 0, ['cache' => false]);
		$existingKeyIDs = array_flip($existingKeyIDs ?: []);
		
		$placeholders = [];
		$params = [];
		foreach ($rows as $row) {
			if (!isset($existingKeyIDs[$row[0]])) {
				continue;
			}
			$placeholders[] = "(?, INET_ATON(?), FROM_UNIXTIME(?))";
			array_push($params, ...$row);
		}
		if (!$placeholders) {
			return 0;
		}
		
		$sql = "INSERT INTO keyAccessLog (keyID, ipAddress, timestamp) VALUES "
			. implode(', ', $placeholders) . " "
			. "ON DUPLICATE KEY UPDATE timestamp=GREATEST(timestamp, VALUES(timestamp))";
		Zotero_DB::query($sql, $params, 0, ['cache' => false]);
		return count($placeholders);
	}
}
