<?php

declare(strict_types=1);

namespace Drupal\openid_connect\Plugin\OpenIDConnectClient;

use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\openid_connect\Attribute\OpenIDConnectClient;
use Drupal\openid_connect\IdTokenVerificationPolicy;
use Drupal\openid_connect\Plugin\OpenIDConnectClientBase;

/**
 * Generic OAuth 2.0 OpenID Connect client.
 *
 * Used primarily to login to Drupal sites powered by oauth2_server or PHP
 * sites powered by oauth2-server-php.
 */
#[OpenIDConnectClient(
  id: 'generic',
  label: new TranslatableMarkup('Generic OAuth 2.0'),
)]
class OpenIDConnectGenericClient extends OpenIDConnectClientBase {

  /**
   * {@inheritdoc}
   */
  public function defaultConfiguration(): array {
    return [
      'issuer_url' => '',
      'authorization_endpoint' => 'https://example.com/oauth2/authorize',
      'token_endpoint' => 'https://example.com/oauth2/token',
      'userinfo_endpoint' => 'https://example.com/oauth2/userinfo',
      'end_session_endpoint' => '',
      'scopes' => ['openid', 'email'],
    ] + parent::defaultConfiguration();
  }

  /**
   * {@inheritdoc}
   */
  public function buildConfigurationForm(array $form, FormStateInterface $form_state): array {
    $form = parent::buildConfigurationForm($form, $form_state);

    $form['use_well_known'] = [
      '#title' => $this->t('Auto discover endpoints'),
      '#type' => 'checkbox',
      '#description' => $this->t(
        'Requires IDP support for "<a href="@url" target="_blank">OpenID Connect Discovery</a>".',
        ['@url' => 'https://openid.net/specs/openid-connect-discovery-1_0.html']
      ),
      '#default_value' => !empty($this->configuration['issuer_url']),
    ];

    // Auto discover fields.
    $form['issuer_url'] = [
      '#title' => $this->t('Issuer URL'),
      '#type' => 'url',
      '#default_value' => $this->configuration['issuer_url'],
      '#states' => [
        'visible' => [':input[name="settings[use_well_known]"]' => ['checked' => TRUE]],
      ],
    ];

    $form['authorization_endpoint'] = [
      '#title' => $this->t('Authorization endpoint'),
      '#type' => 'url',
      '#default_value' => $this->configuration['authorization_endpoint'],
      '#states' => [
        'visible' => [':input[name="settings[use_well_known]"]' => ['checked' => FALSE]],
      ],
    ];
    $form['token_endpoint'] = [
      '#title' => $this->t('Token endpoint'),
      '#type' => 'url',
      '#default_value' => $this->configuration['token_endpoint'],
      '#states' => [
        'visible' => [':input[name="settings[use_well_known]"]' => ['checked' => FALSE]],
      ],
    ];
    $form['userinfo_endpoint'] = [
      '#title' => $this->t('UserInfo endpoint'),
      '#type' => 'url',
      '#default_value' => $this->configuration['userinfo_endpoint'],
      '#states' => [
        'visible' => [':input[name="settings[use_well_known]"]' => ['checked' => FALSE]],
      ],
    ];
    $form['end_session_endpoint'] = [
      '#title' => $this->t('End Session endpoint'),
      '#type' => 'url',
      '#default_value' => $this->configuration['end_session_endpoint'],
      '#states' => [
        'visible' => [':input[name="settings[use_well_known]"]' => ['checked' => FALSE]],
      ],
    ];

    $form['scopes'] = [
      '#title' => $this->t('Scopes'),
      '#type' => 'textfield',
      '#description' => $this->t('Custom scopes, separated by spaces, for example: openid email'),
      '#default_value' => implode(' ', $this->configuration['scopes']),
    ];

    // The id_token verification settings can be auto-filled from the provider
    // metadata document when auto discovery is enabled.
    $auto_fill_note = $this->t('With "Auto discover endpoints" enabled, leave empty to fill it automatically from the provider metadata (clear it and save again to re-discover).');
    foreach (['issuer', 'jwks_uri'] as $key) {
      if (isset($form['id_token_validation'][$key]['#description'])) {
        $form['id_token_validation'][$key]['#description'] = $this->t('@description @note', [
          '@description' => $form['id_token_validation'][$key]['#description'],
          '@note' => $auto_fill_note,
        ]);
      }
    }

    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function validateConfigurationForm(array &$form, FormStateInterface $form_state): void {
    $configuration = $form_state->getValues();
    if (!empty($configuration['use_well_known'])) {
      $endpoints = $this->autoDiscoverEndpoints($configuration['issuer_url']);
      if ($endpoints === FALSE) {
        $form_state->setErrorByName('issuer_url', $this->t('The issuer URL @url appears to be invalid.', ['@url' => $configuration['issuer_url']]));
      }
      elseif ($this->discoveredIssuerMatches($endpoints, $configuration['issuer_url'])) {
        // Seed the empty id_token verification settings from the provider
        // metadata BEFORE the parent validation runs, so its strict
        // completeness check applies to the discovered values too.
        foreach (['issuer', 'jwks_uri'] as $key) {
          $discovered = $this->discoveredHttpsValue($endpoints, $key);
          if (trim((string) ($configuration[$key] ?? '')) === '' && $discovered !== NULL) {
            $form_state->setValue($key, $discovered);
          }
        }
      }
      elseif (IdTokenVerificationPolicy::tryFrom((string) ($configuration['verify_id_token'] ?? '')) === IdTokenVerificationPolicy::Strict && trim((string) ($configuration['issuer'] ?? '')) === '') {
        // Name the mismatch; the parent would only report a missing issuer.
        $form_state->setErrorByName('issuer', $this->t('The provider metadata declares the issuer %issuer, which differs from the issuer URL %url, so it is not used. Enter the issuer.', [
          '%issuer' => is_string($endpoints['issuer'] ?? NULL) ? $endpoints['issuer'] : '',
          '%url' => $configuration['issuer_url'],
        ]));
      }
    }

    parent::validateConfigurationForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  public function submitConfigurationForm(array &$form, FormStateInterface $form_state): void {
    $configuration = $form_state->getValues();
    if (!empty($configuration['use_well_known'])) {
      $endpoints = $this->autoDiscoverEndpoints($configuration['issuer_url']);
      $updates = [
        'authorization_endpoint' => $endpoints['authorization_endpoint'],
        'token_endpoint' => $endpoints['token_endpoint'],
        // The userinfo_endpoint is optional in the provider metadata.
        'userinfo_endpoint' => $endpoints['userinfo_endpoint'] ?? '',
      ];
      // Persist the id_token verification settings: the submitted (or seeded,
      // see validateConfigurationForm()) value wins, the provider metadata
      // fills the gaps when its issuer matches the issuer URL.
      $use_metadata = $this->discoveredIssuerMatches($endpoints, $configuration['issuer_url']);
      foreach (['issuer', 'jwks_uri'] as $key) {
        $value = trim((string) ($form_state->getValue($key) ?? ''));
        if ($value === '' && $use_metadata) {
          $value = $this->discoveredHttpsValue($endpoints, $key) ?? '';
        }
        if ($value !== '') {
          $updates[$key] = $value;
        }
      }
      $this->setConfiguration($updates);
    }
    // Don't store use_well_known in the configuration, as it is set using the
    // value of the issuer_url setting.
    $this->unsetConfigurationKeys(['use_well_known']);

    // Ensure that the scopes are stored as an array.
    $this->setConfiguration(['scopes' => array_filter(explode(' ', $configuration['scopes']))]);

    parent::submitConfigurationForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  public function getClientScopes(): ?array {
    return $this->configuration['scopes'];
  }

  /**
   * Performs endpoint discovery.
   *
   * @param string $issuer_url
   *   The issuer URL.
   *
   * @return array|false
   *   Array with discovered endpoints; FALSE on failure to fetch data or the
   *   JSON response not containing the required authorization and token
   *   endpoints. The userinfo endpoint is optional in the provider metadata.
   */
  protected function autoDiscoverEndpoints(string $issuer_url = ''): array|false {
    static $results = [];

    if (empty($issuer_url)) {
      $issuer_url = $this->configuration['issuer_url'];
    }

    $results[$issuer_url] ??= $this->autoDiscover->fetch($issuer_url);

    $result = $results[$issuer_url];
    if ($result && isset($result['authorization_endpoint']) && isset($result['token_endpoint'])) {
      return $result;
    }
    return FALSE;
  }

  /**
   * Returns a discovered verification setting when it is an https URL.
   *
   * An http value is never filled in: the https validation of the base class
   * would then block every save of a client discovered over http, whatever
   * the verification policy.
   *
   * @param array $endpoints
   *   The provider metadata document.
   * @param string $key
   *   The metadata key, "issuer" or "jwks_uri".
   *
   * @return string|null
   *   The value, or NULL when it is missing or not an https URL.
   */
  protected function discoveredHttpsValue(array $endpoints, string $key): ?string {
    $value = $endpoints[$key] ?? NULL;
    return is_string($value) && stripos($value, 'https://') === 0 ? $value : NULL;
  }

  /**
   * Checks the discovered issuer against the configured issuer URL.
   *
   * @param array $endpoints
   *   The provider metadata document.
   * @param string $issuer_url
   *   The configured issuer URL.
   *
   * @return bool
   *   TRUE when the document's issuer matches the issuer URL.
   */
  protected function discoveredIssuerMatches(array $endpoints, string $issuer_url): bool {
    return is_string($endpoints['issuer'] ?? NULL) && static::issuerMatchesUrl($endpoints['issuer'], $issuer_url);
  }

  /**
   * Checks an issuer against an issuer URL.
   *
   * OpenID Connect Discovery 1.0 section 4.3 requires them to be identical. A
   * trailing slash is ignored: discovery needs one on path-based issuer URLs.
   *
   * @param string $issuer
   *   The issuer.
   * @param string $issuer_url
   *   The issuer URL.
   *
   * @return bool
   *   TRUE when they match.
   */
  public static function issuerMatchesUrl(string $issuer, string $issuer_url): bool {
    return rtrim(trim($issuer), '/') === rtrim(trim($issuer_url), '/');
  }

  /**
   * {@inheritdoc}
   */
  public function getEndpoints() : array {
    return [
      'authorization' => $this->configuration['authorization_endpoint'],
      'token' => $this->configuration['token_endpoint'],
      'userinfo' => $this->configuration['userinfo_endpoint'],
      'end_session' => $this->configuration['end_session_endpoint'] ?? '',
    ];
  }

}
