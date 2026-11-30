<?php

declare(strict_types=1);

namespace Drupal\Tests\openid_connect\Unit;

use Drupal\openid_connect\OpenIDConnectSessionInterface;
use Drupal\openid_connect\OpenIDConnectStateToken;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\MockObject\MockObject;

/**
 * Test the OpenIDConnectStateToken class.
 *
 * @coversDefaultClass \Drupal\openid_connect\OpenIDConnectStateToken
 * @group openid_connect
 */
class OpenIDConnectStateTokenTest extends UnitTestCase {

  /**
   * Mock of the openid_connect.state_token service.
   *
   * @var \Drupal\openid_connect\OpenIDConnectStateToken
   */
  protected OpenIDConnectStateToken $stateTokenService;

  /**
   * A mock of the openid_connect.session service.
   */
  protected OpenIDConnectSessionInterface&MockObject $session;

  /**
   * The state token created for these tests.
   *
   * @var string
   */
  protected string $stateToken;

  /**
   * {@inheritDoc}
   */
  protected function setUp(): void {
    parent::setUp();

    // Mock the 'openid_connect.session' service.
    $this->session = $this->createMock(OpenIDConnectSessionInterface::class);

    $this->stateTokenService = new OpenIDConnectStateToken($this->session);

    // Set the state token and save the results.
    $this->stateToken = $this->stateTokenService->generateToken();
  }

  /**
   * Test the state tokens.
   *
   * @runInSeparateProcess
   */
  public function testConfirm(): void {
    $random = $this->randomMachineName();
    $this->session->expects($this->atLeast(2))
      ->method('retrieveStateToken')
      ->willReturnOnConsecutiveCalls($this->stateToken, $random, '');

    // Confirm the session matches the state token variable.
    $confirmResultTrue = $this->stateTokenService->confirm($this->stateToken);
    $this->assertEquals(TRUE, $confirmResultTrue);

    // Change the session variable.
    $this->session->saveStateToken($random);
    $confirmResultFalse = $this->stateTokenService->confirm($this->stateToken);

    // Assert the expected value no longer matches the session.
    $this->assertEquals(FALSE, $confirmResultFalse);

    // Check the state token.
    $confirmResultEmpty = $this->stateTokenService->confirm($this->stateToken);

    // Assert the session global does not contain the state token.
    $this->assertEquals(FALSE, $confirmResultEmpty);
  }

  /**
   * A new state token discards the nonce of an earlier flow.
   *
   * @covers ::generateToken
   */
  public function testGenerateTokenClearsNonce(): void {
    $session = $this->createMock(OpenIDConnectSessionInterface::class);
    $session->expects($this->once())->method('saveStateToken');
    $session->expects($this->once())
      ->method('retrieveNonce')
      ->with(TRUE);

    (new OpenIDConnectStateToken($session))->generateToken();
  }

  /**
   * Each nonce is random and saved in the session.
   *
   * @covers ::generateNonce
   */
  public function testGenerateNonce(): void {
    $saved = [];
    $session = $this->createMock(OpenIDConnectSessionInterface::class);
    $session->expects($this->exactly(2))
      ->method('saveNonce')
      ->willReturnCallback(function (string $nonce) use (&$saved): void {
        $saved[] = $nonce;
      });
    $service = new OpenIDConnectStateToken($session);

    $first = $service->generateNonce();
    $second = $service->generateNonce();

    $this->assertSame([$first, $second], $saved);
    $this->assertNotSame($first, $second);
    $this->assertGreaterThanOrEqual(32, strlen($first));
  }

}
