<?php

declare(strict_types=1);

namespace Drupal\openid_connect;

use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * The id_token verification policies of an OpenID Connect client.
 *
 * The values are stored in the "verify_id_token" client setting. A plain
 * OAuth 2.0 client has no id_token, so it has no policy.
 *
 * @see https://www.drupal.org/node/3616046
 */
enum IdTokenVerificationPolicy: string {

  case Strict = 'strict';
  case Warn = 'warn';
  case Disabled = 'disabled';

  /**
   * Returns the label of the policy.
   *
   * @return \Drupal\Core\StringTranslation\TranslatableMarkup
   *   The label.
   */
  public function label(): TranslatableMarkup {
    return match ($this) {
      self::Strict => new TranslatableMarkup('Strict: deny login if the id_token cannot be verified (recommended)'),
      self::Warn => new TranslatableMarkup('Warn: log a warning but allow login (for staged rollout)'),
      self::Disabled => new TranslatableMarkup('Disabled: do not verify (insecure)'),
    };
  }

  /**
   * Returns the policies as form options.
   *
   * @return \Drupal\Core\StringTranslation\TranslatableMarkup[]
   *   The labels, keyed by the stored value.
   */
  public static function options(): array {
    $options = [];
    foreach (self::cases() as $policy) {
      $options[$policy->value] = $policy->label();
    }
    return $options;
  }

}
