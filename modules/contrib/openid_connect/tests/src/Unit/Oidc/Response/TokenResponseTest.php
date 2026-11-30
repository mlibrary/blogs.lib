<?php

declare(strict_types=1);

namespace Drupal\Tests\openid_connect\Unit\Oidc\Response;

use Drupal\openid_connect\Oidc\Response\TokenResponse;
use Drupal\openid_connect\OpenIDConnectClientEntityInterface;
use Drupal\Tests\UnitTestCase;

/**
 * @coversDefaultClass \Drupal\openid_connect\Oidc\Response\TokenResponse
 * @group openid_connect
 */
class TokenResponseTest extends UnitTestCase {

  /**
   * Tests the raw id_token is returned only when it is a string.
   *
   * A non-string id_token must read as missing, so that a strict
   * verification policy denies the login instead of passing it to the
   * validator.
   *
   * @param array $tokens
   *   The tokens as returned by retrieveTokens().
   * @param string|null $expected
   *   The expected raw id_token.
   *
   * @covers ::getRawIdToken
   * @dataProvider providerRawIdToken
   */
  public function testGetRawIdToken(array $tokens, ?string $expected): void {
    $response = new TokenResponse($this->createMock(OpenIDConnectClientEntityInterface::class), $tokens);
    $this->assertSame($expected, $response->getRawIdToken());
  }

  /**
   * Data provider for testGetRawIdToken().
   *
   * @return array
   *   Test cases: tokens, expected raw id_token.
   */
  public static function providerRawIdToken(): array {
    return [
      'string' => [['id_token' => 'header.payload.signature', 'access_token' => 'opaque'], 'header.payload.signature'],
      'missing' => [['access_token' => 'opaque'], NULL],
      'null' => [['id_token' => NULL], NULL],
      'array' => [['id_token' => ['sub' => 'some-sub']], NULL],
      'integer' => [['id_token' => 12345], NULL],
    ];
  }

  /**
   * Tests the tokens are kept as given and the provider is the client ID.
   *
   * @covers ::__construct
   * @covers ::getProviderId
   */
  public function testTokensAndProviderId(): void {
    $client = $this->createMock(OpenIDConnectClientEntityInterface::class);
    $client->method('id')->willReturn('generic');
    $tokens = [
      'id_token' => 'header.payload.signature',
      'access_token' => 'opaque',
      'refresh_token' => FALSE,
      'expire' => 1700000000,
    ];

    $response = new TokenResponse($client, $tokens);

    $this->assertSame($client, $response->client);
    $this->assertSame($tokens, $response->tokens);
    $this->assertSame('generic', $response->getProviderId());
  }

}
