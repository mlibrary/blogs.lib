<?php

declare(strict_types=1);

namespace Drupal\openid_connect\Plugin\OpenIDConnectClient;

use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\openid_connect\Attribute\OpenIDConnectClient;
use Drupal\openid_connect\Plugin\OpenIDConnectClientBase;

/**
 * Google OpenID Connect client.
 *
 * Implements OpenID Connect Client plugin for Google.
 */
#[OpenIDConnectClient(
  id: 'google',
  label: new TranslatableMarkup('Google'),
)]
class OpenIDConnectGoogleClient extends OpenIDConnectClientBase {

  /**
   * {@inheritdoc}
   */
  public function buildConfigurationForm(array $form, FormStateInterface $form_state): array {
    $form = parent::buildConfigurationForm($form, $form_state);

    $url = 'https://console.developers.google.com/project/_/apiui/apis/library';
    $form['description'] = [
      '#markup' => '<div class="description">' . $this->t('Set up your app in <a href="@url" target="_blank">Google API Console</a>.', ['@url' => $url]) . '</div>',
    ];

    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function getEndpoints(): array {
    // Data from https://accounts.google.com/.well-known/openid-configuration
    return [
      'authorization' => 'https://accounts.google.com/o/oauth2/v2/auth',
      'token' => 'https://oauth2.googleapis.com/token',
      'userinfo' => 'https://openidconnect.googleapis.com/v1/userinfo',
    ];
  }

  /**
   * {@inheritdoc}
   */
  protected function getDefaultIssuer(array $configuration): ?string {
    // Google documents two "iss" values: "https://accounts.google.com" and
    // "accounts.google.com". The validator compares "iss" with one issuer, and
    // OIDC Core 3.1.3.7 requires it to equal the issuer of the discovery
    // document, which is the https form. A token with the bare form is
    // rejected in strict mode and logged in warn mode.
    // @todo Revisit if Google returns the bare form in this flow. Accepting
    //   both would need the validator to take several issuers.
    return 'https://accounts.google.com';
  }

  /**
   * {@inheritdoc}
   */
  protected function getDefaultJwksUri(array $configuration): ?string {
    return 'https://www.googleapis.com/oauth2/v3/certs';
  }

  /**
   * {@inheritdoc}
   */
  public function retrieveUserInfo(?string $access_token = NULL): ?array {
    $userinfo = parent::retrieveUserInfo($access_token);
    if ($userinfo) {
      // For some reason Google returns the URI of the profile picture in a
      // weird format: "https:" appears twice in the beginning of the URI.
      // Using a regular expression matching for fixing it guarantees that
      // things won't break if Google changes the way the URI is returned.
      preg_match('/https:\/\/*.*/', $userinfo['picture'], $matches);
      $userinfo['picture'] = $matches[0];
    }

    return $userinfo;
  }

}
