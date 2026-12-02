<?php

declare(strict_types=1);

namespace Drupal\openid_connect\Plugin\OpenIDConnectClient;

use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\openid_connect\Attribute\OpenIDConnectClient;
use Drupal\openid_connect\Plugin\OpenIDConnectClientBase;

/**
 * Okta OpenID Connect client.
 *
 * Implements OpenID Connect Client plugin for Okta.
 */
#[OpenIDConnectClient(
  id: 'okta',
  label: new TranslatableMarkup('Okta'),
)]
class OpenIDConnectOktaClient extends OpenIDConnectClientBase {

  /**
   * {@inheritdoc}
   */
  public function defaultConfiguration(): array {
    return [
      'okta_domain' => '',
      'scopes' => ['openid', 'email'],
    ] + parent::defaultConfiguration();
  }

  /**
   * {@inheritdoc}
   */
  public function buildConfigurationForm(array $form, FormStateInterface $form_state): array {
    $form = parent::buildConfigurationForm($form, $form_state);

    $form['okta_domain'] = [
      '#title' => $this->t('Okta domain'),
      '#type' => 'textfield',
      '#default_value' => $this->configuration['okta_domain'],
    ];

    $form['scopes'] = [
      '#title' => $this->t('Scopes'),
      '#type' => 'textfield',
      '#description' => $this->t('Custom scopes, separated by spaces, for example: openid email'),
      '#default_value' => implode(' ', $this->configuration['scopes']),
    ];

    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function getEndpoints(): array {
    // From https://developer.okta.com/docs/reference/api/oidc and
    // https://${yourOktaDomain}/.well-known/openid-configuration
    $base_url = 'https://' . $this->getOktaDomain($this->configuration) . '/oauth2/v1';
    return [
      'authorization' => $base_url . '/authorize',
      'token' => $base_url . '/token',
      'userinfo' => $base_url . '/userinfo',
      'end_session' => $base_url . '/logout',
    ];
  }

  /**
   * Returns the Okta domain without whitespace or a trailing slash.
   *
   * @param array $configuration
   *   The client configuration, or the submitted values of the client form.
   *
   * @return string
   *   The Okta domain, or an empty string when none is set.
   */
  protected function getOktaDomain(array $configuration): string {
    return rtrim(trim((string) ($configuration['okta_domain'] ?? '')), '/');
  }

  /**
   * {@inheritdoc}
   */
  protected function getDefaultIssuer(array $configuration): ?string {
    // The issuer of the Okta org authorization server, whose /oauth2/v1
    // endpoints getEndpoints() uses.
    $domain = $this->getOktaDomain($configuration);
    return $domain !== '' ? 'https://' . $domain : NULL;
  }

  /**
   * {@inheritdoc}
   */
  protected function getDefaultJwksUri(array $configuration): ?string {
    $issuer = $this->getDefaultIssuer($configuration);
    return $issuer !== NULL ? $issuer . '/oauth2/v1/keys' : NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function submitConfigurationForm(array &$form, FormStateInterface $form_state): void {
    $configuration = $form_state->getValues();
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

}
