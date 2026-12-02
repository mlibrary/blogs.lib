<?php

declare(strict_types=1);

namespace Drupal\Tests\openid_connect\Unit;

use Drupal\Component\Serialization\Json;
use Drupal\Component\Utility\EmailValidator;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\EntityTypeRepositoryInterface;
use Drupal\Core\Extension\ModuleHandler;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Image\ImageFactory;
use Drupal\Core\Image\ImageInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Core\Messenger\MessengerInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\externalauth\AuthmapInterface;
use Drupal\externalauth\Exception\ExternalAuthRegisterException;
use Drupal\externalauth\ExternalAuthInterface;
use Drupal\file\Entity\File;
use Drupal\file\FileRepositoryInterface;
use Drupal\openid_connect\Exception\IdTokenValidationException;
use Drupal\openid_connect\IdTokenVerificationPolicy;
use Drupal\openid_connect\OpenIDConnect;
use Drupal\openid_connect\OpenIDConnectClientEntityInterface;
use Drupal\openid_connect\OpenIDConnectIdTokenValidatorInterface;
use Drupal\openid_connect\OpenIDConnectSessionInterface;
use Drupal\openid_connect\Plugin\OpenIDConnectClientInterface;
use Drupal\Tests\UnitTestCase;
use Drupal\TestTools\Random;
use Drupal\user\Entity\User;
use Drupal\user\UserDataInterface;
use Drupal\user\UserInterface;
use GuzzleHttp\ClientInterface;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;
use Psr\Log\InvalidArgumentException;

/**
 * Provides tests for the OpenID Connect module.
 *
 * @coversDefaultClass \Drupal\openid_connect\OpenIDConnect
 * @group openid_connect
 */
class OpenIDConnectTest extends UnitTestCase {

  /**
   * Mock of the config factory.
   */
  protected ConfigFactoryInterface&MockObject $configFactory;

  /**
   * Mock of the external authmap service.
   */
  protected AuthmapInterface&MockObject $authmap;

  /**
   * Mock of the externalAuth service.
   */
  protected ExternalAuthInterface&MockObject $externalAuth;

  /**
   * Mock of the entity_type.manager service.
   */
  protected EntityTypeManagerInterface&MockObject $entityTypeManager;

  /**
   * Mock of the entity field manager service.
   */
  protected EntityFieldManagerInterface&MockObject $entityFieldManager;

  /**
   * Mock of the account_proxy service.
   */
  protected AccountProxyInterface&MockObject $currentUser;

  /**
   * Mock of the user data interface.
   */
  protected UserDataInterface&MockObject $userData;

  /**
   * Mock of the email validator.
   */
  protected EmailValidator&MockObject $emailValidator;

  /**
   * Mock of the messenger service.
   */
  protected MessengerInterface&MockObject $messenger;

  /**
   * Mock of the module handler service.
   */
  protected ModuleHandler&MockObject $moduleHandler;

  /**
   * Mock of the logger interface.
   */
  protected LoggerChannelFactoryInterface&MockObject $logger;

  /**
   * The OpenIDConnect class being tested.
   *
   * @var \Drupal\openid_connect\OpenIDConnect
   */
  protected OpenIDConnect $openIdConnect;

  /**
   * Mock of the userStorageInterface.
   */
  protected EntityStorageInterface&MockObject $userStorage;

  /**
   * Mock of the open id connect logger.
   */
  protected LoggerChannelInterface&MockObject $oidcLogger;

  /**
   * Mock of the FileSystemInterface.
   */
  protected FileSystemInterface&MockObject $fileSystem;

  /**
   * Mock of the OpenIDConnectSessionInterface.
   */
  protected OpenIDConnectSessionInterface&MockObject $session;

  /**
   * Mock of the file.repository service.
   */
  protected FileRepositoryInterface&MockObject $fileRepository;

  /**
   * Mock of the http_client service.
   */
  protected ClientInterface&MockObject $httpClient;

  /**
   * Mock of the image.factory service.
   */
  protected ImageFactory&MockObject $imageFactory;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $oldFileMock = $this->createMock(File::class);
    $oldFileMock->expects($this->any())
      ->method('id')
      ->willReturn(123);

    require_once 'UserPasswordFixture.php';

    // Mock the config_factory service.
    $this->configFactory = $this
      ->createMock(ConfigFactoryInterface::class);

    // Mock the external authMap service.
    $this->authmap = $this
      ->createMock(AuthmapInterface::class);

    // Mock the externalAuth connect service.
    $this->externalAuth = $this
      ->createMock(ExternalAuthInterface::class);

    /** @phpstan-ignore drupal.entityStoragePropertyAssignment */
    $this->userStorage = $this
      ->createMock(EntityStorageInterface::class);

    // Mock the entity type manager service.
    $this->entityTypeManager = $this
      ->createMock(EntityTypeManagerInterface::class);

    $this->entityTypeManager->expects($this->any())
      ->method('getStorage')
      ->with('user')
      ->willReturn($this->userStorage);

    $this->entityFieldManager = $this
      ->createMock(EntityFieldManagerInterface::class);

    $this->currentUser = $this
      ->createMock(AccountProxyInterface::class);

    $this->userData = $this
      ->createMock(UserDataInterface::class);

    $this->emailValidator = $this->createMock(EmailValidator::class);

    $this->messenger = $this
      ->createMock(MessengerInterface::class);

    $this->moduleHandler = $this
      ->createMock(ModuleHandler::class);

    $this->logger = $this
      ->createMock(LoggerChannelFactoryInterface::class);

    $this->oidcLogger = $this
      ->createMock(LoggerChannelInterface::class);

    $this->logger->expects($this->atLeastOnce())
      ->method('get')
      ->with('openid_connect')
      ->willReturn($this->oidcLogger);

    $this->fileSystem = $this
      ->createMock(FileSystemInterface::class);

    $this->session = $this
      ->createMock(OpenIDConnectSessionInterface::class);

    $this->fileRepository = $this->createMock(FileRepositoryInterface::class);

    $this->httpClient = $this->createMock(ClientInterface::class);

    $this->imageFactory = $this->createMock(ImageFactory::class);

    $container = new ContainerBuilder();
    $container->set('string_translation', $this->getStringTranslationStub());
    $container->set('entity_type.repository', $this->createMock(EntityTypeRepositoryInterface::class));
    $container->set('entity_type.manager', $this->createMock(EntityTypeManagerInterface::class));
    \Drupal::setContainer($container);

    $this->openIdConnect = new OpenIDConnect(
      $this->configFactory,
      $this->authmap,
      $this->externalAuth,
      $this->entityTypeManager,
      $this->entityFieldManager,
      $this->currentUser,
      $this->userData,
      $this->emailValidator,
      $this->messenger,
      $this->moduleHandler,
      $this->logger,
      $this->fileSystem,
      $this->session,
      $this->fileRepository,
      $this->httpClient,
      $this->imageFactory,
    );
  }

  /**
   * Test for the userPropertiesIgnore method.
   */
  public function testUserPropertiesIgnore(): void {
    $defaultPropertiesIgnore = [
      'uid',
      'uuid',
      'langcode',
      'preferred_langcode',
      'preferred_admin_langcode',
      'name',
      'pass',
      'mail',
      'status',
      'created',
      'changed',
      'access',
      'login',
      'init',
      'roles',
      'default_langcode',
    ];
    $expectedResults = array_combine($defaultPropertiesIgnore, $defaultPropertiesIgnore);

    $this->moduleHandler->expects($this->once())
      ->method('alter')
      ->with(
        'openid_connect_user_properties_ignore',
        $defaultPropertiesIgnore,
        []
      );

    $actualPropertiesIgnored = $this->openIdConnect->userPropertiesIgnore([]);

    $this->assertEquals($expectedResults, $actualPropertiesIgnored);
  }

  /**
   * Test for the hasSetPassword method.
   *
   * @param bool $hasPermission
   *   Whether the account should have the correct permission
   *   to change their own password.
   * @param array $connectedAccounts
   *   The connected accounts array from the authMap method.
   * @param bool $expectedResult
   *   The result expected.
   *
   * @dataProvider dataProviderForHasSetPasswordAccess
   */
  public function testHasSetPasswordAccess(
    bool $hasPermission,
    array $connectedAccounts,
    bool $expectedResult,
  ): void {
    $this->currentUser->expects($this->once())
      ->method('hasPermission')
      ->with('openid connect set own password')
      ->willReturn($hasPermission);

    if (!$hasPermission) {
      $this->currentUser->expects($this->once())
        ->method('id')
        ->willReturn(3);

      $this->authmap->expects($this->once())
        ->method('getAll')
        ->willReturn($connectedAccounts);
    }

    $actualResult = $this->openIdConnect->hasSetPasswordAccess($this->currentUser);

    $this->assertEquals($expectedResult, $actualResult);
  }

  /**
   * Data provider for the testHasSetPasswordAccess method.
   *
   * @return array|array[]
   *   Data provider parameters for the testHasSetPassword() method.
   */
  public static function dataProviderForHasSetPasswordAccess(): array {
    $connectedAccounts = [
      Random::machineName() => 'sub',
    ];

    return [
      [FALSE, [], TRUE],
      [TRUE, [], TRUE],
      [TRUE, [], TRUE],
      [FALSE, [], TRUE],
      [FALSE, $connectedAccounts, FALSE],
      [TRUE, $connectedAccounts, TRUE],
      [TRUE, $connectedAccounts, TRUE],
      [FALSE, $connectedAccounts, FALSE],
    ];
  }

  /**
   * Test for the createUser method.
   *
   * @param string $sub
   *   The sub to use.
   * @param array $userinfo
   *   The userinfo array containing the email key.
   * @param string $client_name
   *   The client name for the user.
   * @param int $status
   *   The user status.
   * @param bool $duplicate
   *   Whether to test a duplicate username.
   *
   * @dataProvider dataProviderForCreateUser
   */
  public function testCreateUser(
    string $sub,
    array $userinfo,
    string $client_name,
    int $status,
    bool $duplicate,
  ): void {
    // Mock the expected username.
    $expectedUserName = 'oidc_' . $client_name . '_' . md5($sub);

    // If the preferred username is defined, use it instead.
    if (array_key_exists('preferred_username', $userinfo)) {
      $expectedUserName = trim($userinfo['preferred_username']);
    }

    // If the name key exists, use it.
    if (array_key_exists('name', $userinfo)) {
      $expectedUserName = trim($userinfo['name']);
    }

    $expectedAccountArray = [
      'name' => ($duplicate ? "{$expectedUserName}_1" : $expectedUserName),
      'mail' => $userinfo['email'],
      'init' => $userinfo['email'],
      'status' => $status,
    ];

    // Mock the user account to be created.
    $account = $this
      ->createMock(UserInterface::class);

    $temp_account = $this
      ->createMock(UserInterface::class);
    $this->userStorage->expects($this->exactly(1))
      ->method('create')
      ->willReturn($temp_account);

    $this->externalAuth->expects($this->once())
      ->method('register')
      ->with($sub, 'openid_connect.' . $client_name, $expectedAccountArray)
      ->willReturn($account);

    if ($duplicate) {
      $this->userStorage->expects($this->exactly(2))
        ->method('loadByProperties')
        ->willReturnMap([
          [['name' => $expectedUserName], [$account]],
          [['name' => "{$expectedUserName}_1"], []],
        ]);
    }
    else {
      $this->userStorage->expects($this->once())
        ->method('loadByProperties')
        ->with(['name' => $expectedUserName])
        ->willReturn([]);
    }

    $actualResult = $this->openIdConnect
      ->createUser($sub, $userinfo, $client_name, $status);

    $this->assertInstanceOf('\Drupal\user\UserInterface', $actualResult);
  }

  /**
   * Data provider for the testCreateUser method.
   *
   * @return array|array[]
   *   The parameters to pass to testCreateUser().
   */
  public static function dataProviderForCreateUser(): array {
    return [
      [Random::machineName(), ['email' => 'test@123.com'], '', 0, FALSE],
      [Random::machineName(),
        [
          'email' => 'test@test123.com',
          'name' => Random::machineName(),
        ], Random::machineName(), 1, FALSE,
      ],
      [Random::machineName(),
        [
          'email' => 'test@test456.com',
          'preferred_username' => Random::machineName(),
        ], Random::machineName(), 1, TRUE,
      ],
    ];
  }

  /**
   * Test coverage for the completeAuthorization() method.
   *
   * @param bool $authenticated
   *   Should the user be authenticated.
   * @param string $destination
   *   Destination string.
   * @param array $tokens
   *   Tokens array.
   * @param array|string $userData
   *   The user data.
   * @param array $userInfo
   *   The user info array.
   * @param bool $preAuthorize
   *   Whether to pre-authorize or not.
   * @param bool $accountExists
   *   Does the account already exist.
   * @param bool|null $expectedResult
   *   The expected return value, or NULL when an exception is expected.
   * @param bool $expectedBlocked
   *   Whether the authorization is expected to fail on a blocked account.
   *
   * @dataProvider dataProviderForCompleteAuthorization
   * @runInSeparateProcess
   */
  public function testCompleteAuthorization(
    bool $authenticated,
    string $destination,
    array $tokens,
    $userData,
    array $userInfo,
    bool $preAuthorize,
    bool $accountExists,
    ?bool $expectedResult,
    bool $expectedBlocked,
  ): void {
    $clientId = $this->randomMachineName();

    $this->currentUser->expects($this->once())
      ->method('isAuthenticated')
      ->willReturn($authenticated);

    $client = $this->createMock(OpenIDConnectClientInterface::class);
    $clientEntity = $this->createMock(OpenIDConnectClientEntityInterface::class);

    if ($authenticated) {
      $this->expectException('RuntimeException');
    }
    else {
      $client->expects($this->once())
        ->method('usesUserInfo')
        ->willReturn(TRUE);

      $client->expects($this->once())
        ->method('retrieveUserInfo')
        ->with($tokens['access_token'])
        ->willReturn($userInfo);

      $clientEntity->expects($this->any())
        ->method('getPlugin')
        ->willReturn($client);

      $clientEntity->expects($this->any())
        ->method('id')
        ->willReturn($clientId);

      if ($accountExists) {
        if (!$preAuthorize) {
          $moduleHandlerResults = [1, 2, FALSE];
        }
        else {
          $returnedAccount = $this
            ->createMock(UserInterface::class);

          if (!empty($userInfo['blocked'])) {
            $returnedAccount->expects($this->once())
              ->method('isBlocked')
              ->willReturn(TRUE);

            $this->messenger->expects($this->once())
              ->method('addError');
            $this->messenger->expects($this->never())
              ->method('addMessage');
          }

          $moduleHandlerResults = [$returnedAccount];
        }

        // A userinfo "sub" that differs from the id_token "sub" denies the
        // login before the alter hook runs.
        $subjectMismatch = isset($userInfo['sub']) && $userInfo['sub'] == 'TESTING';
        $this->moduleHandler->expects($subjectMismatch ? $this->never() : $this->once())
          ->method('alter')
          ->with(
            'openid_connect_userinfo',
            $userInfo,
            [
              'tokens' => $tokens,
              'plugin_id' => $clientId,
              'user_data' => $userData,
              'id_token_verified' => FALSE,
              'id_token_policy' => NULL,
            ]
          );

        if (empty($userData) && empty($userInfo)) {
          $this->oidcLogger->expects($this->once())
            ->method('error')
            ->with(
              'No user information provided by @provider',
              ['@provider' => $clientId]
            );
        }

        if (!empty($userInfo) && empty($userInfo['email'])) {
          $this->oidcLogger->expects($this->once())
            ->method('error')
            ->with(
              'No email address provided by @provider',
              ['@provider' => $clientId]
            );
        }

        if ($subjectMismatch) {
          $this->oidcLogger->expects($this->once())
            ->method('error')
            ->with(
              'Login denied for @provider: the userinfo "sub" does not match the id_token "sub".',
              ['@provider' => $clientId]
            );
        }
        elseif (!empty($userInfo['sub'])) {
          $account = $this->createMock(UserInterface::class);
          $account->method('id')->willReturn(1234);
          $account->method('isNew')->willReturn(FALSE);

          $this->externalAuth->expects($this->once())
            ->method('load')
            ->willReturn($account);

          $this->moduleHandler->expects($this->any())
            ->method('invokeAll')
            ->willReturnCallback(fn($parameter) => match ($parameter) {
              'openid_connect_pre_authorize' => $moduleHandlerResults,
              'openid_connect_userinfo_save' => TRUE,
              'openid_connect_post_authorize' => TRUE,
            });

          if ($preAuthorize) {
            $this->entityFieldManager->expects($this->once())
              ->method('getFieldDefinitions')
              ->with('user', 'user')
              ->willReturn(['mail' => 'mail']);

            $immutableConfig = $this
              ->createMock(ImmutableConfig::class);

            $immutableConfig->expects($this->atLeastOnce())
              ->method('get')
              ->willReturnMap([
                ['always_save_userinfo', TRUE],
                ['userinfo_mappings', ['mail', 'name']],
              ]);

            $this->configFactory->expects($this->atLeastOnce())
              ->method('get')
              ->with('openid_connect.settings')
              ->willReturn($immutableConfig);
          }
        }
      }
      else {
        $account = FALSE;

        $this->externalAuth->expects($this->once())
          ->method('load')
          ->willReturn($account);

        $this->moduleHandler->expects($this->any())
          ->method('invokeAll')
          ->willReturnMap([
            ['openid_connect_pre_authorize', []],
            ['openid_connect_userinfo_save', TRUE],
          ]);

        if ($userInfo['email'] === 'invalid') {
          $this->messenger->expects($this->once())
            ->method('addError');
        }
        else {
          $this->emailValidator->expects($this->once())
            ->method('isValid')
            ->with($userInfo['email'])
            ->willReturn(TRUE);

          if ($userInfo['email'] === 'duplicate@valid.com') {
            $account = $this
              ->createMock(UserInterface::class);
            $account->method('getEmail')
              ->willReturn($userInfo['email']);

            $this->userStorage->expects($this->once())
              ->method('loadByProperties')
              ->with(['mail' => $userInfo['email']])
              ->willReturn([$account]);

            $immutableConfig = $this
              ->createMock(ImmutableConfig::class);

            $immutableConfig->expects($this->once())
              ->method('get')
              ->with('connect_existing_users')
              ->willReturn(FALSE);

            $this->configFactory->expects($this->once())
              ->method('get')
              ->with('openid_connect.settings')
              ->willReturn($immutableConfig);

            $this->messenger->expects($this->once())
              ->method('addError');
          }
          elseif ($userInfo['email'] === 'connect@valid.com') {
            $this->entityFieldManager->expects($this->any())
              ->method('getFieldDefinitions')
              ->with('user', 'user')
              ->willReturn(['mail' => 'mail']);

            $context = [
              'tokens' => $tokens,
              'plugin_id' => $clientId,
              'user_data' => $userData,
              'id_token_verified' => FALSE,
              'id_token_policy' => NULL,
            ];

            $this->moduleHandler->expects($this->once())
              ->method('alter')
              ->with(
                'openid_connect_userinfo',
                $userInfo,
                $context
              );

            if (isset($userInfo['newAccount']) && $userInfo['newAccount']) {
              $account = FALSE;
            }
            else {
              $account = $this
                ->createMock(UserInterface::class);
              $account->method('getEmail')
                ->willReturn($userInfo['email']);

              if (isset($userInfo['blocked']) && $userInfo['blocked']) {
                $account->expects($this->once())
                  ->method('isBlocked')
                  ->willReturn(TRUE);

                // An existing account linked by email is not new, so the
                // blocked account message must be shown.
                $this->messenger->expects($this->once())
                  ->method('addError');
                $this->messenger->expects($this->never())
                  ->method('addMessage');
              }
            }

            if (isset($userInfo['newAccount']) && $userInfo['newAccount']) {
              $this->userStorage->expects($this->once())
                ->method('loadByProperties')
                ->with(['mail' => $userInfo['email']])
                ->willReturn(FALSE);
            }
            else {
              $this->userStorage->expects($this->once())
                ->method('loadByProperties')
                ->with(['mail' => $userInfo['email']])
                ->willReturn([$account]);
            }

            if (isset($userInfo['register'])) {
              switch ($userInfo['register']) {
                case 'admin_only':
                  if (empty($userInfo['registerOverride'])) {
                    $this->messenger->expects($this->once())
                      ->method('addError');
                  }
                  break;

                case 'visitors_admin_approval':
                  // Only the pending approval message is shown, not the
                  // blocked account error.
                  $this->messenger->expects($this->once())
                    ->method('addMessage');
                  $this->messenger->expects($this->never())
                    ->method('addError');
                  break;

              }
            }

            $ret = !(empty($userInfo['registerOverride']) && isset($userInfo['newAccount']) && $userInfo['newAccount']);

            $oidcImmutableConfig = $this->createMock(ImmutableConfig::class);
            $oidcImmutableConfig->expects($this->any())
              ->method('get')
              ->willReturnMap([
                ['connect_existing_users', $ret],
                ['override_registration_settings', $ret],
                ['userinfo_mappings', ['mail' => 'mail']],
              ]);

            $userImmutableConfig = $this->createMock(ImmutableConfig::class);
            $userImmutableConfig->expects($this->any())
              ->method('get')
              ->with('register')
              ->willReturn($userInfo['register'] ?? FALSE);

            $this->configFactory->expects($this->any())
              ->method('get')
              ->willReturnMap([
                ['openid_connect.settings', $oidcImmutableConfig],
                ['user.settings', $userImmutableConfig],
              ]);
          }
        }
      }
    }

    $oidcMock = $this->getMockBuilder(OpenIDConnect::class)
      ->setConstructorArgs([
        $this->configFactory,
        $this->authmap,
        $this->externalAuth,
        $this->entityTypeManager,
        $this->entityFieldManager,
        $this->currentUser,
        $this->userData,
        $this->emailValidator,
        $this->messenger,
        $this->moduleHandler,
        $this->logger,
        $this->fileSystem,
        $this->session,
        $this->fileRepository,
        $this->httpClient,
        $this->imageFactory,
      ])
      ->onlyMethods([
        'userPropertiesIgnore',
        'createUser',
      ])
      ->getMock();

    $oidcMock->method('userPropertiesIgnore')
      ->willReturn(['uid' => 'uid', 'name' => 'name']);

    // Accounts created under administrator approval are blocked.
    $createdAccount = $this->createMock(UserInterface::class);
    $createdAccount->method('isBlocked')
      ->willReturn(($userInfo['register'] ?? NULL) === 'visitors_admin_approval');

    $oidcMock->method('createUser')
      ->willReturn($createdAccount);

    $authorization = $oidcMock->completeAuthorization($clientEntity, $tokens);

    $this->assertSame($expectedResult, $authorization);
    $this->assertSame($expectedBlocked, $oidcMock->wasAuthorizationAccountBlocked());
  }

  /**
   * Data provider for the testCompleteAuthorization() method.
   *
   * @return array|array[]
   *   Test parameters to pass to testCompleteAuthorization().
   */
  public static function dataProviderForCompleteAuthorization(): array {
    $sub = Random::machineName();
    $user_data = ['sub' => $sub];
    $id_token = implode('.', [
      Random::machineName(),
      base64_encode(Json::encode($user_data)),
      Random::machineName(),
    ]);
    $tokens = [
      "id_token" => $id_token,
      "access_token" => Random::machineName(),
    ];

    return [
      [TRUE, '', [], [], [], FALSE, TRUE, NULL, FALSE],
      [FALSE, '', $tokens, $user_data, [], FALSE, TRUE, FALSE, FALSE],
      [FALSE, '', $tokens, $user_data, ['email' => ''], FALSE, TRUE, FALSE, FALSE],
      [FALSE, '', $tokens, $user_data,
        [
          'email' => 'test@test.com',
          'sub' => $sub,
        ], FALSE, TRUE, FALSE, FALSE,
      ],
      [FALSE, '', $tokens, $user_data,
        [
          'email' => 'test@test.com',
          'sub' => $sub,
        ], TRUE, TRUE, TRUE, FALSE,
      ],
      [FALSE, '', $tokens, $user_data,
        [
          'email' => 'invalid',
          'sub' => $sub,
        ], TRUE, FALSE, FALSE, FALSE,
      ],
      [FALSE, '', $tokens, $user_data,
        [
          'email' => 'duplicate@valid.com',
          'sub' => $sub,
        ], TRUE, FALSE, FALSE, FALSE,
      ],
      [FALSE, '', $tokens, $user_data,
        [
          'email' => 'connect@valid.com',
          'sub' => $sub,
        ], TRUE, FALSE, TRUE, FALSE,
      ],
      [FALSE, '', $tokens, $user_data,
        [
          'email' => 'connect@valid.com',
          'blocked' => TRUE,
          'sub' => $sub,
        ], TRUE, FALSE, FALSE, TRUE,
      ],
      [FALSE, '', $tokens, $user_data,
        [
          'email' => 'connect@valid.com',
          'blocked' => TRUE,
          'sub' => $sub,
        ], TRUE, TRUE, FALSE, TRUE,
      ],
      [FALSE, '', $tokens, $user_data,
        [
          'email' => 'connect@valid.com',
          'sub' => 'TESTING',
        ], TRUE, TRUE, FALSE, FALSE,
      ],
      [FALSE, '', $tokens, $user_data,
        [
          'email' => 'connect@valid.com',
          'newAccount' => TRUE,
          'register' => 'admin_only',
          'sub' => $sub,
        ], TRUE, FALSE, FALSE, FALSE,
      ],
      [FALSE, '', $tokens, $user_data,
        [
          'email' => 'connect@valid.com',
          'newAccount' => TRUE,
          'register' => 'visitors',
          'sub' => $sub,
        ], TRUE, FALSE, TRUE, FALSE,
      ],
      [FALSE, '', $tokens, $user_data,
        [
          'email' => 'connect@valid.com',
          'newAccount' => TRUE,
          'register' => 'visitors_admin_approval',
          'sub' => $sub,
        ], TRUE, FALSE, FALSE, TRUE,
      ],
      [FALSE, '', $tokens, $user_data,
        [
          'email' => 'connect@valid.com',
          'newAccount' => TRUE,
          'register' => 'admin_only',
          'registerOverride' => TRUE,
          'sub' => $sub,
        ], TRUE, FALSE, TRUE, FALSE,
      ],
    ];
  }

  /**
   * Tests the blocked account state is reset on every authorization.
   *
   * @covers ::completeAuthorization
   * @covers ::wasAuthorizationAccountBlocked
   */
  public function testWasAuthorizationAccountBlockedResets(): void {
    $clientId = $this->randomMachineName();
    $tokens = ['access_token' => $this->randomMachineName()];
    $blockedUserInfo = [
      'email' => 'blocked@valid.com',
      'sub' => $this->randomMachineName(),
    ];
    $noEmailUserInfo = [
      'sub' => $this->randomMachineName(),
    ];

    $this->currentUser->expects($this->exactly(4))
      ->method('isAuthenticated')
      ->willReturnOnConsecutiveCalls(FALSE, FALSE, FALSE, TRUE);

    $client = $this->createMock(OpenIDConnectClientInterface::class);
    $client->method('usesUserInfo')
      ->willReturn(TRUE);
    $client->expects($this->exactly(3))
      ->method('retrieveUserInfo')
      ->willReturnOnConsecutiveCalls($blockedUserInfo, $noEmailUserInfo, $blockedUserInfo);

    $clientEntity = $this->createMock(OpenIDConnectClientEntityInterface::class);
    $clientEntity->method('getPlugin')
      ->willReturn($client);
    $clientEntity->method('id')
      ->willReturn($clientId);

    $blockedAccount = $this->createMock(UserInterface::class);
    $blockedAccount->method('isBlocked')
      ->willReturn(TRUE);

    $this->externalAuth->expects($this->exactly(2))
      ->method('load')
      ->willReturn($blockedAccount);

    $this->moduleHandler->method('invokeAll')
      ->willReturn([]);

    $immutableConfig = $this->createMock(ImmutableConfig::class);
    $immutableConfig->method('get')
      ->willReturnMap([
        ['always_save_userinfo', FALSE],
      ]);
    $this->configFactory->method('get')
      ->with('openid_connect.settings')
      ->willReturn($immutableConfig);

    // Fails on a blocked account.
    $this->assertFalse($this->openIdConnect->completeAuthorization($clientEntity, $tokens));
    $this->assertTrue($this->openIdConnect->wasAuthorizationAccountBlocked());

    // Fails for another reason: no email address is provided.
    $this->assertFalse($this->openIdConnect->completeAuthorization($clientEntity, $tokens));
    $this->assertFalse($this->openIdConnect->wasAuthorizationAccountBlocked());

    // Fails on a blocked account again.
    $this->assertFalse($this->openIdConnect->completeAuthorization($clientEntity, $tokens));
    $this->assertTrue($this->openIdConnect->wasAuthorizationAccountBlocked());

    // Throws because a user is already logged in.
    try {
      $this->openIdConnect->completeAuthorization($clientEntity, $tokens);
      $this->fail('completeAuthorization() must throw when a user is logged in.');
    }
    catch (\RuntimeException $e) {
      $this->assertSame('User already logged in', $e->getMessage());
    }
    $this->assertFalse($this->openIdConnect->wasAuthorizationAccountBlocked());
  }

  /**
   * Tests that a rejected authmap write fails the authorization cleanly.
   *
   * Externalauth throws ExternalAuthRegisterException, for example for an
   * authname over 128 characters or a username that is already taken. It
   * extends \Exception, not \RuntimeException.
   *
   * @param string $scenario
   *   One of "register", "register_approval", "link_by_email" or "connect".
   * @param string $logMessage
   *   The start of the expected log message.
   *
   * @see https://www.drupal.org/project/openid_connect/issues/3627093
   *
   * @covers ::completeAuthorization
   * @covers ::connectCurrentUser
   * @dataProvider dataProviderForExternalAuthRegisterException
   */
  public function testExternalAuthRegisterException(string $scenario, string $logMessage): void {
    $clientId = 'test_client';
    $email = 'long-sub@example.com';
    $userInfo = [
      'sub' => str_repeat('a', 129),
      'email' => $email,
    ];
    $connect = $scenario === 'connect';
    $exception = new ExternalAuthRegisterException('The external authentication name exceeds the maximum length of 128 characters.');

    $this->currentUser->method('isAuthenticated')
      ->willReturn($connect);
    $this->currentUser->method('id')
      ->willReturn(5);

    $client = $this->createMock(OpenIDConnectClientInterface::class);
    $client->method('usesUserInfo')
      ->willReturn(TRUE);
    $client->method('retrieveUserInfo')
      ->willReturn($userInfo);

    $clientEntity = $this->createMock(OpenIDConnectClientEntityInterface::class);
    $clientEntity->method('getPlugin')
      ->willReturn($client);
    $clientEntity->method('id')
      ->willReturn($clientId);

    $this->externalAuth->method('load')
      ->willReturn(FALSE);
    $this->emailValidator->method('isValid')
      ->willReturn(TRUE);

    // The account linked to the sub. It must never be saved.
    $existing = $this->createMock(UserInterface::class);
    $existing->method('id')
      ->willReturn(5);
    $existing->method('getEmail')
      ->willReturn($email);
    $existing->expects($this->never())
      ->method('save');

    $this->userStorage->method('load')
      ->willReturn($existing);
    // Return the existing account only for the email lookup.
    $this->userStorage->method('loadByProperties')
      ->willReturnCallback(fn (array $values): array => $scenario === 'link_by_email' && isset($values['mail']) ? [$existing] : []);
    $this->userStorage->method('create')
      ->willReturn($this->createMock(UserInterface::class));

    if (in_array($scenario, ['register', 'register_approval'], TRUE)) {
      $this->externalAuth->expects($this->once())
        ->method('register')
        ->with($userInfo['sub'], 'openid_connect.' . $clientId)
        ->willThrowException($exception);
      $this->externalAuth->expects($this->never())
        ->method('linkExistingAccount');
    }
    else {
      $this->externalAuth->expects($this->once())
        ->method('linkExistingAccount')
        ->with($userInfo['sub'], 'openid_connect.' . $clientId, $existing)
        ->willThrowException($exception);
      $this->externalAuth->expects($this->never())
        ->method('register');
    }
    $this->externalAuth->expects($this->never())
      ->method('userLoginFinalize');
    $this->session->expects($this->never())
      ->method('saveAccessToken');
    // No "pending approval" message for an account that was not created.
    $this->messenger->expects($this->never())
      ->method('addMessage');

    $this->oidcLogger->expects($this->once())
      ->method('error')
      ->with(
        $this->stringStartsWith($logMessage),
        $this->callback(fn (array $variables): bool => $variables['@message'] === $exception->getMessage()),
      );

    // Record the hooks: only those that run before the authmap write may run.
    $hooks = [];
    $this->moduleHandler->method('invokeAll')
      ->willReturnCallback(function (string $hook) use (&$hooks): array {
        $hooks[] = $hook;
        return [];
      });
    $this->moduleHandler->method('alter')
      ->willReturnCallback(function (string $hook) use (&$hooks): void {
        $hooks[] = $hook;
      });

    $settings = $this->createMock(ImmutableConfig::class);
    $settings->method('get')
      ->willReturnMap([
        ['always_save_userinfo', TRUE],
        ['connect_existing_users', TRUE],
        ['override_registration_settings', FALSE],
      ]);
    $register = $scenario === 'register_approval'
      ? UserInterface::REGISTER_VISITORS_ADMINISTRATIVE_APPROVAL
      : UserInterface::REGISTER_VISITORS;
    $userSettings = $this->createMock(ImmutableConfig::class);
    $userSettings->method('get')
      ->willReturnMap([
        ['register', $register],
      ]);
    $this->configFactory->method('get')
      ->willReturnMap([
        ['openid_connect.settings', $settings],
        ['user.settings', $userSettings],
      ]);

    $tokens = ['access_token' => 'opaque-access-token'];
    $result = $connect
      ? $this->openIdConnect->connectCurrentUser($clientEntity, $tokens)
      : $this->openIdConnect->completeAuthorization($clientEntity, $tokens);

    $this->assertFalse($result);
    $this->assertSame(['openid_connect_userinfo', 'openid_connect_pre_authorize'], $hooks);
    $this->assertFalse($this->openIdConnect->wasAuthorizationAccountBlocked());
  }

  /**
   * Data provider for testExternalAuthRegisterException().
   *
   * @return array
   *   Test cases: scenario, start of the expected log message.
   */
  public static function dataProviderForExternalAuthRegisterException(): array {
    return [
      'register' => ['register', 'Could not register an account'],
      'register with administrator approval' => ['register_approval', 'Could not register an account'],
      'link by email' => ['link_by_email', 'Could not connect user'],
      'connect current user' => ['connect', 'Could not connect user'],
    ];
  }

  /**
   * Test the connectCurrentUser method.
   *
   * @param bool $authenticated
   *   Whether the user is authenticated.
   * @param array $tokens
   *   The tokens to return.
   * @param array $userData
   *   The user data array.
   * @param array $userInfo
   *   The user info array.
   * @param bool $expectedResult
   *   The expected result of the method.
   *
   * @dataProvider dataProviderForConnectCurrentUser
   */
  public function testConnectCurrentUser(
    bool $authenticated,
    array $tokens,
    array $userData,
    array $userInfo,
    bool $expectedResult,
  ): void {
    $pluginId = $this->randomMachineName();
    $clientId = $this->randomMachineName();

    $client = $this->createMock(OpenIDConnectClientInterface::class);
    $clientEntity = $this->createMock(OpenIDConnectClientEntityInterface::class);

    $this->currentUser->expects($this->once())
      ->method('isAuthenticated')
      ->willReturn($authenticated);

    if (!$authenticated) {
      $this->expectException('RuntimeException');
    }
    else {
      $client->expects($this->once())
        ->method('usesUserInfo')
        ->willReturn(TRUE);

      $client->expects($this->once())
        ->method('retrieveUserInfo')
        ->with($tokens['access_token'])
        ->willReturn($userInfo);

      $clientEntity->expects($this->any())
        ->method('getPlugin')
        ->willReturn($client);

      $clientEntity->expects($this->any())
        ->method('getPluginId')
        ->willReturn($pluginId);

      $clientEntity->expects($this->any())
        ->method('id')
        ->willReturn($clientId);

      if (empty($userInfo) && empty($userData)) {
        $this->oidcLogger->expects($this->once())
          ->method('error')
          ->with(
            'No user information provided by @provider',
            ['@provider' => $clientId]
          );
      }

      if (isset($userInfo['email']) && empty($userInfo['email'])) {
        $this->oidcLogger->expects($this->once())
          ->method('error')
          ->with(
            'No email address provided by @provider',
            ['@provider' => $clientId]
          );
      }

      if (isset($userData['sub']) && $userData['sub'] === 'invalid') {
        $account = $this->createMock(User::class);

        $this->externalAuth->expects($this->once())
          ->method('load')
          ->willReturn($account);

        $this->externalAuth->expects($this->never())
          ->method('linkExistingAccount');

        $this->moduleHandler->expects($this->once())
          ->method('invokeAll')
          ->with('openid_connect_pre_authorize')
          ->willReturn([FALSE]);
      }

      if (isset($userData['sub']) && $userData['sub'] === 'different_account') {
        $accountId = 8675309;
        $userId = 3456;

        $this->currentUser->expects($this->once())
          ->method('id')
          ->willReturn($userId);

        $account = $this->createMock(User::class);

        $account->expects($this->once())
          ->method('id')
          ->willReturn($accountId);

        $this->externalAuth->expects($this->once())
          ->method('load')
          ->willReturn($account);

        $this->externalAuth->expects($this->never())
          ->method('linkExistingAccount');

        $this->moduleHandler->expects($this->once())
          ->method('invokeAll')
          ->with('openid_connect_pre_authorize')
          ->willReturn([$account]);

        $this->messenger->expects($this->once())
          ->method('addError');
      }

      if (isset($userData['sub']) && $expectedResult) {
        $accountId = 8675309;

        $this->currentUser->expects($this->once())
          ->method('id')
          ->willReturn($accountId);

        $account = $this->createMock(User::class);

        $this->userStorage->expects($this->once())
          ->method('load')
          ->with($accountId)
          ->willReturn($account);

        $this->externalAuth->expects($this->once())
          ->method('load')
          ->willReturn(FALSE);

        $this->externalAuth->expects($this->once())
          ->method('linkExistingAccount')
          ->with(
            $userData['sub'],
            'openid_connect.' . $clientId,
            $account
          );

        $mappings = [
          'mail' => 'mail',
          'name' => 'name',
        ];

        if ($userData['always_save'] === TRUE) {
          $fieldDefinitions = [];
          foreach ($userInfo as $key => $value) {
            $mappings[$key] = $key;

            switch ($key) {
              case 'email':
                $returnType = 'string';
                break;

              case 'field_string':
                $account->expects($this->any())
                  ->method('set');

                $returnType = 'string';
                break;

              case 'field_string_long':
                $account->expects($this->any())
                  ->method('set');
                $returnType = 'string_long';
                break;

              case 'field_datetime':
                $account->expects($this->any())
                  ->method('set');
                $returnType = 'datetime';
                break;

              case 'field_image':
                $account->expects($this->any())
                  ->method('set');

                $returnType = 'image';

                // Create a minimal valid PNG image (1x1 transparent pixel).
                $pngData = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');

                // Mock the HTTP client response.
                $mockResponse = $this->createMock(ResponseInterface::class);
                $mockResponse->method('getHeaderLine')
                  ->with('Content-Type')
                  ->willReturn('image/png');

                $mockStream = $this->createMock(StreamInterface::class);
                $mockStream->method('getContents')
                  ->willReturn($pngData);

                $mockResponse->method('getBody')
                  ->willReturn($mockStream);

                $this->httpClient->expects($this->once())
                  ->method('request')
                  ->with('GET', $value, $this->anything())
                  ->willReturn($mockResponse);

                $imageMock = $this->createMock(ImageInterface::class);
                $imageMock->expects($this->any())
                  ->method('isValid')
                  ->willReturn(TRUE);
                $imageMock->expects($this->any())
                  ->method('getMimeType')
                  ->willReturn('image/png');
                $this->fileSystem->expects(self::once())
                  ->method('saveData');
                $this->fileSystem->expects(self::once())
                  ->method('saveData');
                $this->imageFactory->expects(self::once())
                  ->method('get')
                  ->willReturn($imageMock);
                $this->fileSystem->expects(self::any())
                  ->method('delete');

                $newMockFile = $this->createMock(File::class);
                $newMockFile->method('id')->willReturn(456);

                $this->fileRepository->expects($this->once())
                  ->method('writeData')
                  ->willReturn($newMockFile);
                $mockFile = $this->createMock(File::class);
                $mockFile->expects($this->once())
                  ->method('delete');

                $fieldItem = $this
                  ->createMock(FieldItemListInterface::class);
                $fieldItem->expects($this->once())
                  ->method('__get')
                  ->with('entity')
                  ->willReturn($mockFile);

                $account->expects($this->exactly(2))
                  ->method('__get')
                  ->willReturn($fieldItem);
                break;

              case 'field_invalid':
                $account->expects($this->any())
                  ->method('set');

                $this->oidcLogger->expects($this->once())
                  ->method('error')
                  ->with(
                    'Could not save user info, property type not implemented: %property_type',
                    ['%property_type' => $key]
                  );
                $returnType = $key;
                break;

              case 'field_image_exception':
                $exception = $this
                  ->createMock(InvalidArgumentException::class);

                $account->expects($this->any())
                  ->method('set')
                  ->willThrowException($exception);

                $returnType = 'string';
                break;

              default:
                $returnType = $key;
                break;
            }

            $mock = $this->createMock(FieldDefinitionInterface::class);

            $mock->expects($this->any())
              ->method('getType')
              ->willReturn($returnType);

            $fieldDefinitions[$key] = $mock;
          }

          $this->entityFieldManager->expects($this->once())
            ->method('getFieldDefinitions')
            ->with('user', 'user')
            ->willReturn($fieldDefinitions);

          $this->moduleHandler->expects($this->exactly(3))
            ->method('invokeAll')
            ->willReturnMap([
              ['openid_connect_pre_authorize', []],
              ['openid_connect_userinfo_save', TRUE],
              ['openid_connect_post_authorize', TRUE],
            ]);
        }
        else {
          $this->moduleHandler->expects($this->exactly(2))
            ->method('invokeAll')
            ->willReturnMap([
              ['openid_connect_pre_authorize', []],
              ['openid_connect_post_authorize', TRUE],
            ]);
        }

        $immutableConfig = $this->createMock(ImmutableConfig::class);

        $immutableConfig->expects($this->atLeastOnce())
          ->method('get')
          ->willReturnMap([
            ['always_save_userinfo', $userData['always_save']],
            ['userinfo_mappings', $mappings],
          ]);

        $this->configFactory->expects($this->atLeastOnce())
          ->method('get')
          ->with('openid_connect.settings')
          ->willReturn($immutableConfig);
      }
    }

    $result = $this->openIdConnect->connectCurrentUser($clientEntity, $tokens);

    $this->assertEquals($expectedResult, $result);
  }

  /**
   * Data provider for the testConnectCurrentUser method.
   *
   * @return array|array[]
   *   Array of parameters to pass to testConnectCurrentUser().
   */
  public static function dataProviderForConnectCurrentUser(): array {
    $sub = Random::machineName();
    $user_data = ['sub' => $sub];
    $id_token = implode('.', [
      Random::machineName(),
      base64_encode(Json::encode($user_data)),
      Random::machineName(),
    ]);
    $tokens = [
      "id_token" => $id_token,
      "access_token" => Random::machineName(),
    ];

    return [
      [FALSE, [], [], [], FALSE],
      [TRUE,
        [
          'id_token' => Random::machineName(),
          'access_token' => Random::machineName(),
        ], [], [], FALSE,
      ],
      [TRUE, $tokens, [], ['email' => FALSE], FALSE],
      [TRUE, $tokens, ['sub' => 'invalid'],
        ['email' => 'valid@email.com'], FALSE,
      ],
      [TRUE, $tokens, ['sub' => 'different_account'],
        ['email' => 'valid@email.com'], FALSE,
      ],
      [TRUE, $tokens, ['sub' => $sub, 'always_save' => FALSE],
        ['email' => 'valid@email.com'], TRUE,
      ],
      [TRUE, $tokens, ['sub' => $sub, 'always_save' => TRUE],
        ['email' => 'valid@email.com', 'name' => Random::machineName()], TRUE,
      ],
      [TRUE, $tokens, ['sub' => $sub, 'always_save' => TRUE],
        [
          'name' => Random::machineName(),
          'field_string' => 'This is a string',
          'email' => 'valid@email.com',
        ], TRUE,
      ],
      [TRUE, $tokens, ['sub' => $sub, 'always_save' => TRUE],
        [
          'field_string_long' => 'This is long text.',
          'email' => 'valid@email.com',
          'name' => Random::machineName(),
        ], TRUE,
      ],
      [TRUE, $tokens, ['sub' => $sub, 'always_save' => TRUE],
        [
          'field_datetime' => '2020-05-20',
          'email' => 'valid@email.com',
          'name' => Random::machineName(),
        ], TRUE,
      ],
      [TRUE, $tokens, ['sub' => $sub, 'always_save' => TRUE],
        [
          'name' => Random::machineName(),
          'field_image' => 'http://example.com/profile.png',
          'email' => 'valid@email.com',
        ], TRUE,
      ],
      [TRUE, $tokens, ['sub' => $sub, 'always_save' => TRUE],
        [
          'name' => Random::machineName(),
          'field_invalid' => 'does_not_exist',
          'email' => 'valid@email.com',
        ], TRUE,
      ],
      [TRUE, $tokens, ['sub' => $sub, 'always_save' => TRUE],
        [
          'name' => Random::machineName(),
          'field_image_exception' => new \stdClass(),
          'email' => 'valid@email.com',
        ], TRUE,
      ],
    ];
  }

  /**
   * Builds a compact JWS whose payload decodes to the given claims.
   *
   * The header and signature are garbage: these tests exercise the policy
   * handling around the validator, not the validator itself.
   *
   * @param array $claims
   *   The payload claims.
   *
   * @return string
   *   A three-segment token parseToken() can decode.
   */
  protected static function buildUnsignedToken(array $claims): string {
    return 'e30.' . rtrim(strtr(base64_encode(Json::encode($claims)), '+/', '-_'), '=') . '.c2ln';
  }

  /**
   * Builds the OpenIDConnect service under test with an injected validator.
   *
   * @param \Drupal\openid_connect\OpenIDConnectIdTokenValidatorInterface|null $validator
   *   The validator to inject, or NULL to omit the constructor argument.
   *
   * @return \Drupal\openid_connect\OpenIDConnect
   *   The service under test.
   */
  protected function buildOpenIdConnect(?OpenIDConnectIdTokenValidatorInterface $validator): OpenIDConnect {
    return new OpenIDConnect(
      $this->configFactory,
      $this->authmap,
      $this->externalAuth,
      $this->entityTypeManager,
      $this->entityFieldManager,
      $this->currentUser,
      $this->userData,
      $this->emailValidator,
      $this->messenger,
      $this->moduleHandler,
      $this->logger,
      $this->fileSystem,
      $this->session,
      $this->fileRepository,
      $this->httpClient,
      $this->imageFactory,
      $validator,
    );
  }

  /**
   * Tests the id_token verification policies applied by buildContext().
   *
   * All cases funnel through completeAuthorization() with claims that carry
   * no email address, so allowed flows stop deterministically right after the
   * openid_connect_userinfo alter hook: reaching that hook is the "login was
   * not denied by verification" signal, and its context carries the user_data
   * the rest of the flow would trust.
   *
   * @param string $policy
   *   The per-client verification policy.
   * @param bool $configured
   *   Whether issuer and jwks_uri are configured on the client.
   * @param bool $withIdToken
   *   Whether the token response carries a raw id_token.
   * @param string $validatorOutcome
   *   One of "never" (validate() must not be called), "valid" (returns
   *   verified claims) or "throw" (validation failure).
   * @param bool $expectProceed
   *   Whether the flow must reach the userinfo alter hook.
   * @param array|null $expectedLog
   *   Expected logger call as [method, message substring], or NULL.
   * @param bool $libraryAvailable
   *   Whether the validator reports its JWT library as installed.
   *
   * @dataProvider dataProviderForValidateIdToken
   */
  public function testValidateIdToken(
    string $policy,
    bool $configured,
    bool $withIdToken,
    string $validatorOutcome,
    bool $expectProceed,
    ?array $expectedLog,
    bool $libraryAvailable = TRUE,
  ): void {
    $this->currentUser->method('isAuthenticated')->willReturn(FALSE);

    $unverifiedClaims = ['sub' => 'unverified-sub'];
    $idToken = static::buildUnsignedToken($unverifiedClaims);
    $tokens = ['access_token' => 'opaque-access-token'];
    if ($withIdToken) {
      $tokens['id_token'] = $idToken;
    }
    $validatedClaims = ['sub' => 'verified-sub', 'iss' => 'https://idp.example.com'];

    $plugin = $this->createMock(IdTokenCapableClientInterface::class);
    $plugin->method('supportsIdTokenValidation')->willReturn(TRUE);
    $plugin->method('getIdTokenVerificationPolicy')->willReturn(IdTokenVerificationPolicy::from($policy));
    $plugin->method('getIssuer')->willReturn($configured ? 'https://idp.example.com' : NULL);
    $plugin->method('getJwksUri')->willReturn($configured ? 'https://idp.example.com/jwks' : NULL);
    $plugin->method('getAllowedSigningAlgorithms')->willReturn(['RS256']);
    $plugin->method('getConfiguration')->willReturn(['client_id' => 'client-abc']);
    $plugin->method('usesUserInfo')->willReturn(FALSE);

    $clientEntity = $this->createMock(OpenIDConnectClientEntityInterface::class);
    $clientEntity->method('getPlugin')->willReturn($plugin);
    $clientEntity->method('id')->willReturn('test_client');

    $validator = $this->createMock(OpenIDConnectIdTokenValidatorInterface::class);
    $validator->method('isAvailable')->willReturn($libraryAvailable);
    switch ($validatorOutcome) {
      case 'never':
        $validator->expects($this->never())->method('validate');
        break;

      case 'valid':
        $validator->expects($this->once())
          ->method('validate')
          ->with($idToken, 'https://idp.example.com/jwks', 'https://idp.example.com', 'client-abc', ['RS256'])
          ->willReturn($validatedClaims);
        break;

      case 'throw':
        $validator->expects($this->once())
          ->method('validate')
          ->willThrowException(new IdTokenValidationException('Signature verification failed.'));
        break;
    }

    // Collect the messages of the expected level: an allowed flow may log
    // further errors of the same level after the verification gate.
    $logged = [];
    if ($expectedLog !== NULL) {
      $this->oidcLogger->method($expectedLog[0])
        ->willReturnCallback(function (string|\Stringable $message) use (&$logged): void {
          $logged[] = (string) $message;
        });
    }

    $capturedUserData = FALSE;
    if ($expectProceed) {
      $this->moduleHandler->expects($this->once())
        ->method('alter')
        ->willReturnCallback(function (string $type, &$userinfo, $context) use (&$capturedUserData): void {
          $capturedUserData = $context['user_data'];
        });
    }
    else {
      $this->moduleHandler->expects($this->never())->method('alter');
    }

    $result = $this->buildOpenIdConnect($validator)->completeAuthorization($clientEntity, $tokens);

    // Every case ends in FALSE: either verification denied the login, or the
    // flow stopped on the missing email address after the alter hook.
    $this->assertFalse($result);

    if ($expectedLog !== NULL) {
      $matches = array_filter($logged, fn (string $message): bool => str_contains($message, $expectedLog[1]));
      $this->assertCount(1, $matches, sprintf('Exactly one "%s" %s message was logged.', $expectedLog[1], $expectedLog[0]));
    }

    if ($validatorOutcome === 'valid') {
      // The claims the validator verified replace the unverified decode.
      $this->assertSame($validatedClaims, $capturedUserData);
    }
    elseif ($expectProceed && $withIdToken) {
      $this->assertSame($unverifiedClaims, $capturedUserData);
    }
  }

  /**
   * Data provider for testValidateIdToken().
   *
   * @return array
   *   Test cases: policy, configured, withIdToken, validatorOutcome,
   *   expectProceed, expectedLog and, optionally, libraryAvailable.
   */
  public static function dataProviderForValidateIdToken(): array {
    return [
      'disabled skips verification' => [
        'disabled', TRUE, TRUE, 'never', TRUE, NULL,
      ],
      'strict success reuses the verified claims' => [
        'strict', TRUE, TRUE, 'valid', TRUE, NULL,
      ],
      'strict failure denies the login' => [
        'strict', TRUE, TRUE, 'throw', FALSE,
        ['error', 'id_token validation failed'],
      ],
      'warn failure logs and proceeds' => [
        'warn', TRUE, TRUE, 'throw', TRUE,
        ['warning', 'id_token validation failed'],
      ],
      'strict without raw id_token denies the login' => [
        'strict', TRUE, FALSE, 'never', FALSE,
        ['error', 'no raw id_token'],
      ],
      'warn without raw id_token proceeds' => [
        'warn', TRUE, FALSE, 'never', TRUE, NULL,
      ],
      'strict not configured fails closed' => [
        'strict', FALSE, TRUE, 'never', FALSE,
        ['error', 'is not configured'],
      ],
      'warn not configured fails open' => [
        'warn', FALSE, TRUE, 'never', TRUE, NULL,
      ],
      'strict without the JWT library fails closed' => [
        'strict', TRUE, TRUE, 'never', FALSE,
        ['error', 'firebase/php-jwt library is required'], FALSE,
      ],
      'warn without the JWT library fails open' => [
        'warn', TRUE, TRUE, 'never', TRUE,
        ['error', 'firebase/php-jwt library is required'], FALSE,
      ],
    ];
  }

  /**
   * Tests that clients without the capability interface are never verified.
   */
  public function testValidateIdTokenSkippedForNonCapableClients(): void {
    $this->currentUser->method('isAuthenticated')->willReturn(FALSE);

    $tokens = [
      'id_token' => static::buildUnsignedToken(['sub' => 'some-sub']),
      'access_token' => 'opaque-access-token',
    ];

    $plugin = $this->createMock(OpenIDConnectClientInterface::class);
    $plugin->method('usesUserInfo')->willReturn(FALSE);

    $clientEntity = $this->createMock(OpenIDConnectClientEntityInterface::class);
    $clientEntity->method('getPlugin')->willReturn($plugin);
    $clientEntity->method('id')->willReturn('test_client');

    $validator = $this->createMock(OpenIDConnectIdTokenValidatorInterface::class);
    $validator->expects($this->never())->method('validate');

    $this->moduleHandler->expects($this->once())->method('alter');

    $this->assertFalse($this->buildOpenIdConnect($validator)->completeAuthorization($clientEntity, $tokens));
  }

  /**
   * Tests the deprecated lazy container fallback for the validator.
   *
   * When the service is constructed without the $idTokenValidator argument, a
   * flow that needs the validator must trigger a deprecation and resolve it
   * from the container.
   */
  public function testIdTokenValidatorLazyResolutionDeprecation(): void {
    $this->currentUser->method('isAuthenticated')->willReturn(FALSE);

    $idToken = static::buildUnsignedToken(['sub' => 'unverified-sub']);
    $tokens = ['id_token' => $idToken, 'access_token' => 'opaque-access-token'];

    $plugin = $this->createMock(IdTokenCapableClientInterface::class);
    $plugin->method('supportsIdTokenValidation')->willReturn(TRUE);
    $plugin->method('getIdTokenVerificationPolicy')->willReturn(IdTokenVerificationPolicy::Strict);
    $plugin->method('getIssuer')->willReturn('https://idp.example.com');
    $plugin->method('getJwksUri')->willReturn('https://idp.example.com/jwks');
    $plugin->method('getAllowedSigningAlgorithms')->willReturn(['RS256']);
    $plugin->method('getConfiguration')->willReturn(['client_id' => 'client-abc']);
    $plugin->method('usesUserInfo')->willReturn(FALSE);

    $clientEntity = $this->createMock(OpenIDConnectClientEntityInterface::class);
    $clientEntity->method('getPlugin')->willReturn($plugin);
    $clientEntity->method('id')->willReturn('test_client');

    $validator = $this->createMock(OpenIDConnectIdTokenValidatorInterface::class);
    $validator->method('isAvailable')->willReturn(TRUE);
    $validator->expects($this->once())
      ->method('validate')
      ->willThrowException(new IdTokenValidationException('Signature verification failed.'));
    \Drupal::getContainer()->set('openid_connect.id_token_validator', $validator);

    $deprecations = [];
    set_error_handler(function (int $errno, string $errstr) use (&$deprecations): bool {
      $deprecations[] = $errstr;
      return TRUE;
    }, E_USER_DEPRECATED);

    try {
      // Constructed WITHOUT the validator argument.
      $result = $this->buildOpenIdConnect(NULL)->completeAuthorization($clientEntity, $tokens);
    }
    finally {
      restore_error_handler();
    }

    $this->assertFalse($result);
    $this->assertCount(1, $deprecations);
    $this->assertStringContainsString('without the $idTokenValidator argument is deprecated in openid_connect:3.1.0', $deprecations[0]);
  }

}
