<?php

namespace DantePiazza\Apify\Contracts;

interface CacheInterface
{
    /**
     * Return cached data if a valid entry exists for the given key,
     * or null if there is no hit.
     */
    public function get(string $key): ?array;

    /**
     * Store data under the given key.
     */
    public function put(string $key, array $data): void;

    /**
     * Remove a single cached entry.
     */
    public function forget(string $key): void;

    /**
     * Wipe all cached entries managed by this driver.
     */
    public function flush(): void;
}
