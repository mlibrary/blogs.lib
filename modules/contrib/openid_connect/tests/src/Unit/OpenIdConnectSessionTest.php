<?php

declare(strict_types=1);

namespace Drupal\Tests\openid_connect\Unit;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Language\LanguageInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Routing\RedirectDestinationInterface;
use Drupal\Core\Routing\RequestContext;
use Drupal\Core\Routing\UrlGeneratorInterface;
use Drupal\openid_connect\OpenIDConnectSession;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

/**
 * @coversDefaultClass \Drupal\openid_connect\OpenIDConnectSession
 * @group openid_connect
 */
class OpenIdConnectSessionTest extends UnitTestCase {

  /**
   * Create a test path for testing.
   */
  const TEST_PATH = '/test/path/1';

  /**
   * The user login path for testing.
   */
  const TEST_USER_PATH = '/user/login';

  /**
   * A query string to test with.
   */
  const TEST_QUERY = 'sport=baseball&team=reds';

  /**
   * A mock of the config.factory service.
   */
  protected ConfigFactoryInterface&MockObject $configFactory;

  /**
   * A mock of the redirect.destination service.
   */
  protected RedirectDestinationInterface&MockObject $redirectDestination;

  /**
   * A mock of the session service.
   */
  protected SessionInterface&MockObject $session;

  /**
   * A mock of the language manager service.
   */
  protected LanguageManagerInterface&MockObject $languageManager;

  /**
   * Mock the url generator service.
   */
  protected UrlGeneratorInterface&MockObject $urlGenerator;

  /**
   * Mock the logger.factory service.
   */
  protected LoggerChannelFactoryInterface&MockObject $loggerFactory;

  /**
   * Mock logger channel returned by the logger factory.
   */
  protected LoggerInterface&MockObject $logger;

  /**
   * Mock the router.request_context service.
   */
  protected RequestContext&MockObject $requestContext;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    // Mock the configuration factory service.
    $this->configFactory = $this->createMock(ConfigFactoryInterface::class);
    // Mock the 'redirect.destination' service.
    $this->redirectDestination = $this->createMock(RedirectDestinationInterface::class);
    // Mock the 'session' service.
    $this->session = $this->createMock(SessionInterface::class);
    // Mock the 'language_manager' service.
    $this->languageManager = $this->createMock(LanguageManagerInterface::class);

    $this->loggerFactory = $this->createMock(LoggerChannelFactoryInterface::class);
    $this->logger = $this->createMock(LoggerInterface::class);
    $this->loggerFactory->expects($this->once())
      ->method('get')
      ->with('openid_connect')
      ->willReturn($this->logger);
    $this->requestContext = $this->createMock(RequestContext::class);
    // Mock the url generator service.
    $this->urlGenerator = $this->createMock(UrlGeneratorInterface::class);

    $container = new ContainerBuilder();
    $container->set('url_generator', $this->urlGenerator);
    \Drupal::setContainer($container);
  }

  /**
   * Test the saveDestination method.
   */
  public function testSaveDestination(): void {

    $this->urlGenerator->expects($this->once())
      ->method('generateFromRoute')
      ->with('user.login', [], [], FALSE)
      ->willReturn('/user/login');

    // Get the expected destination.
    $expectedDestination = self::TEST_PATH . '?' . self::TEST_QUERY;

    // Mock the get method for the 'redirect.destination' service.
    $this->redirectDestination->expects($this->once())
      ->method('get')
      ->willReturn($expectedDestination);

    // Mock the get method for the 'session' service.
    $this->session->expects($this->exactly(2))
      ->method('get')
      ->willReturnOnConsecutiveCalls($expectedDestination, 'und');

    $language = $this->createMock(LanguageInterface::class);
    $language->expects($this->once())
      ->method('getId')
      ->willReturn('und');

    $this->languageManager->expects($this->once())
      ->method('getCurrentLanguage')
      ->willReturn($language);

    // Create a new OpenIDConnectSession class.
    $session = new OpenIDConnectSession(
      $this->configFactory,
      $this->redirectDestination,
      $this->session,
      $this->languageManager,
      $this->loggerFactory,
      $this->requestContext
    );

    // Call the saveDestination() method.
    $session->saveDestination();

    // Call the retrieveDestination method.
    $reflection = new \ReflectionClass($session);
    $method = $reflection->getMethod('retrieveDestination');
    $destination = $method->invoke($session);

    // Assert the destination matches our expectation.
    $this->assertEquals($destination,
      ['destination' => $expectedDestination, 'langcode' => 'und']
    );
  }

  /**
   * Test the saveDestination() method with the /user/login path.
   */
  public function testSaveDestinationUserPath(): void {
    $this->urlGenerator->expects($this->once())
      ->method('generateFromRoute')
      ->with('user.login', [], [], FALSE)
      ->willReturn('/user/login');

    // Setup our expected results.
    $expectedDestination = 'user';

    $immutableConfig = $this
      ->createMock(ImmutableConfig::class);

    $this->configFactory->expects($this->once())
      ->method('get')
      ->with('openid_connect.settings')
      ->willReturn($immutableConfig);

    // Mock the get method with the user login path.
    $this->redirectDestination->expects($this->once())
      ->method('get')
      ->willReturn(self::TEST_USER_PATH);

    // Mock the get method for the 'session' service.
    $this->session->expects($this->exactly(2))
      ->method('get')
      ->willReturnOnConsecutiveCalls($expectedDestination, 'und');

    $language = $this->createMock(LanguageInterface::class);
    $language->expects($this->once())
      ->method('getId')
      ->willReturn('und');

    $this->languageManager->expects($this->once())
      ->method('getCurrentLanguage')
      ->willReturn($language);

    // Create a class to test with.
    $session = new OpenIDConnectSession(
      $this->configFactory,
      $this->redirectDestination,
      $this->session,
      $this->languageManager,
      $this->loggerFactory,
      $this->requestContext,
    );

    // Call the saveDestination method.
    $session->saveDestination();

    // Call the retrieveDestination method.
    $reflection = new \ReflectionClass($session);
    $method = $reflection->getMethod('retrieveDestination');
    $destination = $method->invoke($session);

    // Assert the destination matches our expectations.
    $this->assertEquals($destination,
      ['destination' => $expectedDestination, 'langcode' => 'und']
    );
  }

  /**
   * Test the retrieveRefreshToken method.
   *
   * @param bool $clear
   *   Whether to clear the token.
   *
   * @dataProvider dataProviderForRetrievalMethods
   */
  public function testRetrieveRefreshToken(bool $clear = TRUE): void {
    $token = $this->randomString();
    $this->session->expects($this->once())
      ->method('get')
      ->with('openid_connect_refresh')
      ->willReturn($token);

    if ($clear) {
      $this->session->expects($this->once())
        ->method('remove')
        ->with('openid_connect_refresh');
    }

    $session = new OpenIDConnectSession(
      $this->configFactory,
      $this->redirectDestination,
      $this->session,
      $this->languageManager,
      $this->loggerFactory,
      $this->requestContext,
    );

    $this->assertEquals($token, $session->retrieveRefreshToken($clear));
  }

  /**
   * Test the retrieveExpireToken method.
   *
   * @param bool $clear
   *   Whether to clear the token.
   *
   * @dataProvider dataProviderForRetrievalMethods
   */
  public function testRetrieveExpireToken(bool $clear = TRUE): void {
    $token = time() + 3600;
    $this->session->expects($this->once())
      ->method('get')
      ->with('openid_connect_expire')
      ->willReturn($token);

    if ($clear) {
      $this->session->expects($this->once())
        ->method('remove')
        ->with('openid_connect_expire');
    }

    $session = new OpenIDConnectSession(
      $this->configFactory,
      $this->redirectDestination,
      $this->session,
      $this->languageManager,
      $this->loggerFactory,
      $this->requestContext,
    );

    $this->assertEquals($token, $session->retrieveExpireToken($clear));
  }

  /**
   * Test the retrieveClientName method.
   *
   * @param bool $clear
   *   Whether to clear the client name.
   *
   * @dataProvider dataProviderForRetrievalMethods
   */
  public function testRetrieveClientName(bool $clear = TRUE): void {
    $client_name = $this->randomString();
    $this->session->expects($this->once())
      ->method('get')
      ->with('openid_connect_client_name')
      ->willReturn($client_name);

    if ($clear) {
      $this->session->expects($this->once())
        ->method('remove')
        ->with('openid_connect_client_name');
    }
    else {
      $this->session->expects($this->never())
        ->method('remove');
    }

    $session = new OpenIDConnectSession($this->configFactory, $this->redirectDestination, $this->session, $this->languageManager, $this->loggerFactory, $this->requestContext);

    $this->assertEquals($client_name, $session->retrieveClientName($clear));
  }

  /**
   * Test the retrieveDestination method.
   *
   * @return array
   *   An array of test cases.
   */
  public static function dataProviderForRetrievalMethods(): array {
    return [
      'Clear the value' => [TRUE],
      'Do not clear the value' => [FALSE],
    ];
  }

  /**
   * Test the saveRefreshToken method.
   */
  public function testSaveRefreshToken(): void {
    $token = $this->randomString();
    $this->session->expects($this->once())
      ->method('set')
      ->with('openid_connect_refresh', $token);

    $session = new OpenIDConnectSession(
      $this->configFactory,
      $this->redirectDestination,
      $this->session,
      $this->languageManager,
      $this->loggerFactory,
      $this->requestContext,
    );

    $session->saveRefreshToken($token);
  }

  /**
   * Test the saveExpireToken method.
   */
  public function testSaveExpireToken(): void {
    $token = time() + 3600;
    $this->session->expects($this->once())
      ->method('set')
      ->with('openid_connect_expire', $token);

    $session = new OpenIDConnectSession(
      $this->configFactory,
      $this->redirectDestination,
      $this->session,
      $this->languageManager,
      $this->loggerFactory,
      $this->requestContext,
    );

    $session->saveExpireToken($token);
  }

  /**
   * Test the saveClientName method.
   */
  public function testSaveClientName(): void {
    $client_name = $this->randomString();
    $this->session->expects($this->once())
      ->method('set')
      ->with('openid_connect_client_name', $client_name);

    $session = new OpenIDConnectSession($this->configFactory, $this->redirectDestination, $this->session, $this->languageManager, $this->loggerFactory, $this->requestContext);

    $session->saveClientName($client_name);
  }

  /**
   * Test the retrieveNonce method.
   *
   * @param bool $clear
   *   Whether to clear the nonce.
   *
   * @dataProvider dataProviderForRetrievalMethods
   */
  public function testRetrieveNonce(bool $clear = TRUE): void {
    $nonce = $this->randomString();
    $this->session->expects($this->once())
      ->method('get')
      ->with('openid_connect_nonce')
      ->willReturn($nonce);

    $this->session->expects($clear ? $this->once() : $this->never())
      ->method('remove')
      ->with('openid_connect_nonce');

    $session = new OpenIDConnectSession(
      $this->configFactory,
      $this->redirectDestination,
      $this->session,
      $this->languageManager,
      $this->loggerFactory,
      $this->requestContext,
    );

    $this->assertEquals($nonce, $session->retrieveNonce($clear));
  }

  /**
   * Test the saveNonce method.
   */
  public function testSaveNonce(): void {
    $nonce = $this->randomString();
    $this->session->expects($this->once())
      ->method('set')
      ->with('openid_connect_nonce', $nonce);

    $session = new OpenIDConnectSession(
      $this->configFactory,
      $this->redirectDestination,
      $this->session,
      $this->languageManager,
      $this->loggerFactory,
      $this->requestContext,
    );

    $session->saveNonce($nonce);
  }

}
