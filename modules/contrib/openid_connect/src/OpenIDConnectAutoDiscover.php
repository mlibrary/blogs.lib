<?php

declare(strict_types=1);

namespace Drupal\openid_connect;

use Drupal\Component\Serialization\Json;
use Drupal\Core\Http\ClientFactory;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use GuzzleHttp\Exception\GuzzleException;

/**
 * OpenID Connect well-known URI discovery service.
 */
class OpenIDConnectAutoDiscover {

  /**
   * The logger factory.
   *
   * @var \Drupal\Core\Logger\LoggerChannelInterface
   */
  protected LoggerChannelInterface $logger;

  /**
   * Constructs an OpenIDConnectAutoDiscover object.
   *
   * @param \Drupal\Core\Http\ClientFactory $client
   *   A Guzzle client object.
   * @param \Drupal\Core\Logger\LoggerChannelFactoryInterface $logger_factory
   *   The logger factory service.
   */
  public function __construct(protected ClientFactory $client, LoggerChannelFactoryInterface $logger_factory) {
    $this->logger = $logger_factory->get('openid_connect');
  }

  /**
   * Returns request response.
   *
   * @param string $base_url
   *   The well-known configuration base URL.
   * @param string $path
   *   The relative path of the well-known configuration.
   *
   * @return array|false
   *   The decoded metadata document, or FALSE when the request fails or the
   *   response body is not a JSON object.
   */
  public function fetch(string $base_url, string $path = '.well-known/openid-configuration'): array|false {
    try {
      $response = $this->client->fromOptions(['base_uri' => $base_url])->get($path);
      $document = Json::decode((string) $response->getBody());
      return is_array($document) ? $document : FALSE;
    }
    catch (GuzzleException $e) {
      $this->logger->warning('The auto discover URL %url seems to be broken because of error "%error".',
        ['%url' => $base_url, '%error' => $e->getMessage()]);
      return FALSE;
    }
  }

}
