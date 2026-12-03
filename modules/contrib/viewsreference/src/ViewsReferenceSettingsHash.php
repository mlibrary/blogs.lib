<?php

namespace Drupal\viewsreference;

use Drupal\Component\Utility\Crypt;
use Drupal\Core\PrivateKey;
use Drupal\Core\Site\Settings;
use Drupal\views\ViewExecutable;

/**
 * Signs the Views Reference settings forwarded in views AJAX requests.
 *
 * The settings of a Views Reference field are passed to the client in
 * drupalSettings so that views AJAX requests (pagers, exposed filters) can
 * apply them again. Settings read back from the request are only trusted when
 * they carry a valid hash for the view and display they are applied to, so
 * the end user cannot tamper with them or apply them to another view.
 *
 * @see \Drupal\media_library\MediaLibraryState::getHash()
 * @see viewsreference_views_pre_render()
 * @see viewsreference_views_pre_view()
 */
class ViewsReferenceSettingsHash {

  /**
   * The key in the forwarded settings that holds the hash.
   */
  const HASH_KEY = 'hash';

  /**
   * Constructs a ViewsReferenceSettingsHash object.
   *
   * @param \Drupal\Core\PrivateKey $privateKey
   *   The private key service.
   */
  public function __construct(protected PrivateKey $privateKey) {}

  /**
   * Adds a hash to the settings forwarded for a view display.
   *
   * @param array $settings
   *   The (compressed) Views Reference settings to forward.
   * @param \Drupal\views\ViewExecutable $view
   *   The view the settings belong to.
   * @param string $display_id
   *   The display ID the settings belong to.
   *
   * @return array
   *   The settings, with the hash added.
   */
  public function sign(array $settings, ViewExecutable $view, string $display_id): array {
    unset($settings[static::HASH_KEY]);
    $settings[static::HASH_KEY] = $this->getHash($settings, $view, $display_id);
    return $settings;
  }

  /**
   * Returns the settings from a request when their hash is valid.
   *
   * @param array $settings
   *   The Views Reference settings taken from the request.
   * @param \Drupal\views\ViewExecutable $view
   *   The view the settings are about to be applied to.
   * @param string $display_id
   *   The display ID the settings are about to be applied to.
   *
   * @return array|null
   *   The settings without the hash, or NULL when the hash is missing or does
   *   not match the settings, the view and the display.
   */
  public function verify(array $settings, ViewExecutable $view, string $display_id): ?array {
    $hash = $settings[static::HASH_KEY] ?? NULL;
    unset($settings[static::HASH_KEY]);
    if (!is_string($hash) || $hash === '') {
      return NULL;
    }
    return hash_equals($this->getHash($settings, $view, $display_id), $hash) ? $settings : NULL;
  }

  /**
   * Gets the hash for a set of settings, a view and a display.
   *
   * @param array $settings
   *   The Views Reference settings, without the hash.
   * @param \Drupal\views\ViewExecutable $view
   *   The view.
   * @param string $display_id
   *   The display ID.
   *
   * @return string
   *   The hash.
   */
  protected function getHash(array $settings, ViewExecutable $view, string $display_id): string {
    // The settings travel as query parameters, which turns every value into a
    // string and may reorder keys. Normalize both so the hash generated when
    // rendering matches the one computed on the AJAX request. The default
    // compression only produces strings; a custom compression service should
    // do the same, as booleans and NULL do not survive the round trip.
    // @see \Drupal\viewsreference\ViewsReferenceCompressionInterface::compress()
    $settings = $this->normalize($settings);
    $data = implode(':', [
      $view->id(),
      $display_id,
      serialize($settings),
    ]);
    return Crypt::hmacBase64($data, $this->privateKey->get() . Settings::getHashSalt());
  }

  /**
   * Recursively sorts keys and casts scalar values to strings.
   *
   * @param array $settings
   *   The settings to normalize.
   *
   * @return array
   *   The normalized settings.
   */
  protected function normalize(array $settings): array {
    ksort($settings);
    foreach ($settings as $key => $value) {
      if (is_array($value)) {
        $settings[$key] = $this->normalize($value);
      }
      else {
        $settings[$key] = (string) $value;
      }
    }
    return $settings;
  }

}
