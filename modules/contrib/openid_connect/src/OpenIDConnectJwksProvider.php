<?php

declare(strict_types=1);

namespace Drupal\openid_connect;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Serialization\Json;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Http\ClientFactory;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\openid_connect\Exception\JwksException;
use Firebase\JWT\JWK;

/**
 * Fetches and caches the signing keys (JWKS) of an OpenID Connect provider.
 *
 * The raw key set (decoded JSON) is what gets cached, not the parsed
 * \Firebase\JWT\Key objects: a Key wraps a non-serializable OpenSSL key
 * resource, so it cannot live in the cache backend. Parsing is cheap and is
 * therefore redone on every read via JWK::parseKeySet().
 *
 * @see \Drupal\openid_connect\OpenIDConnectJwksProviderInterface
 * @see https://www.drupal.org/node/3616046
 */
class OpenIDConnectJwksProvider implements OpenIDConnectJwksProviderInterface {

  /**
   * Cache ID prefix for stored key sets.
   */
  protected const CID_PREFIX = 'openid_connect:jwks:';

  /**
   * How long a fetched key set stays fresh, in seconds (6 hours).
   */
  protected const CACHE_TTL = 21600;

  /**
   * How long a key set may be used after its last fetch, in seconds (24 hours).
   *
   * Applies when refreshes fail and the response had no "max-age". A provider
   * revokes a key by removing it from the set, so stale keys cannot stay
   * trusted forever.
   */
  protected const STALE_LIMIT = 86400;

  /**
   * The longest stale limit a response "max-age" can set (7 days).
   */
  protected const MAX_STALE_LIMIT = 604800;

  /**
   * Minimum delay between two refresh attempts of the same URI, in seconds.
   *
   * Guards against a denial of service where an attacker sends id_tokens with
   * forged "kid" values to trigger an unbounded number of JWKS fetches. The
   * trade-off is a window of at most this many seconds during which a genuine
   * key rotation may not yet be visible; a successful fetch always refreshes
   * the cache, so a forged-"kid" flood cannot keep the key set stale.
   */
  protected const MIN_REFRESH_INTERVAL = 60;

  /**
   * Timeout for the JWKS HTTP request, in seconds.
   */
  protected const HTTP_TIMEOUT = 10;

  /**
   * The logger channel.
   */
  protected LoggerChannelInterface $logger;

  /**
   * Constructs an OpenIDConnectJwksProvider.
   *
   * @param \Drupal\Core\Http\ClientFactory $httpClientFactory
   *   The Guzzle client factory.
   * @param \Drupal\Core\Cache\CacheBackendInterface $cache
   *   The cache backend used to store fetched key sets.
   * @param \Drupal\Component\Datetime\TimeInterface $time
   *   The time service.
   * @param \Drupal\Core\Logger\LoggerChannelFactoryInterface $loggerFactory
   *   The logger channel factory.
   */
  public function __construct(
    protected ClientFactory $httpClientFactory,
    protected CacheBackendInterface $cache,
    protected TimeInterface $time,
    LoggerChannelFactoryInterface $loggerFactory,
  ) {
    $this->logger = $loggerFactory->get('openid_connect');
  }

  /**
   * {@inheritdoc}
   */
  public function getKeySet(string $jwks_uri, bool $force_refresh = FALSE, string $default_algorithm = 'RS256'): array {
    // The keys decide which id_tokens are trusted. Over plain HTTP, anyone on
    // the network path could replace them. This also ignores any key set
    // cached from such a URI.
    if (strtolower((string) parse_url($jwks_uri, PHP_URL_SCHEME)) !== 'https') {
      throw new JwksException(sprintf('The JWKS URI %s does not use https.', $jwks_uri));
    }

    $cid = self::CID_PREFIX . hash('sha256', $jwks_uri);
    // Entries are stored permanently and their freshness is tracked by hand, so
    // a usable (if stale) key set survives past CACHE_TTL and still serves as
    // a fallback when the identity provider is unreachable. A failed refresh
    // with no usable keys leaves a sentinel entry (only "attempted"), so the
    // rate-limiter also covers a cold cache while the provider is down.
    $cached = $this->cache->get($cid);
    $data = $cached ? $cached->data : NULL;
    $now = $this->time->getRequestTime();

    $has_keys = $data !== NULL && isset($data['jwks']) && is_array($data['jwks']);
    $age = $has_keys ? $now - (int) $data['fetched'] : NULL;
    $is_fresh = $has_keys && $age < self::CACHE_TTL;
    $is_usable = $has_keys && $age < $this->staleLimit($data);

    // Serve cached key set while it is still fresh and no refresh is forced.
    if ($is_fresh && !$force_refresh) {
      return $this->parse($data['jwks'], $jwks_uri, $default_algorithm);
    }

    // Rate-limit network access (forced by an unknown "kid" or by TTL expiry):
    // at most one attempt per MIN_REFRESH_INTERVAL, keyed on the last ATTEMPT
    // (not the last success), so neither a forged-"kid" flood nor a provider
    // outage - with or without a cached key set - can fetch on every request.
    if ($data !== NULL
      && isset($data['attempted'])
      && ($now - (int) $data['attempted']) < self::MIN_REFRESH_INTERVAL
    ) {
      if ($is_usable) {
        return $this->parse($data['jwks'], $jwks_uri, $default_algorithm);
      }
      throw new JwksException(sprintf('No usable JWKS is cached for %s and the last fetch attempt failed too recently to retry.', $jwks_uri));
    }

    $max_age = NULL;
    $jwks = $this->fetch($jwks_uri, $max_age);

    // Parse the freshly fetched set BEFORE caching, so a malformed key set is
    // never stored (it would otherwise poison every later verification). A 200
    // carrying unparsable keys (bad proxy/WAF, partial rotation) is treated
    // exactly like a fetch failure below: not cached, not hammered, and the
    // stale fallback is still used.
    $keys = NULL;
    if ($jwks !== NULL) {
      try {
        $keys = $this->parse($jwks, $jwks_uri, $default_algorithm);
      }
      catch (JwksException $e) {
        $this->logger->warning('Discarding malformed JWKS fetched from %uri: %error', [
          '%uri' => $jwks_uri,
          '%error' => $e->getMessage(),
        ]);
      }
    }

    // On a fetch OR parse failure, record the attempt (so the rate-limiter
    // holds during an outage) and fall back to the cached key set if there is
    // one; otherwise store a sentinel and fail closed.
    if ($keys === NULL) {
      if ($is_usable) {
        $data['attempted'] = $now;
        $this->cache->set($cid, $data, CacheBackendInterface::CACHE_PERMANENT);
        $this->logger->warning('Serving stale JWKS for %uri after a failed refresh.', ['%uri' => $jwks_uri]);
        return $this->parse($data['jwks'], $jwks_uri, $default_algorithm);
      }
      $this->cache->set($cid, ['attempted' => $now], CacheBackendInterface::CACHE_PERMANENT);
      if ($has_keys) {
        $this->logger->error('The cached JWKS for %uri was fetched %age seconds ago, which exceeds its stale limit. It is no longer used.', [
          '%uri' => $jwks_uri,
          '%age' => $age,
        ]);
      }
      throw new JwksException(sprintf('Unable to obtain a usable JWKS from %s and no usable cached key set is available.', $jwks_uri));
    }

    // Cache only a successfully parsed set.
    $this->cache->set($cid, ['jwks' => $jwks, 'fetched' => $now, 'attempted' => $now, 'max_age' => $max_age], CacheBackendInterface::CACHE_PERMANENT);

    return $keys;
  }

  /**
   * Returns how long a cached key set may be used after its fetch.
   *
   * @param array $data
   *   The cache entry.
   *
   * @return int
   *   The response "max-age", at most MAX_STALE_LIMIT, or STALE_LIMIT without
   *   one. Never less than CACHE_TTL, because a fresh key set is used without
   *   a fetch.
   */
  protected function staleLimit(array $data): int {
    $max_age = $data['max_age'] ?? NULL;
    $limit = is_int($max_age) ? min($max_age, self::MAX_STALE_LIMIT) : self::STALE_LIMIT;
    return max(self::CACHE_TTL, $limit);
  }

  /**
   * Parses a raw key set into Firebase JWT Key objects.
   *
   * @param array $jwks
   *   The decoded JWKS document ($jwks['keys'] holds the individual keys).
   * @param string $jwks_uri
   *   The source URI, used for error reporting only.
   * @param string $default_algorithm
   *   The algorithm of the keys that do not declare an "alg".
   *
   * @return \Firebase\JWT\Key[]
   *   Signing keys keyed by "kid".
   *
   * @throws \Drupal\openid_connect\Exception\JwksException
   *   When the set holds no usable key.
   */
  protected function parse(array $jwks, string $jwks_uri, string $default_algorithm): array {
    // JWK::parseKeySet() rejects the whole set for one unsupported key, such
    // as an X25519 encryption key. Skip such keys instead.
    $keys = [];
    foreach ((array) ($jwks['keys'] ?? []) as $index => $jwk) {
      try {
        $key = is_array($jwk) ? JWK::parseKey($jwk, $default_algorithm) : NULL;
      }
      catch (\Throwable) {
        continue;
      }
      if ($key !== NULL) {
        $kid = $jwk['kid'] ?? $index;
        $keys[is_string($kid) || is_int($kid) ? (string) $kid : (string) $index] = $key;
      }
    }
    if (!$keys) {
      throw new JwksException(sprintf('Malformed JWKS from %s: no usable key.', $jwks_uri));
    }
    return $keys;
  }

  /**
   * Fetches the raw key set from the network.
   *
   * @param string $jwks_uri
   *   The absolute JWKS URL.
   * @param int|null $max_age
   *   Set to the positive "max-age" of the response Cache-Control header, or
   *   NULL without one.
   *
   * @return array|null
   *   The decoded JWKS document, or NULL on any recoverable failure.
   */
  protected function fetch(string $jwks_uri, ?int &$max_age = NULL): ?array {
    try {
      $response = $this->httpClientFactory
        ->fromOptions(['timeout' => self::HTTP_TIMEOUT])
        // A request option replaces the client's whole "allow_redirects"
        // setting, so a site setting cannot add "http" back.
        ->get($jwks_uri, ['allow_redirects' => ['protocols' => ['https']]]);
      $data = Json::decode((string) $response->getBody());
      // "no-cache" or "no-store" without a "max-age" leave it NULL, so such
      // providers get STALE_LIMIT, not zero.
      if (preg_match('/(?:^|,)\s*max-age\s*=\s*"?(\d+)"?\s*(?:,|$)/i', $response->getHeaderLine('Cache-Control'), $matches) && (int) $matches[1] > 0) {
        $max_age = (int) $matches[1];
      }
    }
    catch (\Throwable $e) {
      // Any transport-level problem must degrade to "no key set" rather than a
      // 500 on the login callback: timeout / DNS / TLS (ConnectException), HTTP
      // errors (RequestException), and a malformed jwks_uri (Guzzle/psr7 throw
      // InvalidArgumentException / MalformedUriException, which do NOT extend
      // TransferException). \Throwable is the only catch that covers them all.
      $this->logger->warning('Failed to fetch JWKS from %uri: %error', [
        '%uri' => $jwks_uri,
        '%error' => $e->getMessage(),
      ]);
      return NULL;
    }

    if (!is_array($data) || empty($data['keys'])) {
      $this->logger->warning('JWKS endpoint %uri returned no keys.', ['%uri' => $jwks_uri]);
      return NULL;
    }

    return $data;
  }

}
