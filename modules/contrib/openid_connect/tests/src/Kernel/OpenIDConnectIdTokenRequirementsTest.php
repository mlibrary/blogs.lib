<?php

declare(strict_types=1);

namespace Drupal\Tests\openid_connect\Kernel;

use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\KernelTests\KernelTestBase;
use Drupal\openid_connect\Hook\OpenIDConnectRequirements;
use Drupal\openid_connect\OpenIDConnectIdTokenValidatorInterface;
use Drupal\Tests\openid_connect\Traits\RequirementSeverityAssertionTrait;

/**
 * Tests the id_token verification entries of the status report.
 *
 * @group openid_connect
 */
class OpenIDConnectIdTokenRequirementsTest extends KernelTestBase {

  use RequirementSeverityAssertionTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'externalauth',
    'field',
    'file',
    'openid_connect',
    'system',
    'user',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installSchema('externalauth', ['authmap']);
    $this->installConfig(['user', 'openid_connect']);

  }

  /**
   * Fully configured and non-verifying clients are not reported.
   */
  public function testNothingReportedWhenConfiguredOrNotVerifying(): void {
    $this->createClient('configured', 'generic', 'strict', TRUE);
    $this->createClient('disabled_policy', 'generic', 'disabled', FALSE);
    $this->createClient('oauth_only', 'github', 'warn', FALSE);
    $this->createClient('disabled_client', 'generic', 'warn', FALSE, FALSE);

    $requirements = $this->runtimeRequirements();
    $this->assertArrayNotHasKey('openid_connect_id_token_verification', $requirements);
    $this->assertArrayNotHasKey('openid_connect_jwt_library', $requirements);
  }

  /**
   * Verifying clients without an issuer or JWKS URI are listed as a warning.
   */
  public function testIncompleteClientsAreReported(): void {
    $this->createClient('ready', 'generic', 'strict', TRUE);
    $this->createClient('warn_incomplete', 'generic', 'warn', FALSE);
    $this->createClient('strict_incomplete', 'generic', 'strict', FALSE);

    $requirement = $this->runtimeRequirements()['openid_connect_id_token_verification'] ?? NULL;
    $this->assertNotNull($requirement);
    $this->assertRequirementSeverity('Warning', $requirement);
    $description = (string) $requirement['description'];
    $this->assertStringContainsString('warn_incomplete', $description);
    $this->assertStringContainsString('strict_incomplete', $description);
    $this->assertStringNotContainsString('ready', $description);
  }

  /**
   * Enabled clients that do not enforce verification are listed as a warning.
   */
  public function testNotEnforcedClientsAreReported(): void {
    $this->createClient('strict_client', 'generic', 'strict', TRUE);
    $this->createClient('oauth_only', 'github', 'warn', FALSE);
    $this->createClient('inactive_client', 'generic', 'warn', TRUE, FALSE);
    $this->assertArrayNotHasKey('openid_connect_id_token_not_enforced', $this->runtimeRequirements());

    $this->createClient('warn_client', 'generic', 'warn', TRUE);
    $this->createClient('disabled_client', 'generic', 'disabled', TRUE);

    $requirement = $this->runtimeRequirements()['openid_connect_id_token_not_enforced'] ?? NULL;
    $this->assertNotNull($requirement);
    $this->assertRequirementSeverity('Warning', $requirement);
    $description = (string) $requirement['description'];
    $this->assertStringContainsString('warn_client', $description);
    $this->assertStringContainsString('disabled_client', $description);
    $this->assertStringNotContainsString('strict_client', $description);
    $this->assertStringNotContainsString('oauth_only', $description);
    $this->assertStringNotContainsString('inactive_client', $description);
  }

  /**
   * A discovery client whose issuer differs from its issuer URL is reported.
   */
  public function testMismatchedIssuerIsReported(): void {
    $this->createClient('matching', 'generic', 'warn', TRUE, TRUE, 'https://idp.example.com/');
    $this->assertArrayNotHasKey('openid_connect_id_token_issuer_mismatch', $this->runtimeRequirements());

    $this->createClient('mismatched', 'generic', 'warn', TRUE, TRUE, 'https://other.example.com');
    $requirement = $this->runtimeRequirements()['openid_connect_id_token_issuer_mismatch'] ?? NULL;
    $this->assertNotNull($requirement);
    $this->assertRequirementSeverity('Warning', $requirement);
    $description = (string) $requirement['description'];
    $this->assertStringContainsString('mismatched', $description);
    $this->assertStringNotContainsString('matching,', $description);
    $this->assertStringNotContainsString(': matching', $description);
  }

  /**
   * A missing JWT library is an error only when a client verifies id_tokens.
   */
  public function testMissingLibraryIsReported(): void {
    $this->container->set('openid_connect.id_token_validator', new class () implements OpenIDConnectIdTokenValidatorInterface {

      /**
       * {@inheritdoc}
       */
      public function isAvailable(): bool {
        return FALSE;
      }

      /**
       * {@inheritdoc}
       */
      public function validate(string $id_token, string $jwks_uri, string $issuer, string $audience, array $allowed_algorithms = ['RS256'], ?string $nonce = NULL, int $leeway = 30): array {
        throw new \LogicException('validate() must not be called when the library is missing.');
      }

    });

    // No verifying client: nothing to report.
    $this->createClient('disabled_policy', 'generic', 'disabled', TRUE);
    $this->assertArrayNotHasKey('openid_connect_jwt_library', $this->runtimeRequirements());

    // One verifying client: the missing library is an error.
    $this->createClient('configured', 'generic', 'warn', TRUE);
    $requirement = $this->runtimeRequirements()['openid_connect_jwt_library'] ?? NULL;
    $this->assertNotNull($requirement);
    $this->assertRequirementSeverity('Error', $requirement);
  }

  /**
   * Core discovers the requirements hook and invokes it for the status report.
   *
   * This collects the requirements the way SystemManager::listRequirements()
   * does, so it fails if core does not find the hook implementation.
   */
  public function testCoreInvokesRequirementsHook(): void {
    $this->createClient('incomplete', 'generic', 'warn', FALSE);

    $module_handler = $this->container->get('module_handler');
    $module_handler->loadInclude('openid_connect', 'install');
    $legacy_requirements = $module_handler->invokeAll('requirements', ['runtime']);
    $runtime_requirements = enum_exists(RequirementSeverity::class) ? $module_handler->invokeAll('runtime_requirements') : [];

    $requirement = array_merge($legacy_requirements, $runtime_requirements)['openid_connect_id_token_verification'] ?? NULL;
    $this->assertNotNull($requirement);
    $this->assertRequirementSeverity('Warning', $requirement);

    if (enum_exists(RequirementSeverity::class)) {
      // Drupal 11.2+ reports it through hook_runtime_requirements().
      $this->assertArrayHasKey('openid_connect_id_token_verification', $runtime_requirements);
    }
    if (version_compare(\Drupal::VERSION, '11.3', '>=')) {
      // Drupal 11.3+ skips the #[LegacyRequirementsHook] procedural hook.
      $this->assertArrayNotHasKey('openid_connect_id_token_verification', $legacy_requirements);
    }
  }

  /**
   * The legacy hook_requirements() shim delegates to the hook class.
   *
   * Core versions before 11.3 only call the procedural hook.
   */
  public function testLegacyRequirementsHook(): void {
    $this->createClient('incomplete', 'generic', 'warn', FALSE);
    \Drupal::moduleHandler()->loadInclude('openid_connect', 'install');

    $this->assertEquals($this->runtimeRequirements(), openid_connect_requirements('runtime'));
    $this->assertArrayHasKey('openid_connect_id_token_verification', openid_connect_requirements('runtime'));
    $this->assertSame([], openid_connect_requirements('install'));
    $this->assertSame([], openid_connect_requirements('update'));
  }

  /**
   * Returns the runtime requirements reported by the module.
   *
   * @return array
   *   The requirements, keyed by requirement name.
   */
  protected function runtimeRequirements(): array {
    return $this->container->get(OpenIDConnectRequirements::class)->runtimeRequirements();
  }

  /**
   * Creates an openid_connect_client config entity.
   *
   * @param string $id
   *   The entity id, also used as its label.
   * @param string $plugin
   *   The client plugin id.
   * @param string $policy
   *   The id_token verification policy.
   * @param bool $configured
   *   Whether the issuer and the JWKS URI are set.
   * @param bool $status
   *   Whether the client is enabled.
   * @param string $issuer_url
   *   The auto discovery issuer URL, empty when discovery is not used.
   */
  protected function createClient(string $id, string $plugin, string $policy, bool $configured, bool $status = TRUE, string $issuer_url = ''): void {
    $this->container->get('entity_type.manager')
      ->getStorage('openid_connect_client')
      ->create([
        'id' => $id,
        'label' => $id,
        'plugin' => $plugin,
        'status' => $status,
        'settings' => [
          'client_id' => 'client-abc',
          'client_secret' => 'secret',
          'prompt' => ['login'],
          'verify_id_token' => $policy,
          'issuer' => $configured ? 'https://idp.example.com' : '',
          'jwks_uri' => $configured ? 'https://idp.example.com/jwks' : '',
          'id_token_signing_algorithms' => ['RS256'],
        ] + ($issuer_url !== '' ? ['issuer_url' => $issuer_url] : []),
      ])->save();
  }

}
