<?php

declare(strict_types=1);

namespace Drupal\Tests\openid_connect\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\openid_connect\Entity\OpenIDConnectClientEntity;

/**
 * Tests duplicating an OpenID Connect client entity.
 *
 * @coversDefaultClass \Drupal\openid_connect\Entity\OpenIDConnectClientEntity
 * @group openid_connect
 */
class ClientEntityDuplicateTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'externalauth',
    'file',
    'openid_connect',
    'system',
    'user',
  ];

  /**
   * Tests that a client can be duplicated and the duplicate saved.
   *
   * EntityBase::createDuplicate() sets the ID to NULL, so the ID property must
   * accept NULL.
   *
   * @covers ::createDuplicate
   */
  public function testCreateDuplicate(): void {
    $client = OpenIDConnectClientEntity::create([
      'id' => 'original',
      'label' => 'Original',
      'plugin' => 'generic',
      'settings' => [
        'client_id' => 'client',
        'client_secret' => 'secret',
      ],
    ]);
    $client->save();

    $duplicate = $client->createDuplicate();

    $this->assertNull($duplicate->id());
    $this->assertTrue($duplicate->isNew());
    $this->assertNotSame($client->uuid(), $duplicate->uuid());
    $this->assertSame('Original', $duplicate->label());
    $this->assertSame('generic', $duplicate->getPluginId());
    $this->assertSame('client', $duplicate->getPlugin()->getConfiguration()['client_id']);

    $duplicate->set('id', 'copy');
    $duplicate->save();

    $this->assertInstanceOf(OpenIDConnectClientEntity::class, OpenIDConnectClientEntity::load('copy'));
    $this->assertInstanceOf(OpenIDConnectClientEntity::class, OpenIDConnectClientEntity::load('original'));
  }

}
