<?php

declare(strict_types=1);

namespace Drupal\openid_connect\Attribute;

use Drupal\Component\Plugin\Attribute\Plugin;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Defines an OpenID Connect client item attribute object.
 *
 * @see \Drupal\openid_connect\Plugin\OpenIDConnectClientManager
 * @see plugin_api
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
class OpenIDConnectClient extends Plugin {

  /**
   * Constructs an OpenIDConnectClient attribute.
   *
   * @param string $id
   *   The plugin ID.
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup|null $label
   *   (optional) The human-readable name of the OpenID Connect Client plugin.
   * @param class-string|null $deriver
   *   (optional) The deriver class.
   */
  public function __construct(
    public readonly string $id,
    public readonly ?TranslatableMarkup $label = NULL,
    public readonly ?string $deriver = NULL,
  ) {}

}
