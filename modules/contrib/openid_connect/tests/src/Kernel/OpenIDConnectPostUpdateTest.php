<?php

declare(strict_types=1);

namespace Drupal\Tests\openid_connect\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\openid_connect\IdTokenVerificationPolicy;

/**
 * Tests the post update adding the id_token verification settings.
 *
 * @group openid_connect
 */
class OpenIDConnectPostUpdateTest extends KernelTestBase {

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
    require_once DRUPAL_ROOT . '/' . $this->container->get('extension.list.module')->getPath('openid_connect') . '/openid_connect.post_update.php';
  }

  /**
   * Creates a client whose STORED settings mimic a pre-verification site.
   *
   * Saving through the entity API materializes the plugin defaults (the
   * entity syncs the merged plugin configuration on save), so the new keys
   * are stripped again through the raw config API, exactly like a config
   * export made before the module update would look.
   *
   * @param string $id
   *   The client entity id.
   * @param array $keep
   *   Verification keys to keep, e.g. ['verify_id_token' => 'strict'].
   */
  protected function createLegacyClient(string $id, array $keep = []): void {
    $this->container->get('entity_type.manager')
      ->getStorage('openid_connect_client')
      ->create([
        'id' => $id,
        'label' => $id,
        'plugin' => 'generic',
        'settings' => ['client_id' => 'client-abc', 'client_secret' => 'secret'],
      ])->save();

    $config = $this->container->get('config.factory')->getEditable("openid_connect.client.$id");
    $settings = $config->get('settings');
    unset($settings['verify_id_token'], $settings['issuer'], $settings['jwks_uri'], $settings['id_token_signing_algorithms']);
    $config->set('settings', $settings + $keep)->save();
  }

  /**
   * Returns the RAW stored settings of a client, without plugin defaults.
   *
   * @param string $id
   *   The client entity id.
   *
   * @return array
   *   The stored settings.
   */
  protected function storedSettings(string $id): array {
    return $this->container->get('config.factory')->get("openid_connect.client.$id")->get('settings');
  }

  /**
   * Missing keys are added as "warn"; existing values are never touched.
   */
  public function testPostUpdateAddsMissingSettings(): void {
    $this->createLegacyClient('legacy');
    $this->createLegacyClient('already_strict', ['verify_id_token' => 'strict']);

    // Sanity: the legacy client really has no verification settings stored.
    $this->assertArrayNotHasKey('verify_id_token', $this->storedSettings('legacy'));

    $message = openid_connect_post_update_add_id_token_verification_settings();
    $this->assertStringContainsString('2 OpenID Connect client(s)', $message);

    $settings = $this->storedSettings('legacy');
    $this->assertSame('warn', $settings['verify_id_token']);
    $this->assertSame('', $settings['issuer']);
    $this->assertSame('', $settings['jwks_uri']);
    $this->assertSame(['RS256'], $settings['id_token_signing_algorithms']);

    // An explicit administrator choice is never downgraded.
    $settings = $this->storedSettings('already_strict');
    $this->assertSame('strict', $settings['verify_id_token']);
    $this->assertSame('', $settings['issuer']);

    // Running the update again changes nothing (idempotence).
    $message = openid_connect_post_update_add_id_token_verification_settings();
    $this->assertStringContainsString('0 OpenID Connect client(s)', $message);
    $this->assertSame('warn', $this->storedSettings('legacy')['verify_id_token']);
  }

  /**
   * The update never instantiates the client plugin.
   *
   * A client whose plugin module is gone cannot be loaded through its plugin;
   * the update still migrates it and keeps its other settings as stored.
   */
  public function testPostUpdateDoesNotNeedThePlugin(): void {
    $this->container->get('config.factory')->getEditable('openid_connect.client.orphan')->setData([
      'langcode' => 'en',
      'status' => TRUE,
      'dependencies' => [],
      'id' => 'orphan',
      'label' => 'Orphan',
      'plugin' => 'missing_plugin',
      'settings' => [
        'client_id' => 'client-abc',
        'client_secret' => 'secret',
      ],
    ])->save();

    $message = openid_connect_post_update_add_id_token_verification_settings();
    $this->assertStringContainsString('1 OpenID Connect client(s)', $message);

    $this->assertSame([
      'client_id' => 'client-abc',
      'client_secret' => 'secret',
      'verify_id_token' => 'warn',
      'issuer' => '',
      'jwks_uri' => '',
      'id_token_signing_algorithms' => ['RS256'],
    ], $this->storedSettings('orphan'));
  }

  /**
   * After migration, a client without issuer / jwks_uri runs in "warn" mode.
   *
   * This is the deploy-safety net: even when a configuration import
   * reintroduces a pre-verification export (post updates run BEFORE the
   * config import under "drush deploy"), the runtime fallback stays the
   * non-blocking "warn", never "strict".
   */
  public function testMigratedAndRevertedClientsFallBackToWarn(): void {
    // Migrated client: explicit warn.
    $this->createLegacyClient('migrated');
    openid_connect_post_update_add_id_token_verification_settings();

    $storage = $this->container->get('entity_type.manager')->getStorage('openid_connect_client');
    $plugin = $storage->loadUnchanged('migrated')->getPlugin();
    $this->assertSame(IdTokenVerificationPolicy::Warn, $plugin->getIdTokenVerificationPolicy());

    // Reverted client: the import removed the keys again after the update
    // ran. The runtime fallback must still be warn.
    $this->createLegacyClient('reverted');
    $plugin = $storage->loadUnchanged('reverted')->getPlugin();
    $this->assertSame(IdTokenVerificationPolicy::Warn, $plugin->getIdTokenVerificationPolicy());
  }

}
