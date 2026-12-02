<?php

declare(strict_types=1);

namespace Drupal\Tests\openid_connect\Functional;

use Drupal\Component\Utility\DeprecationHelper;
use Drupal\Core\Test\AssertMailTrait;
use Drupal\Core\Url;
use Drupal\Tests\BrowserTestBase;
use Drupal\user\OneTimeAuthentication;
use Drupal\user\UserInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * Tests the password reset HTTP route for connected accounts.
 *
 * The 'user.pass.http' route sends the password reset email without going
 * through the password reset form validation, so a connected account could
 * receive a one-time login link and bypass the external provider. The route
 * accepts JSON even without the serialization module. A blocked request must
 * get the same response as an unknown account, so the route does not reveal
 * which accounts exist or are connected.
 *
 * @group openid_connect
 */
class UserPassHttpTest extends BrowserTestBase {

  use AssertMailTrait;
  use OpenIdClientTestTrait;

  const CLIENT_LABEL = 'Test OIDC Client';

  const CLIENT_ID = 'test_oidc_client';

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'openid_connect',
    'externalauth',
  ];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->createTestClient(self::CLIENT_ID, self::CLIENT_LABEL);
  }

  /**
   * Connect an account to the test client.
   *
   * @param \Drupal\user\UserInterface $account
   *   The account to connect.
   */
  protected function connectAccount(UserInterface $account): void {
    \Drupal::service('externalauth.authmap')->save(
      $account,
      sprintf('openid_connect.%s', self::CLIENT_ID),
      $this->randomMachineName()
    );
  }

  /**
   * Request a password reset email via the HTTP route.
   *
   * @param array $credentials
   *   The request body, keyed by 'name' or 'mail'.
   *
   * @return \Psr\Http\Message\ResponseInterface
   *   The response.
   */
  protected function requestPasswordReset(array $credentials): ResponseInterface {
    $url = Url::fromRoute('user.pass.http', [], ['query' => ['_format' => 'json']]);
    $response = $this->getHttpClient()->post($url->setAbsolute()->toString(), [
      'json' => $credentials,
      'http_errors' => FALSE,
    ]);
    $this->container->get('state')->resetCache();

    return $response;
  }

  /**
   * Assert a response matches core's response for an unknown account.
   *
   * Core responds with an empty 200 whether or not the account exists, so the
   * response must not reveal that an account is connected either.
   *
   * @param \Psr\Http\Message\ResponseInterface $response
   *   The response.
   */
  protected function assertSameAsUnknownAccount(ResponseInterface $response): void {
    $unknown = $this->requestPasswordReset(['mail' => $this->randomMachineName() . '@example.com']);
    $this->assertSame(200, $unknown->getStatusCode());
    $this->assertSame($unknown->getStatusCode(), $response->getStatusCode());
    $this->assertSame((string) $unknown->getBody(), (string) $response->getBody());
  }

  /**
   * A connected account cannot request a password reset email by mail.
   */
  public function testConnectedAccountByEmail(): void {
    $account = $this->createUser([]);
    $this->connectAccount($account);

    $response = $this->requestPasswordReset(['mail' => $account->getEmail()]);
    $this->assertCount(0, $this->getMails(['id' => 'user_password_reset']));
    $this->assertSameAsUnknownAccount($response);
  }

  /**
   * A connected account cannot request a password reset email by username.
   */
  public function testConnectedAccountByUsername(): void {
    $account = $this->createUser([]);
    $this->connectAccount($account);

    $response = $this->requestPasswordReset(['name' => $account->getAccountName()]);
    $this->assertCount(0, $this->getMails(['id' => 'user_password_reset']));
    $this->assertSameAsUnknownAccount($response);
  }

  /**
   * A one-time login link does not let a connected account set a password.
   *
   * The link logs the user in without going through the external provider,
   * but the password field on the account form stays hidden.
   */
  public function testOneTimeLoginLinkHidesPasswordField(): void {
    $account = $this->createUser([]);
    $this->connectAccount($account);

    $url = DeprecationHelper::backwardsCompatibleCall(
      \Drupal::VERSION,
      '11.4',
      fn () => \Drupal::service(OneTimeAuthentication::class)->generateOneTimeLoginUrl($account, immediate: TRUE)->toString(),
      fn () => user_pass_reset_url($account) . '/login',
    );
    $this->drupalGet($url);
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->addressEquals($account->toUrl('edit-form'));
    $this->assertSession()->fieldExists('mail');
    $this->assertSession()->fieldNotExists('pass[pass1]');
    $this->assertSession()->fieldNotExists('current_pass');
  }

  /**
   * An account with no connected provider can request a password reset email.
   */
  public function testUnconnectedAccount(): void {
    $account = $this->createUser([]);

    $this->assertSame(200, $this->requestPasswordReset(['mail' => $account->getEmail()])->getStatusCode());
    $this->assertCount(1, $this->getMails(['id' => 'user_password_reset']));
  }

  /**
   * A connected account holding the password permission can request a reset.
   */
  public function testConnectedAccountWithPasswordPermission(): void {
    $account = $this->createUser(['openid connect set own password']);
    $this->connectAccount($account);

    $this->assertSame(200, $this->requestPasswordReset(['mail' => $account->getEmail()])->getStatusCode());
    $this->assertCount(1, $this->getMails(['id' => 'user_password_reset']));
  }

}
