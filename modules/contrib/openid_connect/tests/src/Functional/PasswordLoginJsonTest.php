<?php

declare(strict_types=1);

namespace Drupal\Tests\openid_connect\Functional;

use Drupal\Core\Url;
use Drupal\Tests\BrowserTestBase;
use Drupal\user\Controller\UserAuthenticationController;
use Drupal\user\UserInterface;
use GuzzleHttp\Cookie\CookieJar;

/**
 * Tests core JSON login against the user_login_display setting.
 *
 * @group openid_connect
 */
class PasswordLoginJsonTest extends BrowserTestBase {

  use OpenIdClientTestTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'openid_connect',
  ];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * A user with a local password.
   */
  protected UserInterface $account;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->createTestClient('test', 'Test OIDC Client');
    $this->account = $this->drupalCreateUser();
  }

  /**
   * JSON login works when the setting does not force the provider login.
   *
   * @dataProvider providerNonForcingDisplay
   */
  public function testJsonLoginAllowed(string $display): void {
    $this->setLoginDisplay($display);
    $this->assertJsonLoginSucceeds();
  }

  /**
   * Data provider for testJsonLoginAllowed().
   *
   * @return array<string, array{string}>
   *   The display settings that leave password login available.
   */
  public static function providerNonForcingDisplay(): array {
    return [
      'hidden' => ['hidden'],
      'above' => ['above'],
      'below' => ['below'],
      'replace' => ['replace'],
    ];
  }

  /**
   * Force replace denies JSON login, and the check follows the setting.
   */
  public function testForceReplaceDeniesJsonLogin(): void {
    $this->setLoginDisplay('replace');
    $this->assertJsonLoginSucceeds();

    // No cache rebuild between changes: the check must read config per
    // request.
    $this->setLoginDisplay('force_replace');
    $this->assertJsonLoginDenied();

    $this->setLoginDisplay('replace');
    $this->assertJsonLoginSucceeds();
  }

  /**
   * The showcore parameter does not reopen password login under force replace.
   */
  public function testShowcoreDoesNotOverrideForceReplace(): void {
    $this->setLoginDisplay('replace');
    $this->assertJsonLoginSucceeds(['showcore' => '1']);

    $this->setLoginDisplay('force_replace');
    $this->assertJsonLoginDenied(['showcore' => '1']);

    $this->drupalGet('user/login', ['query' => ['showcore' => '1']]);
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->elementExists('css', 'form#openid-connect-login-form');
    $this->assertSession()->elementNotExists('css', 'form#user-login-form');
    $this->assertSession()->fieldNotExists('pass');
  }

  /**
   * Asserts an anonymous JSON login succeeds and creates a session.
   *
   * @param array<string, string> $query
   *   Extra query parameters for the login request.
   */
  protected function assertJsonLoginSucceeds(array $query = []): void {
    [$response, $loginStatus] = $this->attemptJsonLogin($query);
    $body = (string) $response->getBody();
    $this->assertSame(200, $response->getStatusCode(), $body);
    $this->assertEquals($this->account->id(), json_decode($body, TRUE)['current_user']['uid']);
    $this->assertSame(UserAuthenticationController::LOGGED_IN, $loginStatus);
  }

  /**
   * Asserts an anonymous JSON login is denied by the Force replace setting.
   *
   * @param array<string, string> $query
   *   Extra query parameters for the login request.
   */
  protected function assertJsonLoginDenied(array $query = []): void {
    [$response, $loginStatus] = $this->attemptJsonLogin($query);
    $body = (string) $response->getBody();
    $this->assertSame(403, $response->getStatusCode(), $body);
    // Tells this denial apart from core's anonymous-only requirement.
    $this->assertStringContainsString('Force replace', $body);
    $this->assertSame(UserAuthenticationController::LOGGED_OUT, $loginStatus);
  }

  /**
   * Logs in over JSON from a new session, then reads that session's status.
   *
   * @param array<string, string> $query
   *   Extra query parameters for the login request.
   *
   * @return array{\Psr\Http\Message\ResponseInterface, string}
   *   The login response and the login_status value for the same session.
   */
  protected function attemptJsonLogin(array $query = []): array {
    $jar = new CookieJar();
    $client = $this->getHttpClient();

    $loginUrl = Url::fromRoute('user.login.http', [], ['query' => ['_format' => 'json'] + $query, 'absolute' => TRUE]);
    $response = $client->request('POST', $loginUrl->toString(), [
      'body' => json_encode([
        'name' => $this->account->getAccountName(),
        'pass' => $this->account->passRaw,
      ]),
      'headers' => ['Accept' => 'application/json'],
      'http_errors' => FALSE,
      'cookies' => $jar,
    ]);

    $statusUrl = Url::fromRoute('user.login_status.http', [], ['query' => ['_format' => 'json'], 'absolute' => TRUE]);
    $status = $client->request('GET', $statusUrl->toString(), [
      'http_errors' => FALSE,
      'cookies' => $jar,
    ]);
    $this->assertSame(200, $status->getStatusCode());

    return [$response, (string) json_decode((string) $status->getBody())];
  }

  /**
   * Sets the user_login_display setting.
   */
  protected function setLoginDisplay(string $display): void {
    $this->config('openid_connect.settings')
      ->set('user_login_display', $display)
      ->save();
  }

}
