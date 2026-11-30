<?php

declare(strict_types=1);

namespace Drupal\Tests\openid_connect\Unit;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Http\ClientFactory;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\openid_connect\Exception\JwksException;
use Drupal\openid_connect\OpenIDConnectJwksProvider;
use Drupal\Tests\UnitTestCase;
use Firebase\JWT\Key;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;

/**
 * Tests the JWKS provider (fetch, cache, stale fallback, rate-limit).
 *
 * @coversDefaultClass \Drupal\openid_connect\OpenIDConnectJwksProvider
 * @group openid_connect
 */
class OpenIDConnectJwksProviderTest extends UnitTestCase {

  /**
   * A jwks_uri used across the tests.
   */
  protected const JWKS_URI = 'https://example.com/.well-known/jwks.json';

  /**
   * How long a fetched key set stays fresh, in seconds (mirrors the class).
   */
  protected const CACHE_TTL = 21600;

  /**
   * Captures the payloads passed to CacheBackendInterface::set().
   *
   * @var array[]
   */
  protected array $cacheWrites = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->cacheWrites = [];
  }

  /**
   * A fresh cache entry is served without any HTTP request.
   *
   * @covers ::getKeySet
   */
  public function testFreshCacheIsServedWithoutHttp(): void {
    $jwks = $this->generateJwks('kid-fresh');
    $now = 1000000;
    // A client whose handler queue is empty: any HTTP call would throw and fail
    // the test, proving the fresh path never touches the network.
    $client = $this->client([]);
    $factory = $this->createMock(ClientFactory::class);
    $factory->expects($this->never())->method('fromOptions')->willReturn($client);

    $provider = new OpenIDConnectJwksProvider(
      $factory,
      $this->cache(['jwks' => $jwks, 'fetched' => $now - 100, 'attempted' => $now - 100]),
      $this->time($now),
      $this->loggerFactory(),
    );

    $keys = $provider->getKeySet(self::JWKS_URI);
    $this->assertArrayHasKey('kid-fresh', $keys);
    $this->assertInstanceOf(Key::class, $keys['kid-fresh']);
    $this->assertSame([], $this->cacheWrites, 'A fresh hit writes nothing back to the cache.');
  }

  /**
   * An expired cache entry triggers a refetch, and the fresh set is cached.
   *
   * @covers ::getKeySet
   */
  public function testExpiredCacheIsFetchedAgain(): void {
    $stale = $this->generateJwks('kid-old');
    $fresh = $this->generateJwks('kid-new');
    $now = 2000000;
    $client = $this->client([new Response(200, [], json_encode($fresh))]);

    $provider = $this->provider(
      $client,
      // Fetched long ago (past TTL) and attempted long ago (past rate limit).
      ['jwks' => $stale, 'fetched' => $now - 40000, 'attempted' => $now - 40000],
      $now,
    );

    $keys = $provider->getKeySet(self::JWKS_URI);
    $this->assertArrayHasKey('kid-new', $keys);
    $this->assertCount(1, $this->cacheWrites);
    $this->assertSame($fresh, $this->cacheWrites[0]['jwks']);
    $this->assertSame($now, $this->cacheWrites[0]['fetched']);
  }

  /**
   * A forced refresh within the rate-limit window serves the cache instead.
   *
   * @covers ::getKeySet
   */
  public function testForcedRefreshIsRateLimited(): void {
    $jwks = $this->generateJwks('kid-rl');
    $now = 3000000;
    // Empty handler queue: a fetch would throw. The rate limiter must prevent
    // it even though force_refresh is TRUE, because the last attempt is recent.
    $client = $this->client([]);

    $provider = $this->provider(
      $client,
      ['jwks' => $jwks, 'fetched' => $now - 100, 'attempted' => $now - 30],
      $now,
    );

    $keys = $provider->getKeySet(self::JWKS_URI, TRUE);
    $this->assertArrayHasKey('kid-rl', $keys);
    $this->assertSame([], $this->cacheWrites);
  }

  /**
   * A fetch failure falls back to the stale cache and records the attempt.
   *
   * @covers ::getKeySet
   */
  public function testFetchFailureServesStale(): void {
    $stale = $this->generateJwks('kid-stale');
    $now = 4000000;
    $client = $this->client([
      new ConnectException('Connection timed out', new Request('GET', self::JWKS_URI)),
    ]);

    $provider = $this->provider(
      $client,
      ['jwks' => $stale, 'fetched' => $now - 40000, 'attempted' => $now - 40000],
      $now,
    );

    $keys = $provider->getKeySet(self::JWKS_URI);
    $this->assertArrayHasKey('kid-stale', $keys);
    // The stale entry is rewritten with an updated "attempted" so the rate
    // limiter holds during the outage, but the key material is unchanged.
    $this->assertCount(1, $this->cacheWrites);
    $this->assertSame($stale, $this->cacheWrites[0]['jwks']);
    $this->assertSame($now, $this->cacheWrites[0]['attempted']);
  }

  /**
   * A fetch failure with no cached fallback throws.
   *
   * @covers ::getKeySet
   */
  public function testFetchFailureWithoutCacheThrows(): void {
    $now = 5000000;
    $client = $this->client([
      new ConnectException('Connection refused', new Request('GET', self::JWKS_URI)),
    ]);

    $provider = $this->provider($client, NULL, $now);

    $this->expectException(JwksException::class);
    $provider->getKeySet(self::JWKS_URI);
  }

  /**
   * A 200 carrying unparsable keys is discarded, never cached; stale is served.
   *
   * @covers ::getKeySet
   */
  public function testMalformedResponseIsNotCachedAndStaleIsServed(): void {
    $stale = $this->generateJwks('kid-good');
    // Structurally a JWKS (non-empty "keys") but the entry lacks the RSA
    // material, so JWK::parseKeySet() throws.
    $malformed = ['keys' => [['kty' => 'RSA', 'kid' => 'kid-broken', 'use' => 'sig']]];
    $now = 6000000;
    $client = $this->client([new Response(200, [], json_encode($malformed))]);

    $provider = $this->provider(
      $client,
      ['jwks' => $stale, 'fetched' => $now - 40000, 'attempted' => $now - 40000],
      $now,
    );

    $keys = $provider->getKeySet(self::JWKS_URI);
    $this->assertArrayHasKey('kid-good', $keys);
    $this->assertArrayNotHasKey('kid-broken', $keys);
    // Only an "attempted" bump is written; the malformed set is never stored.
    $this->assertCount(1, $this->cacheWrites);
    $this->assertSame($stale, $this->cacheWrites[0]['jwks']);
  }

  /**
   * A key published without an "alg" member is parsed with the RS256 default.
   *
   * @covers ::getKeySet
   */
  public function testKeyWithoutAlgUsesDefault(): void {
    $jwks = $this->generateJwks('kid-no-alg', NULL);
    $now = 7000000;
    $client = $this->client([new Response(200, [], json_encode($jwks))]);

    $provider = $this->provider($client, NULL, $now);

    $keys = $provider->getKeySet(self::JWKS_URI);
    $this->assertArrayHasKey('kid-no-alg', $keys);
    $this->assertInstanceOf(Key::class, $keys['kid-no-alg']);
    $this->assertSame('RS256', $keys['kid-no-alg']->getAlgorithm());
  }

  /**
   * A key without "alg" gets the requested default; others keep their "alg".
   *
   * @covers ::getKeySet
   */
  public function testKeyWithoutAlgUsesRequestedDefault(): void {
    $jwks = $this->generateJwks('kid-no-alg', NULL);
    $jwks['keys'][] = $this->generateJwks('kid-rs256')['keys'][0];
    $now = 7500000;
    $provider = $this->provider($this->client([new Response(200, [], json_encode($jwks))]), NULL, $now);

    $keys = $provider->getKeySet(self::JWKS_URI, FALSE, 'RS512');
    $this->assertSame('RS512', $keys['kid-no-alg']->getAlgorithm());
    $this->assertSame('RS256', $keys['kid-rs256']->getAlgorithm());
  }

  /**
   * A fetch failure with no cache records a sentinel attempt, then throws.
   *
   * @covers ::getKeySet
   */
  public function testFetchFailureWithoutCacheRecordsAttempt(): void {
    $now = 8000000;
    $client = $this->client([
      new ConnectException('down', new Request('GET', self::JWKS_URI)),
    ]);

    $provider = $this->provider($client, NULL, $now);

    try {
      $provider->getKeySet(self::JWKS_URI);
      $this->fail('Expected a JwksException.');
    }
    catch (JwksException) {
      // Expected.
    }
    // A sentinel entry (attempt only, no keys) is stored so a repeat call is
    // rate-limited instead of re-fetching from a down provider on every login.
    $this->assertCount(1, $this->cacheWrites);
    $this->assertSame(['attempted' => $now], $this->cacheWrites[0]);
  }

  /**
   * A recent failed attempt with no cached keys is rate-limited (no fetch).
   *
   * @covers ::getKeySet
   */
  public function testRecentFailureSentinelIsRateLimited(): void {
    $now = 9000000;
    // Empty handler queue: any HTTP call would throw and fail the test.
    $client = $this->client([]);

    // Sentinel: an attempt 30s ago, no usable keys.
    $provider = $this->provider($client, ['attempted' => $now - 30], $now);

    $this->expectException(JwksException::class);
    $provider->getKeySet(self::JWKS_URI, TRUE);
  }

  /**
   * A JWKS URI without https is rejected, even with a fresh cached key set.
   *
   * @covers ::getKeySet
   */
  public function testHttpUriIsRejected(): void {
    $now = 10000000;
    $provider = $this->provider(
      $this->client([]),
      ['jwks' => $this->generateJwks('kid-cached'), 'fetched' => $now, 'attempted' => $now],
      $now,
    );

    $this->expectException(JwksException::class);
    $this->expectExceptionMessage('does not use https');
    $provider->getKeySet('http://example.com/.well-known/jwks.json');
  }

  /**
   * A redirect from the https JWKS URI to an http URL is not followed.
   *
   * @covers ::getKeySet
   */
  public function testRedirectToHttpIsNotFollowed(): void {
    $now = 11000000;
    $handler = new MockHandler([
      new Response(302, ['Location' => 'http://example.com/.well-known/jwks.json']),
      new Response(200, [], json_encode($this->generateJwks('kid-intercepted'))),
    ]);
    $client = new Client(['handler' => HandlerStack::create($handler)]);
    $provider = $this->provider($client, NULL, $now);

    try {
      $provider->getKeySet(self::JWKS_URI);
      $this->fail('Expected a JwksException.');
    }
    catch (JwksException) {
      // Expected.
    }
    // The http URL was never requested.
    $this->assertCount(1, $handler);
  }

  /**
   * An unsupported key is skipped; the other keys keep their "kid".
   *
   * @covers ::getKeySet
   */
  public function testUnsupportedKeyIsSkipped(): void {
    $jwks = $this->generateJwks('kid-rs256');
    $jwks['keys'][] = ['kty' => 'OKP', 'crv' => 'X25519', 'use' => 'enc', 'kid' => 'kid-x25519', 'x' => 'AAAA'];
    $jwks['keys'][] = ['kty' => 'RSA', 'kid' => 'kid-broken'];
    $provider = $this->provider($this->client([new Response(200, [], json_encode($jwks))]), NULL, 12000000);

    $keys = $provider->getKeySet(self::JWKS_URI);
    $this->assertSame(['kid-rs256'], array_keys($keys));
  }

  /**
   * A key set without any usable key is rejected.
   *
   * @covers ::getKeySet
   */
  public function testKeySetWithoutUsableKeyIsRejected(): void {
    $jwks = ['keys' => [['kty' => 'OKP', 'crv' => 'X25519', 'kid' => 'kid-x25519', 'x' => 'AAAA']]];
    $provider = $this->provider($this->client([new Response(200, [], json_encode($jwks))]), NULL, 12500000);

    $this->expectException(JwksException::class);
    $provider->getKeySet(self::JWKS_URI);
  }

  /**
   * Stale keys are used up to the stale limit, then never again.
   *
   * @param array $cache_data
   *   The cache entry, without "jwks".
   * @param int $age
   *   Seconds since the last successful fetch.
   * @param bool $expected
   *   Whether the stale keys are still served.
   *
   * @covers ::getKeySet
   * @covers ::staleLimit
   * @dataProvider providerStaleLimit
   */
  public function testStaleLimit(array $cache_data, int $age, bool $expected): void {
    $now = 13000000;
    $client = $this->client([
      new ConnectException('Connection timed out', new Request('GET', self::JWKS_URI)),
    ]);
    $provider = $this->provider(
      $client,
      ['jwks' => $this->generateJwks('kid-stale'), 'fetched' => $now - $age, 'attempted' => $now - $age] + $cache_data,
      $now,
    );

    if (!$expected) {
      $this->expectException(JwksException::class);
    }
    $this->assertArrayHasKey('kid-stale', $provider->getKeySet(self::JWKS_URI));
  }

  /**
   * Data provider for testStaleLimit().
   *
   * @return array
   *   Test cases: cache entry, age, whether the stale keys are served.
   */
  public static function providerStaleLimit(): array {
    return [
      'no max-age, within 24 hours' => [[], 86399, TRUE],
      'no max-age, after 24 hours' => [[], 86400, FALSE],
      'max-age of 2 days, after 24 hours' => [['max_age' => 172800], 86400, TRUE],
      'max-age of 2 days, after 2 days' => [['max_age' => 172800], 172800, FALSE],
      'max-age of a year, within 7 days' => [['max_age' => 31536000], 604799, TRUE],
      'max-age of a year, after 7 days' => [['max_age' => 31536000], 604800, FALSE],
      'max-age below the cache time, within the cache time' => [['max_age' => 60], 21599, TRUE],
      'max-age below the cache time, after the cache time' => [['max_age' => 60], 21600, FALSE],
    ];
  }

  /**
   * Within the refresh rate limit, keys past the stale limit are not served.
   *
   * @covers ::getKeySet
   */
  public function testRateLimitedStaleKeysPastLimitAreNotServed(): void {
    $now = 13500000;
    $provider = $this->provider(
      $this->client([]),
      ['jwks' => $this->generateJwks('kid-stale'), 'fetched' => $now - 86400, 'attempted' => $now - 10],
      $now,
    );

    $this->expectException(JwksException::class);
    $provider->getKeySet(self::JWKS_URI);
  }

  /**
   * A positive "max-age" is stored with the key set; other values are not.
   *
   * @param string $cache_control
   *   The Cache-Control header of the response.
   * @param int|null $expected
   *   The stored "max_age".
   *
   * @covers ::getKeySet
   * @covers ::fetch
   * @dataProvider providerMaxAge
   */
  public function testMaxAgeIsStored(string $cache_control, ?int $expected): void {
    $client = $this->client([new Response(200, ['Cache-Control' => $cache_control], json_encode($this->generateJwks('kid-1')))]);
    $this->provider($client, NULL, 14000000)->getKeySet(self::JWKS_URI);
    $this->assertSame($expected, $this->cacheWrites[0]['max_age']);
  }

  /**
   * Data provider for testMaxAgeIsStored().
   *
   * @return array
   *   Test cases: Cache-Control header, stored "max_age".
   */
  public static function providerMaxAge(): array {
    return [
      'max-age' => ['public, max-age=172800', 172800],
      'quoted max-age' => ['max-age="3600"', 3600],
      'no max-age' => ['no-cache, no-store', NULL],
      'zero max-age' => ['max-age=0', NULL],
      's-maxage only' => ['s-maxage=3600', NULL],
      'no header' => ['', NULL],
    ];
  }

  /**
   * Builds a provider wired with the given client, cache data and clock.
   *
   * @param \GuzzleHttp\Client $client
   *   The HTTP client the factory hands back.
   * @param array|null $cache_data
   *   The stored cache payload, or NULL for a cache miss.
   * @param int $now
   *   The request time.
   *
   * @return \Drupal\openid_connect\OpenIDConnectJwksProvider
   *   The provider under test.
   */
  protected function provider(Client $client, ?array $cache_data, int $now): OpenIDConnectJwksProvider {
    $factory = $this->createMock(ClientFactory::class);
    $factory->method('fromOptions')->willReturn($client);
    return new OpenIDConnectJwksProvider(
      $factory,
      $this->cache($cache_data),
      $this->time($now),
      $this->loggerFactory(),
    );
  }

  /**
   * Builds a real Guzzle client backed by a mock handler queue.
   *
   * @param array $queue
   *   Queued responses and/or exceptions.
   *
   * @return \GuzzleHttp\Client
   *   The client.
   */
  protected function client(array $queue): Client {
    return new Client(['handler' => HandlerStack::create(new MockHandler($queue))]);
  }

  /**
   * Builds a cache mock that returns the given data and records writes.
   *
   * @param array|null $data
   *   The stored payload, or NULL for a miss.
   *
   * @return \Drupal\Core\Cache\CacheBackendInterface
   *   The cache mock.
   */
  protected function cache(?array $data): CacheBackendInterface {
    $cache = $this->createMock(CacheBackendInterface::class);
    if ($data === NULL) {
      $cache->method('get')->willReturn(FALSE);
    }
    else {
      $item = new \stdClass();
      $item->data = $data;
      $cache->method('get')->willReturn($item);
    }
    $cache->method('set')->willReturnCallback(function (string $cid, $value): void {
      $this->cacheWrites[] = $value;
    });
    return $cache;
  }

  /**
   * Builds a time mock pinned to a request time.
   */
  protected function time(int $now): TimeInterface {
    $time = $this->createMock(TimeInterface::class);
    $time->method('getRequestTime')->willReturn($now);
    return $time;
  }

  /**
   * Builds a logger factory returning a dummy channel.
   */
  protected function loggerFactory(): LoggerChannelFactoryInterface {
    $factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $factory->method('get')->willReturn($this->createMock(LoggerChannelInterface::class));
    return $factory;
  }

  /**
   * Generates a one-key RSA JWKS document with a fresh key pair.
   *
   * @param string $kid
   *   The key id.
   * @param string|null $alg
   *   The "alg" member, or NULL to omit it.
   *
   * @return array
   *   A decoded JWKS document.
   */
  protected function generateJwks(string $kid, ?string $alg = 'RS256'): array {
    $resource = openssl_pkey_new([
      'private_key_bits' => 2048,
      'private_key_type' => OPENSSL_KEYTYPE_RSA,
    ]);
    $details = openssl_pkey_get_details($resource);
    $jwk = [
      'kty' => 'RSA',
      'use' => 'sig',
      'kid' => $kid,
      'n' => $this->base64url($details['rsa']['n']),
      'e' => $this->base64url($details['rsa']['e']),
    ];
    if ($alg !== NULL) {
      $jwk['alg'] = $alg;
    }
    return ['keys' => [$jwk]];
  }

  /**
   * Base64url-encodes raw bytes (no padding).
   */
  protected function base64url(string $bytes): string {
    return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
  }

}
