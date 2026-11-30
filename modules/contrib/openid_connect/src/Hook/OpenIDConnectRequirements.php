<?php

declare(strict_types=1);

namespace Drupal\openid_connect\Hook;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\Update\UpdateHookRegistry;
use Drupal\Core\Url;
use Drupal\openid_connect\IdTokenVerificationPolicy;
use Drupal\openid_connect\OpenIDConnectIdTokenValidatorInterface;
use Drupal\openid_connect\Plugin\OpenIDConnectClient\OpenIDConnectGenericClient;
use Drupal\openid_connect\Plugin\OpenIDConnectIdTokenClientInterface;

/**
 * Requirements hook implementations for OpenID Connect.
 */
class OpenIDConnectRequirements {

  use StringTranslationTrait;

  /**
   * The legacy integer value of each requirement severity.
   *
   * These match the REQUIREMENT_* constants and the RequirementSeverity enum
   * backing values. Remove with severity() once the minimum supported core
   * version is 11.2.
   */
  private const LEGACY_SEVERITIES = [
    'Info' => -1,
    'OK' => 0,
    'Warning' => 1,
    'Error' => 2,
  ];

  public function __construct(
    private readonly ConfigFactoryInterface $configFactory,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly UpdateHookRegistry $updateHookRegistry,
    private readonly Connection $database,
    private readonly OpenIDConnectIdTokenValidatorInterface $idTokenValidator,
  ) {}

  /**
   * Returns a requirement severity the running core version accepts.
   *
   * Drupal 11.2 replaced the integer REQUIREMENT_* constants with the
   * RequirementSeverity enum and deprecated integer severities. Older core
   * versions do not have the enum and still need the integers.
   *
   * @param string $case
   *   The RequirementSeverity case name: "Info", "OK", "Warning" or "Error".
   *
   * @return \Drupal\Core\Extension\Requirement\RequirementSeverity|int
   *   The enum case on Drupal 11.2 and later, the integer otherwise.
   *
   * @internal
   *   Remove once the minimum supported core version is 11.2, along with
   *   LEGACY_SEVERITIES, and use RequirementSeverity cases directly.
   */
  public static function severity(string $case): RequirementSeverity|int {
    $severity = self::LEGACY_SEVERITIES[$case];
    return enum_exists(RequirementSeverity::class) ? RequirementSeverity::from($severity) : $severity;
  }

  /**
   * Implements hook_runtime_requirements().
   */
  #[Hook('runtime_requirements')]
  public function runtimeRequirements(): array {
    $requirements = [];
    if ($this->configFactory->get('openid_connect.settings')->get('connect_existing_users')) {
      $requirements['openid_connect_connect_existing_users'] = [
        'title' => $this->t('OpenID Connect'),
        'value' => $this->t('Automatically connect existing users enabled'),
        'description' => $this->t('The "Automatically connect existing users" option is enabled. This can lead to security vulnerabilities. It is <strong>highly recommended</strong> to <a href=":url">disable this option</a>.',
          [':url' => Url::fromRoute('openid_connect.admin_settings', [], ['fragment' => 'edit-connect-existing-users'])->toString()]
        ),
        'severity' => self::severity('Warning'),
      ];
    }

    // Check if any enabled client has 'prompt' set to 'none'.
    $entity_storage = $this->entityTypeManager->getStorage('openid_connect_client');
    /** @var \Drupal\openid_connect\OpenIDConnectClientEntityInterface[] $clients */
    $clients = $entity_storage->loadByProperties(['status' => TRUE]);

    foreach ($clients as $client) {
      $settings = $client->getPlugin()->getConfiguration();

      $prompts = !empty($settings['prompt']) && is_array($settings['prompt']) ? array_filter($settings['prompt']) : [];
      // Check if 'prompt' is set to 'none'.
      if (
        empty($prompts) ||
        (in_array('none', $prompts) && count($prompts) === 1)
      ) {
        $requirements['openid_connect_prompt_none'] = [
          'title' => $this->t('OpenID Connect'),
          'value' => $this->t('Client "prompt" may be misconfigured'),
          'description' => $this->t('At least one OpenID Connect client is configured with the "prompt" parameter set to "none" or without a "prompt". This can lead to security vulnerabilities. It is <strong>highly recommended</strong> to change this setting unless you are aware of the risks.'),
          'severity' => self::severity('Warning'),
        ];

        // No need to check other clients once we've found one with prompt=none.
        break;
      }
    }

    // Update 8205 only drops the old 'openid_connect_authmap' table once
    // update 8204 has moved every record into 'authmap'. So if the table is
    // still there, the migration did not complete. Sites that have not yet run
    // update 8205 are skipped: core already reports their pending updates.
    $installed_version = $this->updateHookRegistry->getInstalledVersion('openid_connect');

    if ($installed_version >= 8205 && $this->database->schema()->tableExists('openid_connect_authmap')) {
      $remaining = (int) $this->database->select('openid_connect_authmap')
        ->countQuery()
        ->execute()
        ->fetchField();

      // Records left behind are a real problem: another account is already
      // mapped to the same identifier, so these accounts cannot authenticate.
      // An empty table is only left-over clean-up.
      $requirements['openid_connect_authmap_migration'] = $remaining ? [
        'title' => $this->t('OpenID Connect authmap migration'),
        'value' => $this->t('Not completed'),
        'description' => $this->t('@number record(s) could not be moved from the old <code>openid_connect_authmap</code> table into the <code>authmap</code> table, usually because another account is already mapped to the same identifier for that client. Any account whose record was not migrated <strong>cannot authenticate</strong> through OpenID Connect until this is resolved. Review the OpenID Connect log messages to identify them, migrate or remove the conflicting records, then drop the <code>openid_connect_authmap</code> table.',
          ['@number' => $remaining]
        ),
        'severity' => self::severity('Warning'),
      ] : [
        'title' => $this->t('OpenID Connect authmap migration'),
        'value' => $this->t('Clean-up pending'),
        'description' => $this->t('The old <code>openid_connect_authmap</code> table is empty but still present. Its records have all been migrated or removed, so the table can now be dropped.'),
        'severity' => self::severity('Info'),
      ];
    }

    // Report id_token verification gaps here. A "warn" client that is not
    // fully configured logs nothing at login.
    // @see https://www.drupal.org/project/openid_connect/issues/2458443
    $verifying_clients = [];
    $incomplete_clients = [];
    $mismatched_clients = [];
    $not_enforced_clients = [];
    foreach ($clients as $client) {
      $plugin = $client->getPlugin();
      if (!($plugin instanceof OpenIDConnectIdTokenClientInterface) || !$plugin->supportsIdTokenValidation()) {
        continue;
      }
      $policy = $plugin->getIdTokenVerificationPolicy();
      if ($policy !== IdTokenVerificationPolicy::Strict) {
        $not_enforced_clients[] = $client->label();
      }
      if ($policy === IdTokenVerificationPolicy::Disabled) {
        continue;
      }
      $verifying_clients[] = $client;
      $client_id = $plugin->getConfiguration()['client_id'] ?? '';
      if ($plugin->getIssuer() === NULL || $plugin->getJwksUri() === NULL || $client_id === '') {
        $incomplete_clients[] = $client->label();
      }
      // Earlier versions stored the discovered issuer unchecked.
      $issuer_url = trim((string) ($plugin->getConfiguration()['issuer_url'] ?? ''));
      if ($issuer_url !== '' && $plugin->getIssuer() !== NULL && !OpenIDConnectGenericClient::issuerMatchesUrl($plugin->getIssuer(), $issuer_url)) {
        $mismatched_clients[] = $client->label();
      }
    }

    if (!empty($verifying_clients) && !$this->idTokenValidator->isAvailable()) {
      $requirements['openid_connect_jwt_library'] = [
        'title' => $this->t('OpenID Connect'),
        'value' => $this->t('The firebase/php-jwt library is not installed'),
        'description' => $this->t('ID token verification is enabled for at least one client, but the firebase/php-jwt library is not installed, so tokens cannot be verified: logins are denied for clients with the "strict" policy and proceed unverified otherwise. Install the library with Composer.'),
        'severity' => self::severity('Error'),
      ];
    }

    if (!empty($mismatched_clients)) {
      $requirements['openid_connect_id_token_issuer_mismatch'] = [
        'title' => $this->t('OpenID Connect'),
        'value' => $this->t('ID token issuer differs from the issuer URL'),
        'description' => $this->t('The issuer of the following clients differs from their issuer URL: @clients. OpenID Connect Discovery requires the two to be identical. Check the issuer of each client.', ['@clients' => implode(', ', $mismatched_clients)]),
        'severity' => self::severity('Warning'),
      ];
    }

    if (!empty($not_enforced_clients)) {
      $requirements['openid_connect_id_token_not_enforced'] = [
        'title' => $this->t('OpenID Connect'),
        'value' => $this->t('ID token verification is not enforced'),
        'description' => $this->t('The following clients use the "warn" or "disabled" ID token verification policy: @clients. They accept logins with an id_token that was not verified. If the token response can be tampered with, for example over plain HTTP, a forged id_token can log in as any user of the client. It is <strong>highly recommended</strong> to set the policy to "strict" once the issuer and JWKS URI are configured. Use "warn" or "disabled" only with trusted providers.', ['@clients' => implode(', ', $not_enforced_clients)]),
        'severity' => self::severity('Warning'),
      ];
    }

    if (!empty($incomplete_clients)) {
      $requirements['openid_connect_id_token_verification'] = [
        'title' => $this->t('OpenID Connect'),
        'value' => $this->t('ID token verification is not fully configured'),
        'description' => $this->t('The following clients have ID token verification enabled, but no issuer, JWKS URI or client ID configured, so their id_tokens cannot be verified: @clients. Logins are denied for clients with the "strict" policy and proceed unverified with the "warn" policy.', ['@clients' => implode(', ', $incomplete_clients)]),
        'severity' => self::severity('Warning'),
      ];
    }

    return $requirements;
  }

}
