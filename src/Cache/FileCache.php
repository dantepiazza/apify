<?php

namespace DantePiazza\Apify\Cache;

use DantePiazza\Apify\Contracts\CacheInterface;
use DantePiazza\Apify\Exceptions\CacheException;

/**
 * Stores cached Apify results as JSON files on disk.
 *
 * Each unique combination of query parameters produces its own file.
 * Cache files never expire by default (ttl = null). Pass a TTL in seconds
 * to have stale entries ignored and re-fetched automatically.
 *
 * File layout:
 *   {directory}/
 *     apify_{sha256_of_key}.json   ← one file per unique query
 *
 * JSON structure inside each file:
 *   {
 *     "key":       "accounts=nasa,spacex&limit=50",
 *     "cached_at": 1718000000,
 *     "data":      [ ... raw/normalized items ... ]
 *   }
 */
class FileCache implements CacheInterface
{
    public function __construct(
        private readonly string $directory,
        private readonly ?int   $ttl = null,  // seconds; null = never expires
    ) {
        $this->ensureDirectory();
    }

    // ─── CacheInterface ───────────────────────────────────────────────────────

    public function get(string $key): ?array
    {
        $path = $this->path($key);

        if (! file_exists($path)) {
            return null;
        }

        $payload = $this->read($path);

        if ($payload === null) {
            return null;
        }

        // TTL check
        if ($this->ttl !== null) {
            $age = time() - ($payload['cached_at'] ?? 0);
            if ($age > $this->ttl) {
                @unlink($path);
                return null;
            }
        }

        return $payload['data'] ?? null;
    }

    public function put(string $key, array $data): void
    {
        $payload = [
            'key'       => $key,
            'cached_at' => time(),
            'data'      => $data,
        ];

        $json = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        if ($json === false) {
            throw new CacheException("FileCache: could not JSON-encode data for key [{$key}].");
        }

        if (file_put_contents($this->path($key), $json, LOCK_EX) === false) {
            throw new CacheException("FileCache: could not write cache file for key [{$key}].");
        }
    }

    public function forget(string $key): void
    {
        $path = $this->path($key);

        if (file_exists($path)) {
            @unlink($path);
        }
    }

    public function flush(): void
    {
        foreach (glob($this->directory . '/apify_*.json') as $file) {
            @unlink($file);
        }
    }

    // ─── Helpers ──────────────────────────────────────────────────────────────

    /**
     * Canonical cache file path for a given key.
     * Uses SHA-256 of the key so any string is a safe filename.
     */
    private function path(string $key): string
    {
        return $this->directory . '/apify_' . hash('sha256', $key) . '.json';
    }

    private function read(string $path): ?array
    {
        $contents = @file_get_contents($path);

        if ($contents === false) {
            return null;
        }

        $payload = json_decode($contents, true);

        return is_array($payload) ? $payload : null;
    }

    private function ensureDirectory(): void
    {
        if (! is_dir($this->directory)) {
            if (! mkdir($this->directory, 0755, recursive: true) && ! is_dir($this->directory)) {
                throw new CacheException("FileCache: could not create cache directory [{$this->directory}].");
            }
        }

        if (! is_writable($this->directory)) {
            throw new CacheException("FileCache: cache directory [{$this->directory}] is not writable.");
        }
    }
}
