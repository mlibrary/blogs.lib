<?php

declare(strict_types=1);

namespace Drupal\Tests\openid_connect\Kernel;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Utility\Crypt;
use Drupal\Core\Site\Settings;
use Drupal\KernelTests\KernelTestBase;
use Drupal\openid_connect\Service\LogoutStateToken;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the signed logout destination sent in the "state" parameter.
 *
 * @see https://www.drupal.org/project/openid_connect/issues/3291799
 *
 * @coversDefaultClass \Drupal\openid_connect\Service\LogoutStateToken
 * @group openid_connect
 */
#[RunTestsInSeparateProcesses]
class LogoutStateTokenTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'externalauth',
    'file',
    'openid_connect',
    'system',
    'user',
  ];

  /**
   * The request time used by the service.
   */
  protected int $now = 1700000000;

  /**
   * Returns the service with a controllable clock.
   */
  protected function getStateToken(): LogoutStateToken {
    $time = $this->createMock(TimeInterface::class);
    $time->method('getRequestTime')->willReturnCallback(fn() => $this->now);
    return new LogoutStateToken($this->container->get('private_key'), $time);
  }

  /**
   * Tests that a local destination survives the round trip.
   *
   * @covers ::create
   * @covers ::getDestination
   * @dataProvider providerLocalDestinations
   */
  public function testRoundTrip(string $destination): void {
    $token = $this->getStateToken();
    $state = $token->create($destination);
    $this->assertIsString($state);
    $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+$/', $state);
    $this->assertSame($destination, $token->getDestination($state));
  }

  /**
   * Data provider for testRoundTrip().
   */
  public static function providerLocalDestinations(): array {
    return [
      'absolute path' => ['/node/1'],
      'legacy internal path' => ['node/1'],
      'query and fragment' => ['/user/password?name=a&b=c#top'],
    ];
  }

  /**
   * Tests that destinations off the site are refused.
   *
   * @covers ::create
   * @dataProvider providerExternalDestinations
   */
  public function testExternalDestination(string $destination): void {
    $this->assertNull($this->getStateToken()->create($destination));
  }

  /**
   * Tests that a destination that is not valid UTF-8 is refused.
   *
   * JSON cannot hold it, so creating the token must not throw. This guards
   * against changes to UrlHelper::isExternal(), which refuses it today.
   *
   * @covers ::create
   */
  public function testInvalidUtf8Destination(): void {
    $this->assertNull($this->getStateToken()->create("/node/\xFF"));
  }

  /**
   * Tests that a signed destination off the site is refused on return.
   *
   * @covers ::getDestination
   * @dataProvider providerExternalDestinations
   */
  public function testSignedExternalDestination(string $destination): void {
    $state = $this->signPayload(['d' => $destination, 'e' => $this->now + 60]);
    $this->assertNull($this->getStateToken()->getDestination($state));
  }

  /**
   * Data provider for destinations that leave the site.
   */
  public static function providerExternalDestinations(): array {
    return [
      'empty' => [''],
      'absolute URL' => ['https://example.com/'],
      'protocol relative' => ['//example.com'],
      'backslash' => ['/\\example.com'],
      'two backslashes' => ['\\\\example.com'],
    ];
  }

  /**
   * Tests that an expired token is refused.
   *
   * @covers ::getDestination
   */
  public function testExpired(): void {
    $token = $this->getStateToken();
    $state = $token->create('/node/1');

    $this->now += LogoutStateToken::LIFETIME;
    $this->assertSame('/node/1', $token->getDestination($state));

    $this->now++;
    $this->assertNull($token->getDestination($state));
  }

  /**
   * Tests that changed or malformed tokens are refused.
   *
   * @covers ::getDestination
   */
  public function testTampered(): void {
    $token = $this->getStateToken();
    [$payload, $signature] = explode('.', $token->create('/node/1'));

    $other_payload = rtrim(strtr(base64_encode(json_encode(['d' => '/admin', 'e' => $this->now + 60])), '+/', '-_'), '=');
    $this->assertNull($token->getDestination($other_payload . '.' . $signature), 'Changed payload');
    $this->assertNull($token->getDestination($payload . '.' . strrev($signature)), 'Changed signature');
    $this->assertNull($token->getDestination($payload), 'No signature');
    $this->assertNull($token->getDestination($payload . '.' . $signature . '.x'), 'Extra part');
    $this->assertNull($token->getDestination(''), 'Empty');

    // A valid signature with the wrong key.
    $wrong_key = Crypt::hmacBase64('openid_connect_logout:' . $payload, 'wrong');
    $this->assertNull($token->getDestination($payload . '.' . $wrong_key), 'Wrong key');

    // A valid signature over data of the wrong shape.
    $this->assertNull($token->getDestination($this->signPayload(['d' => '/node/1'])), 'No expiry');
    $this->assertNull($token->getDestination($this->signPayload(['d' => ['/node/1'], 'e' => $this->now + 60])), 'Array destination');
    $this->assertNull($token->getDestination($this->signPayload('not json')), 'Not JSON');
  }

  /**
   * Builds a token with a valid signature for arbitrary data.
   *
   * @param array|string $data
   *   The data to encode. A string is used as the raw payload content.
   */
  protected function signPayload(array|string $data): string {
    $json = is_array($data) ? json_encode($data) : $data;
    $payload = rtrim(strtr(base64_encode($json), '+/', '-_'), '=');
    $key = $this->container->get('private_key')->get() . Settings::getHashSalt();
    return $payload . '.' . Crypt::hmacBase64('openid_connect_logout:' . $payload, $key);
  }

}
