<?php

declare(strict_types=1);

namespace Drupal\openid_connect\Hook;

use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\Url;

/**
 * Hook implementations for OpenID Connect.
 */
class OpenIDConnectHooks {

  use StringTranslationTrait;

  /**
   * Implements hook_help().
   */
  #[Hook('help')]
  public function help($route_name, RouteMatchInterface $route_match) : string {
    $output = '';
    switch ($route_name) {
      // Main module help for the OpenID Connect module.
      case 'help.page.openid_connect':
        $output .= '<h3>' . $this->t('About') . '</h3>';
        $output .= '<p>' . $this->t('A pluggable client implementation for the OpenID Connect protocol. You can enable available OpenID Connect clients within the <a href=":settings">OpenID Connect settings</a> page. For more information, see the <a href=":documentation">online documentation for the OpenID Connect module</a>.', [
          ':settings' => Url::fromRoute('openid_connect.admin_settings')->toString(),
          ':documentation' => 'https://www.drupal.org/docs/8/modules/openid-connect',
        ]) . '</p>';
        $output .= '<h3>' . $this->t('Uses') . '</h3>';
        $output .= '<dl>';
        $output .= '<dt>' . $this->t('Login to Drupal using OpenID Connect/OAuth2 providers') . '</dt>';
        $output .= '<dd>' . $this->t('Drupal users can use external OpenID Connect authentication providers to register and login to the Drupal site.') . '</dd>';
        $output .= '<dt>' . $this->t('Default providers') . '</dt>';
        $output .= '<dd>' . $this->t('The default clients provided by the module for Google, Facebook, Github, LinkedIn and Okta can be used out-of-the box.') . '</dd>';
        $output .= '<dt>' . $this->t('Custom OpenID Connect/OAuth2 providers') . '</dt>';
        $output .= '<dd>' . $this->t('Easily add an own provider by using the provided Generic client, or use a custom provider client plugin.') . '</dd>';
        $output .= '<dt>' . $this->t('Synchronize user properties/fields with OpenID Connect claims') . '</dt>';
        $output .= '<dd>' . $this->t("During login and user registration user attributes can optionally be synchronized with the OpenID Connect claims mapping.") . '</dd>';
        $output .= '</dl>';
    }
    return $output;
  }

  /**
   * Implements hook_config_schema_info_alter().
   *
   * Every client plugin extending OpenIDConnectClientBase stores the id_token
   * verification settings, but client plugins provided by other modules
   * (e.g. openid_connect_windows_aad) declare their own settings mapping, which
   * cannot reuse the base mapping of this module. Add the verification keys to
   * those mappings so their stored configuration stays schema-valid.
   *
   * @see https://www.drupal.org/project/openid_connect/issues/2458443
   */
  #[Hook('config_schema_info_alter')]
  public function configSchemaInfoAlter(array &$definitions): void {
    $base = $definitions['openid_connect.client.plugin.*']['mapping'] ?? [];
    $keys = array_intersect_key($base, array_flip([
      'verify_id_token',
      'issuer',
      'jwks_uri',
      'id_token_signing_algorithms',
    ]));
    foreach ($definitions as $name => &$definition) {
      if (str_starts_with($name, 'openid_connect.client.plugin.') && ($definition['type'] ?? '') === 'mapping') {
        $definition['mapping'] = ($definition['mapping'] ?? []) + $keys;
      }
    }
  }

}
