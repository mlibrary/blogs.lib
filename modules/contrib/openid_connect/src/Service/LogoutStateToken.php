<?php

declare(strict_types=1);

namespace Drupal\openid_connect\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Utility\Crypt;
use Drupal\Component\Utility\Unicode;
use Drupal\Component\Utility\UrlHelper;
use Drupal\Core\PrivateKey;
use Drupal\Core\Site\Settings;

/**
 * Carries a logout destination through the provider in the "state" parameter.
 *
 * The session is destroyed on logout, so the destination is signed instead of
 * stored.
 *
 * @see https://openid.net/specs/openid-connect-rpinitiated-1_0.html#RPLogout
 */
final class LogoutStateToken {

  /**
   * Seconds a state token stays valid.
   *
   * Some providers ask the user to confirm the logout first.
   */
  public const LIFETIME = 3600;

  /**
   * Constructs the logout state token service.
   */
  public function __construct(
    protected readonly PrivateKey $privateKey,
    protected readonly TimeInterface $time,
  ) {}

  /**
   * Creates a signed state token for a local destination.
   *
   * @param string $destination
   *   The destination, in the format of the "destination" query parameter.
   *
   * @return string|null
   *   The state token, or NULL if the destination is not local.
   */
  public function create(string $destination): ?string {
    if (!$this->isLocal($destination)) {
      return NULL;
    }
    $payload = $this->base64UrlEncode(json_encode([
      'd' => $destination,
      'e' => $this->time->getRequestTime() + self::LIFETIME,
    ], JSON_THROW_ON_ERROR));
    return $payload . '.' . $this->sign($payload);
  }

  /**
   * Returns the destination of a valid state token.
   *
   * @param string $state
   *   The state token returned by the provider.
   *
   * @return string|null
   *   The destination, or NULL if the token is invalid, expired or not local.
   */
  public function getDestination(string $state): ?string {
    $parts = explode('.', $state);
    if (count($parts) !== 2 || !hash_equals($this->sign($parts[0]), $parts[1])) {
      return NULL;
    }
    $data = json_decode($this->base64UrlDecode($parts[0]), TRUE);
    if (!is_array($data) || !is_string($data['d'] ?? NULL) || !is_int($data['e'] ?? NULL)) {
      return NULL;
    }
    if ($data['e'] < $this->time->getRequestTime() || !$this->isLocal($data['d'])) {
      return NULL;
    }
    return $data['d'];
  }

  /**
   * Checks that a destination stays on this site.
   */
  protected function isLocal(string $destination): bool {
    return $destination !== ''
      // The token holds the destination as JSON, which needs valid UTF-8.
      // UrlHelper::isExternal() also refuses invalid UTF-8, but only because
      // its preg_match() fails on it.
      && Unicode::validateUtf8($destination)
      && !UrlHelper::isExternal($destination)
      // Browsers treat "/\" like "//", a protocol-relative URL.
      && !str_starts_with(str_replace('\\', '/', $destination), '//');
  }

  /**
   * Signs a payload.
   */
  protected function sign(string $payload): string {
    // The prefix keeps the signature from being valid for other purposes.
    return Crypt::hmacBase64('openid_connect_logout:' . $payload, $this->privateKey->get() . Settings::getHashSalt());
  }

  /**
   * Encodes a string as URL-safe base64.
   */
  protected function base64UrlEncode(string $data): string {
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
  }

  /**
   * Decodes URL-safe base64.
   */
  protected function base64UrlDecode(string $data): string {
    return (string) base64_decode(strtr($data, '-_', '+/'), TRUE);
  }

}
