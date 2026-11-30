<?php

declare(strict_types=1);

namespace Drupal\openid_connect\Entity;

use Drupal\Core\Config\Entity\ConfigEntityBase;
use Drupal\Core\Entity\Attribute\ConfigEntityType;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\externalauth\AuthmapInterface;
use Drupal\openid_connect\Controller\OpenIDConnectClientListBuilder;
use Drupal\openid_connect\Form\OpenIDConnectClientAddForm;
use Drupal\openid_connect\Form\OpenIDConnectClientDeleteForm;
use Drupal\openid_connect\Form\OpenIDConnectClientEditForm;
use Drupal\openid_connect\OpenIDConnectClientEntityInterface;
use Drupal\openid_connect\Plugin\OpenIDConnectClientCollection;
use Drupal\openid_connect\Plugin\OpenIDConnectClientInterface;
use Drupal\openid_connect\Plugin\OpenIDConnectClientManager;

/**
 * Defines the OpenID Connect client entity.
 *
 * @ConfigEntityType(
 *   id = "openid_connect_client",
 *   label = @Translation("OpenID Connect client"),
 *   admin_permission = "administer openid connect clients",
 *   handlers = {
 *     "list_builder" = "Drupal\openid_connect\Controller\OpenIDConnectClientListBuilder",
 *     "form" = {
 *       "add" = "Drupal\openid_connect\Form\OpenIDConnectClientAddForm",
 *       "edit" = "Drupal\openid_connect\Form\OpenIDConnectClientEditForm",
 *       "delete" = "Drupal\openid_connect\Form\OpenIDConnectClientDeleteForm",
 *     }
 *   },
 *   config_prefix = "client",
 *   entity_keys = {
 *     "id" = "id",
 *     "label" = "label",
 *     "status" = "status"
 *   },
 *   links = {
 *     "edit-form" = "/admin/config/people/openid-connect/{openid_connect_client}/edit",
 *     "delete-form" = "/admin/config/people/openid-connect/{openid_connect_client}/delete",
 *     "enable" = "/admin/config/people/openid-connect/{openid_connect_client}/enable",
 *     "disable" = "/admin/config/people/openid-connect/{openid_connect_client}/disable",
 *     "collection" = "/admin/config/people/openid-connect",
 *   },
 *   config_export = {
 *     "id",
 *     "label",
 *     "plugin",
 *     "settings",
 *   }
 * )
 *
 * The annotation is kept for Drupal 10, which discovers entity types by
 * annotation only. Drupal 11.1 and later use the attribute and ignore the
 * annotation.
 *
 * @todo Remove the annotation once the minimum core version is 11.1.
 */
#[ConfigEntityType(
  id: 'openid_connect_client',
  label: new TranslatableMarkup('OpenID Connect client'),
  config_prefix: 'client',
  entity_keys: [
    'id' => 'id',
    'label' => 'label',
    'status' => 'status',
  ],
  handlers: [
    'list_builder' => OpenIDConnectClientListBuilder::class,
    'form' => [
      'add' => OpenIDConnectClientAddForm::class,
      'edit' => OpenIDConnectClientEditForm::class,
      'delete' => OpenIDConnectClientDeleteForm::class,
    ],
  ],
  links: [
    'edit-form' => '/admin/config/people/openid-connect/{openid_connect_client}/edit',
    'delete-form' => '/admin/config/people/openid-connect/{openid_connect_client}/delete',
    'enable' => '/admin/config/people/openid-connect/{openid_connect_client}/enable',
    'disable' => '/admin/config/people/openid-connect/{openid_connect_client}/disable',
    'collection' => '/admin/config/people/openid-connect',
  ],
  admin_permission: 'administer openid connect clients',
  config_export: [
    'id',
    'label',
    'plugin',
    'settings',
  ],
)]
class OpenIDConnectClientEntity extends ConfigEntityBase implements OpenIDConnectClientEntityInterface {

  /**
   * The OpenID Connect client ID.
   */
  public ?string $id;

  /**
   * The OpenID Connect client label.
   *
   * @var string
   */
  public string $label;

  /**
   * The plugin instance ID.
   *
   * @var string
   */
  protected string $plugin;

  /**
   * The plugin instance settings.
   *
   * @var array
   */
  protected array $settings = [];

  /**
   * The OpenID Connect plugin manager.
   *
   * @var \Drupal\openid_connect\Plugin\OpenIDConnectClientManager
   */
  protected OpenIDConnectClientManager $pluginManager;

  /**
   * The external authmap service.
   *
   * @var \Drupal\externalauth\AuthmapInterface
   */
  protected AuthmapInterface $authmap;

  /**
   * The plugin collection that holds the openid_connect_client for this entity.
   *
   * @var \Drupal\openid_connect\Plugin\OpenIDConnectClientCollection
   */
  protected ?OpenIDConnectClientCollection $pluginCollection = NULL;

  /**
   * {@inheritdoc}
   */
  public function __construct(array $values, $entity_type) {
    parent::__construct($values, $entity_type);
    $this->pluginManager = \Drupal::service('plugin.manager.openid_connect_client');
    $this->authmap = \Drupal::service('externalauth.authmap');
  }

  /**
   * {@inheritdoc}
   */
  public function getPlugin() : OpenIDConnectClientInterface {
    return $this->getPluginCollection()->get($this->plugin);
  }

  /**
   * {@inheritdoc}
   */
  public function getPluginId(): string {
    return $this->plugin;
  }

  /**
   * Encapsulates creation of the OpenID Connect client's LazyPluginCollection.
   *
   * @return \Drupal\openid_connect\Plugin\OpenIDConnectClientCollection
   *   The OpenID Connect client plugin collection.
   */
  protected function getPluginCollection(): OpenIDConnectClientCollection {
    if (!$this->pluginCollection) {
      $this->pluginCollection = new OpenIDConnectClientCollection(
        $this->pluginManager,
        $this->plugin,
        $this->get('settings'),
        $this->id()
      );
    }
    return $this->pluginCollection;
  }

  /**
   * {@inheritdoc}
   */
  public function getPluginCollections(): array {
    return ['settings' => $this->getPluginCollection()];
  }

  /**
   * {@inheritdoc}
   */
  public function delete(): void {
    // Delete all entries in the authmap for this client.
    $this->authmap->deleteProvider('open_connect.' . $this->id());

    parent::delete();
  }

}
