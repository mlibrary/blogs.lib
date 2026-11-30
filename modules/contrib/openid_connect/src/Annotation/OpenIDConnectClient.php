<?php

declare(strict_types=1);

namespace Drupal\openid_connect\Annotation;

use Drupal\Component\Annotation\Plugin;
use Drupal\Core\Annotation\Translation;

/**
 * Defines a OpenID Connect client item annotation object.
 *
 * @see \Drupal\openid_connect\Plugin\OpenIDConnectClientManager
 * @see plugin_api
 *
 * @Annotation
 */
class OpenIDConnectClient extends Plugin {

  /**
   * The plugin ID.
   *
   * @var string
   */
  public string $id;

  /**
   * The human-readable name of the OpenID Connect Client plugin.
   *
   * @var \Drupal\Core\Annotation\Translation
   *
   * @ingroup plugin_translatable
   */
  public Translation $label;

}
