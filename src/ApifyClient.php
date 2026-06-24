<?php

namespace DantePiazza\Apify;

use DantePiazza\Apify\Cache\FileCache;
use DantePiazza\Apify\Contracts\CacheInterface;
use DantePiazza\Apify\Contracts\NormalizerInterface;
use DantePiazza\Apify\Exceptions\ApifyException;
use DantePiazza\Apify\Normalizers\PassthroughNormalizer;
use GuzzleHttp\Client as HttpClient;
use GuzzleHttp\Exception\GuzzleException;

/**
 * ApifyClient
 *
 * Lightweight Apify API client. No framework dependencies — only Guzzle.
 *
 * ── Minimal usage (no cache, passthrough normalizer) ────────────────────────
 *
 *   $client = new ApifyClient(token: 'apify_api_xxx');
 *   $posts  = $client->fetchInstagramPosts(['nasa', 'spacex'], resultsLimit: 50);
 *
 * ── With file cache (default: cache enabled, stored in sys_get_temp_dir()) ──
 *
 *   $client = new ApifyClient(
 *       token:     'apify_api_xxx',
 *       cache:     new FileCache('/var/cache/apify', ttl: 3600),
 *   );
 *
 * ── With a custom normalizer ─────────────────────────────────────────────────
 *
 *   $client = new ApifyClient(
 *       token:      'apify_api_xxx',
 *       normalizer: new MyInstagramNormalizer(),
 *   );
 *
 * ── Disable cache at runtime ──────────────────────────────────────────────────
 *
 *   $client->withoutCache()->fetchInstagramPosts([...]);
 *   // or permanently:
 *   $client = new ApifyClient(token: '...', cache: null, cacheEnabled: false);
 */
class ApifyClient
{
    private const BASE_URL  = 'https://api.apify.com/v2';
    private const ACTOR_ID  = 'apify~instagram-scraper';
    private const POLL_WAIT = 5;   // seconds between polling attempts

    private HttpClient $http;
    private bool $cacheEnabled;

    public function __construct(
        private readonly string              $token,
        private readonly int                 $pollTimeout  = 60,
        private readonly int                 $httpTimeout  = 30,
        private ?CacheInterface              $cache        = null,
        bool                                 $cacheEnabled = true,
        private readonly ?NormalizerInterface $normalizer  = null,
        private readonly bool                $verifySsl    = true,
        private readonly bool                $verbose      = false,
    ) {
        $this->cacheEnabled = $cacheEnabled;

        // Default cache: FileCache in system temp dir
        if ($this->cache === null && $this->cacheEnabled) {
            $this->cache = new FileCache(sys_get_temp_dir() . '/dantepiazza_apify');
        }

        $this->http = new HttpClient([
            'timeout' => $this->httpTimeout,
            'verify'  => $this->verifySsl,
            'headers' => [
                'Authorization' => "Bearer {$this->token}",
                'Content-Type'  => 'application/json',
            ],
        ]);
    }

    // ─── Public API ───────────────────────────────────────────────────────────

    /**
     * Fetch Instagram posts for one or multiple accounts.
     *
     * The cache key is derived from the full set of parameters, so any change
     * (different accounts, different limit, etc.) produces a cache miss and
     * triggers a fresh Apify run.
     *
     * @param  string[]  $accounts      Instagram usernames (without @)
     * @param  int       $resultsLimit  Max posts per account
     * @param  array     $extra         Additional Apify actor input overrides
     * @return array[]
     *
     * @throws ApifyException
     */
    public function fetchInstagramPosts(
        array $accounts,
        int   $resultsLimit = 50,
        array $extra        = [],
    ): array {
        $params = [
            'accounts'     => $accounts,
            'resultsLimit' => $resultsLimit,
            'extra'        => $extra,
        ];

        $cacheKey = $this->buildCacheKey('instagram_posts', $params);

        // ── Cache read ────────────────────────────────────────────────────────
        if ($this->cacheEnabled && $this->cache !== null) {
            $cached = $this->cache->get($cacheKey);
            if ($cached !== null) {
                $this->log("Cache HIT for key [{$cacheKey}]. Returning cached data.");
                return $cached;
            }
            $this->log("Cache MISS for key [{$cacheKey}]. Running Apify...");
        }

        // ── Live fetch ────────────────────────────────────────────────────────
        $this->log("Starting Apify run for accounts: " . implode(', ', $accounts));

        $runId = $this->startRun($accounts, $resultsLimit, $extra);

        $this->log("Run started: {$runId}. Waiting for completion...");

        $this->waitForRun($runId);

        $this->log("Run completed. Fetching dataset...");

        $items = $this->fetchDataset($runId);

        $this->log("Fetched " . count($items) . " raw items. Normalizing...");

        $result = $this->applyNormalizer($items);

        // ── Cache write ───────────────────────────────────────────────────────
        if ($this->cacheEnabled && $this->cache !== null) {
            $this->cache->put($cacheKey, $result);
            $this->log("Result cached under key [{$cacheKey}].");
        }

        return $result;
    }

    /**
     * Return a new instance with caching disabled for a single call.
     *
     *   $client->withoutCache()->fetchInstagramPosts([...]);
     */
    public function withoutCache(): static
    {
        $clone = clone $this;
        $clone->cacheEnabled = false;
        return $clone;
    }

    /**
     * Swap the cache driver at runtime.
     */
    public function setCache(?CacheInterface $cache): static
    {
        $this->cache = $cache;
        return $this;
    }

    /**
     * Flush all cached entries in the current cache driver.
     */
    public function flushCache(): void
    {
        $this->cache?->flush();
    }

    // ─── Apify API calls ──────────────────────────────────────────────────────

    private function startRun(array $accounts, int $resultsLimit, array $extra): string
    {
        $input = array_merge([
            'directUrls'    => array_map(fn($u) => 'https://www.instagram.com/' . trim($u, '/'), $accounts),
            'resultsLimit'  => $resultsLimit,
            'resultsType'   => 'posts',
            'searchLimit'   => 10,
            'searchType'    => 'hashtag',
            'addParentData' => false,
        ], $extra);

        try {
            $response = $this->http->post(
                self::BASE_URL . '/acts/' . self::ACTOR_ID . '/runs',
                ['json' => $input],
            );
        } catch (GuzzleException $e) {
            throw new ApifyException("Apify: failed to start run — " . $e->getMessage(), 0, $e);
        }

        $data = json_decode($response->getBody()->getContents(), true);

        return $data['data']['id']
            ?? throw new ApifyException("Apify: run ID not found in response.");
    }

    private function waitForRun(string $runId): void
    {
        $terminal = ['SUCCEEDED', 'FAILED', 'ABORTED', 'TIMED-OUT'];

        for ($attempt = 1; $attempt <= $this->pollTimeout; $attempt++) {
            sleep(self::POLL_WAIT);

            try {
                $response = $this->http->get(self::BASE_URL . "/actor-runs/{$runId}");
            } catch (GuzzleException $e) {
                throw new ApifyException("Apify: polling error — " . $e->getMessage(), 0, $e);
            }

            $data   = json_decode($response->getBody()->getContents(), true);
            $status = $data['data']['status'] ?? 'UNKNOWN';

            $this->log("  Polling attempt {$attempt}/{$this->pollTimeout} — status: {$status}");

            if (in_array($status, $terminal, true)) {
                if ($status !== 'SUCCEEDED') {
                    throw new ApifyException("Apify: run ended with status [{$status}].");
                }
                return;
            }
        }

        throw new ApifyException("Apify: run {$runId} timed out after {$this->pollTimeout} attempts.");
    }

    private function fetchDataset(string $runId): array
    {
        try {
            $response = $this->http->get(
                self::BASE_URL . "/actor-runs/{$runId}/dataset/items",
                ['query' => ['format' => 'json', 'clean' => true]],
            );
        } catch (GuzzleException $e) {
            throw new ApifyException("Apify: dataset fetch failed — " . $e->getMessage(), 0, $e);
        }

        return json_decode($response->getBody()->getContents(), true) ?? [];
    }

    // ─── Normalization ────────────────────────────────────────────────────────

    private function applyNormalizer(array $items): array
    {
        $normalizer = $this->normalizer ?? new PassthroughNormalizer();
        $result     = [];

        foreach ($items as $item) {
            $normalized = $normalizer->normalize($item);
            if ($normalized !== null) {
                $result[] = $normalized;
            }
        }

        return $result;
    }

    // ─── Cache key ────────────────────────────────────────────────────────────

    /**
     * Build a deterministic, human-readable cache key from a method name
     * and its parameters. Sorting array keys ensures key stability regardless
     * of argument order.
     */
    private function buildCacheKey(string $method, array $params): string
    {
        return $method . ':' . $this->serializeParams($params);
    }

    private function serializeParams(array $params): string
    {
        ksort($params);

        $parts = [];
        foreach ($params as $k => $v) {
            if (is_array($v)) {
                sort($v);   // normalize order for lists (e.g. accounts)
                $v = implode(',', array_map('strval', $v));
            }
            $parts[] = $k . '=' . $v;
        }

        return implode('&', $parts);
    }

    // ─── Helpers ──────────────────────────────────────────────────────────────

    private function log(string $message): void
    {
        if ($this->verbose) {
            echo '[Apify] ' . $message . PHP_EOL;
        }
    }
}
