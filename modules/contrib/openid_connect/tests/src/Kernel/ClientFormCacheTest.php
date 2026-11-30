<?php

declare(strict_types=1);

namespace Drupal\Tests\openid_connect\Kernel;

use Drupal\Core\Form\FormState;
use Drupal\KernelTests\KernelTestBase;

/**
 * Tests that the client add form can be stored in the form cache.
 *
 * On a new client, the label field has an #ajax callback. The AJAX request
 * rebuilds the form, and Drupal then writes the form to the form cache. The
 * form cache serializes the form array, so the form must not hold a Closure.
 *
 * @group openid_connect
 */
class ClientFormCacheTest extends KernelTestBase {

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
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['openid_connect', 'system']);
  }

  /**
   * Tests that a cached build of the add form is stored and can be loaded.
   */
  public function testAddFormIsCacheable(): void {
    $entity = $this->container->get('entity_type.manager')
      ->getStorage('openid_connect_client')
      ->create(['plugin' => 'generic']);
    $form_object = $this->container->get('entity_type.manager')
      ->getFormObject('openid_connect_client', 'add')
      ->setEntity($entity);

    // Core caches a form only for POST requests.
    $form_state = (new FormState())->setRequestMethod('POST');
    $form_state->setCached();

    $form_builder = $this->container->get('form_builder');
    $form = $form_builder->buildForm($form_object, $form_state);

    $cached_form_state = new FormState();
    $cached_form = $form_builder->getCache($form['#build_id'], $cached_form_state);
    $this->assertIsArray($cached_form);
    $exists = $cached_form['id']['#machine_name']['exists'];
    $this->assertIsCallable($exists);
    $this->assertSame('exists', $exists[1]);
  }

}
