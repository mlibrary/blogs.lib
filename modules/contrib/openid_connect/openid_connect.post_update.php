<?php

/**
 * @file
 * Post update functions for the OpenID Connect module.
 */

declare(strict_types=1);

/**
 * Rebuild the container to ensure that the cache is cleared.
 */
function openid_connect_post_update_rebuild_container_3462532(): void {
  // Leaving empty will trigger a cache rebuild.
  // @see https://www.drupal.org/project/openid_connect/issues/3462532
}

/**
 * Add the id_token verification settings to existing clients, as "warn".
 */
function openid_connect_post_update_add_id_token_verification_settings(): string {
  // "warn" never locks anyone out. "strict" is an administrator decision.
  // Sites that keep configuration in version control must export it after
  // this update. Until then, clients without the keys behave as "warn".
  // @see https://www.drupal.org/project/openid_connect/issues/2458443
  $defaults = [
    'verify_id_token' => 'warn',
    'issuer' => '',
    'jwks_uri' => '',
    'id_token_signing_algorithms' => ['RS256'],
  ];

  $updated = 0;
  // Saving the entities would instantiate each client plugin. A missing
  // plugin module would abort the update.
  $config_factory = \Drupal::configFactory();
  foreach ($config_factory->listAll('openid_connect.client.') as $name) {
    $config = $config_factory->getEditable($name);
    $settings = $config->get('settings') ?? [];
    $missing = array_diff_key($defaults, $settings);
    if ($missing) {
      $config->set('settings', $settings + $missing)->save();
      $updated++;
    }
  }

  return "Added the id_token verification settings (policy: warn) to $updated OpenID Connect client(s).";
}

/**
 * Rebuild the router and container for the core logout routes.
 */
function openid_connect_post_update_core_logout_routes_3291799(): void {
  // Leaving empty will trigger a cache rebuild.
  // @see https://www.drupal.org/project/openid_connect/issues/3291799
}

/**
 * Rebuild the router to restrict core JSON login under Force replace.
 */
function openid_connect_post_update_force_replace_json_login_3635539(): void {
  // Leaving empty will trigger a cache rebuild.
}
