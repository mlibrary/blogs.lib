<?php

declare(strict_types=1);

namespace Drupal\Tests\openid_connect\Kernel;

use Drupal\Core\Logger\RfcLoggerTrait;
use Drupal\Core\Logger\RfcLogLevel;
use Drupal\Core\Render\RenderContext;
use Drupal\Core\Routing\RouteObjectInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\language\Plugin\LanguageNegotiation\LanguageNegotiationUrl;
use Drupal\openid_connect\Controller\OpenIDConnectRedirectController;
use Drupal\openid_connect\Entity\OpenIDConnectClientEntity;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Routing\Route;

/**
 * Kernel test for OpenIDConnectSession::getRedirectLocation().
 *
 * @coversDefaultClass \Drupal\openid_connect\OpenIDConnectSession
 * @group openid_connect
 *
 * @see https://www.drupal.org/project/openid_connect/issues/3478572
 */
class GetRedirectLocationTest extends KernelTestBase implements LoggerInterface {

  use RfcLoggerTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'externalauth',
    'file',
    'language',
    'openid_connect',
    'system',
    'user',
  ];

  /**
   * The messages logged to the openid_connect channel.
   *
   * @var array
   */
  protected array $logMessages = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['system', 'language', 'openid_connect']);
    $this->installSchema('user', ['users_data']);
    $this->container->get('logger.factory')->addLogger($this);
  }

  /**
   * {@inheritdoc}
   */
  public function log($level, string|\Stringable $message, array $context = []): void {
    if ($context['channel'] === 'openid_connect') {
      $this->logMessages[] = [
        'level' => $level,
        'message' => strtr((string) $message, $context),
      ];
    }
  }

  /**
   * Stores a destination in the session using the raw session keys.
   */
  private function setSessionDestination(string $destination, string $langcode = 'en'): void {
    $session = $this->container->get('session');
    $session->set('openid_connect_destination', $destination);
    $session->set('openid_connect_langcode', $langcode);
  }

  /**
   * Enables domain-based language negotiation for English and German.
   */
  private function enableDomainNegotiation(): void {
    ConfigurableLanguage::createFromLangcode('de')->save();
    $this->config('language.negotiation')
      ->set('url.source', LanguageNegotiationUrl::CONFIG_DOMAIN)
      ->set('url.domains', [
        'en' => 'example.com',
        'de' => 'de.example.com',
      ])
      ->save();

    // The language path processor is registered once the site has more than
    // one language.
    $this->container->get('kernel')->rebuildContainer();
    $this->container->get('logger.factory')->addLogger($this);
  }

  /**
   * A relative path in the session produces an internal Url.
   *
   * @covers ::getRedirectLocation
   */
  public function testRelativeDestinationReturnsInternalUrl(): void {
    $this->setSessionDestination('some/page');

    $url = $this->container->get('openid_connect.session')->getRedirectLocation();

    $this->assertFalse($url->isExternal());
    $this->assertSame('base:some/page', $url->getUri());
  }

  /**
   * A leading slash on a relative destination is stripped.
   *
   * @covers ::getRedirectLocation
   */
  public function testLeadingSlashIsStrippedFromRelativeDestination(): void {
    $this->setSessionDestination('/some/page');

    $url = $this->container->get('openid_connect.session')->getRedirectLocation();

    $this->assertFalse($url->isExternal());
    $this->assertSame('base:some/page', $url->getUri());
  }

  /**
   * With no session destination, the redirect_login config value is used.
   *
   * @covers ::getRedirectLocation
   */
  public function testNoSessionDestinationFallsBackToRedirectLoginConfig(): void {
    // Default config: redirect_login = 'user'.
    $url = $this->container->get('openid_connect.session')->getRedirectLocation();

    $this->assertTrue($url->isRouted());
    $this->assertSame('user.page', $url->getRouteName());
  }

  /**
   * A non-default redirect_login value is honored when the session is empty.
   *
   * @covers ::getRedirectLocation
   */
  public function testRedirectLoginConfigOverridesDefaultFallback(): void {
    $this->config('openid_connect.settings')
      ->set('redirect_login', 'my/custom/landing')
      ->save();

    $url = $this->container->get('openid_connect.session')->getRedirectLocation();

    $this->assertFalse($url->isExternal());
    $this->assertSame('base:my/custom/landing', $url->getUri());
  }

  /**
   * An absolute URL on the current host is returned unchanged.
   *
   * @covers ::getRedirectLocation
   */
  public function testAbsoluteLocalUrlIsReturnedDirectly(): void {
    $this->container->get('router.request_context')
      ->setCompleteBaseUrl('http://example.com');

    $this->setSessionDestination('http://example.com/some/page');

    $url = $this->container->get('openid_connect.session')->getRedirectLocation();

    $this->assertTrue($url->isExternal());
    $this->assertSame('http://example.com/some/page', $url->getUri());
    $this->assertSame([], $this->logMessages);
  }

  /**
   * An absolute URL on a foreign host falls back to the front page.
   *
   * @covers ::getRedirectLocation
   */
  public function testAbsoluteForeignUrlFallsBackToFrontPage(): void {
    $this->container->get('router.request_context')
      ->setCompleteBaseUrl('http://mysite.example.com');

    $this->setSessionDestination('http://evil.example.com/steal-credentials');

    $url = $this->container->get('openid_connect.session')->getRedirectLocation();

    $this->assertTrue($url->isRouted());
    $this->assertSame('<front>', $url->getRouteName());
    $this->assertSame([
      [
        'level' => RfcLogLevel::WARNING,
        'message' => 'Potential open relay detected. External destination http://evil.example.com/steal-credentials is not local to this site.',
      ],
    ], $this->logMessages);
  }

  /**
   * An external URL without a host falls back to the front page.
   *
   * @covers ::getRedirectLocation
   */
  public function testExternalUrlWithoutHostFallsBackToFrontPage(): void {
    $this->setSessionDestination('mailto:user@example.com');

    $url = $this->container->get('openid_connect.session')->getRedirectLocation();

    $this->assertSame('<front>', $url->getRouteName());
    $this->assertCount(1, $this->logMessages);
  }

  /**
   * An absolute destination saved by domain negotiation round-trips.
   *
   * The request host (localhost) does not match a language domain. The URL
   * generator then builds the destination on the English domain, so
   * saveDestination() stores an absolute URL.
   *
   * @covers ::saveDestination
   * @covers ::getRedirectLocation
   */
  public function testDomainNegotiationDestinationRoundTrip(): void {
    $this->enableDomainNegotiation();
    $request = Request::create('/some/page');
    $request->attributes->set(RouteObjectInterface::ROUTE_NAME, 'test.some_page');
    $request->attributes->set(RouteObjectInterface::ROUTE_OBJECT, new Route('/some/page'));
    $request->setSession($this->container->get('session'));
    $this->container->get('request_stack')->push($request);
    $session = $this->container->get('openid_connect.session');

    $session->saveDestination();
    $destination = $this->container->get('session')->get('openid_connect_destination');
    $this->assertSame('http://example.com/some/page', $destination);

    $url = $session->getRedirectLocation();

    $this->assertTrue($url->isExternal());
    $this->assertSame($destination, $url->getUri());
    $this->assertSame([], $this->logMessages);
  }

  /**
   * A destination on the domain of the saved language is accepted.
   *
   * @covers ::getRedirectLocation
   */
  public function testDomainNegotiationOtherLanguageDomain(): void {
    $this->enableDomainNegotiation();
    $this->setSessionDestination('http://de.example.com/some/page', 'de');

    $url = $this->container->get('openid_connect.session')->getRedirectLocation();

    $this->assertTrue($url->isExternal());
    $this->assertSame('http://de.example.com/some/page', $url->getUri());
    $this->assertSame([], $this->logMessages);
  }

  /**
   * A destination on a host that is not a language domain is rejected.
   *
   * @covers ::getRedirectLocation
   */
  public function testDomainNegotiationUnknownDomain(): void {
    $this->enableDomainNegotiation();
    $this->setSessionDestination('http://fr.example.com/some/page', 'de');

    $url = $this->container->get('openid_connect.session')->getRedirectLocation();

    $this->assertSame('<front>', $url->getRouteName());
    $this->assertCount(1, $this->logMessages);
  }

  /**
   * The controller redirect to a language domain passes core's subscriber.
   *
   * The callback request is on localhost. The destination is on the German
   * domain. RedirectResponseSubscriber returns HTTP 400 for a plain
   * RedirectResponse to another host.
   *
   * @covers \Drupal\openid_connect\Controller\OpenIDConnectRedirectController::authenticate
   */
  public function testDomainNegotiationControllerRedirect(): void {
    $this->enableDomainNegotiation();
    $client = $this->createClient();
    $this->setSessionDestination('http://de.example.com/some/page', 'de');
    $request = $this->pushErrorCallbackRequest();
    $controller = $this->container->get('class_resolver')
      ->getInstanceFromDefinition(OpenIDConnectRedirectController::class);

    $response = $this->dispatchResponse($request, $controller->authenticate($client));

    $this->assertSame(302, $response->getStatusCode());
    $this->assertSame('http://de.example.com/some/page', $response->headers->get('Location'));

    // A plain redirect to the same location is rejected.
    $response = $this->dispatchResponse($request, new RedirectResponse('http://de.example.com/some/page'));
    $this->assertSame(400, $response->getStatusCode());
  }

  /**
   * The controller does not leak cache metadata into the render context.
   *
   * @param bool $domain_negotiation
   *   Whether to redirect to a language domain.
   *
   * @covers \Drupal\openid_connect\Controller\OpenIDConnectRedirectController::authenticate
   * @covers ::getRedirectLocation
   *
   * @dataProvider providerControllerRedirectNoLeakedMetadata
   */
  public function testControllerRedirectNoLeakedMetadata(bool $domain_negotiation): void {
    if ($domain_negotiation) {
      $this->enableDomainNegotiation();
      $this->setSessionDestination('http://de.example.com/some/page', 'de');
    }
    // Without a saved destination, the redirect goes to the routed
    // redirect_login default, "user".
    $client = $this->createClient();
    $this->pushErrorCallbackRequest();
    $controller = $this->container->get('class_resolver')
      ->getInstanceFromDefinition(OpenIDConnectRedirectController::class);
    $context = new RenderContext();

    $response = $this->container->get('renderer')->executeInRenderContext(
      $context,
      fn () => $controller->authenticate($client),
    );

    $this->assertTrue($context->isEmpty());
    $this->assertSame(0, $response->getCacheableMetadata()->getCacheMaxAge());
  }

  /**
   * Data provider for testControllerRedirectNoLeakedMetadata().
   */
  public static function providerControllerRedirectNoLeakedMetadata(): array {
    return [
      'routed default' => [FALSE],
      'language domain' => [TRUE],
    ];
  }

  /**
   * Creates the generic client used by the controller tests.
   */
  private function createClient(): OpenIDConnectClientEntity {
    $client = OpenIDConnectClientEntity::create([
      'id' => 'generic',
      'label' => 'Generic',
      'plugin' => 'generic',
      'settings' => [
        'client_id' => 'client_id',
        'client_secret' => 'client_secret',
        'authorization_endpoint' => 'https://idp.example.org/authorize',
        'token_endpoint' => 'https://idp.example.org/token',
      ],
    ]);
    $client->save();
    return $client;
  }

  /**
   * Pushes an error callback request onto the request stack.
   *
   * An error callback skips the token request and still redirects.
   */
  private function pushErrorCallbackRequest(): Request {
    $request = Request::create('/openid-connect/generic', 'GET', ['error' => 'consent_required']);
    $request->setSession($this->container->get('session'));
    $this->container->get('request_stack')->push($request);
    return $request;
  }

  /**
   * Runs a response through core's redirect response subscriber.
   */
  private function dispatchResponse(Request $request, Response $response): Response {
    $event = new ResponseEvent(
      $this->container->get('http_kernel'),
      $request,
      HttpKernelInterface::MAIN_REQUEST,
      $response,
    );
    $this->container->get('redirect_response_subscriber')->checkRedirectUrl($event);
    return $event->getResponse();
  }

}
