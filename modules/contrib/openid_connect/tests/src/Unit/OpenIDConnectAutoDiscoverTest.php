<?php

declare(strict_types=1);

namespace Drupal\Tests\openid_connect\Unit;

use Drupal\Core\Http\ClientFactory;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\openid_connect\OpenIDConnectAutoDiscover;
use Drupal\Tests\UnitTestCase;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;

/**
 * Tests the OpenID Connect discovery document fetcher.
 *
 * @coversDefaultClass \Drupal\openid_connect\OpenIDConnectAutoDiscover
 * @group openid_connect
 */
class OpenIDConnectAutoDiscoverTest extends UnitTestCase {

  /**
   * Tests the result of fetching a discovery document.
   *
   * @param string $body
   *   The response body returned by the provider.
   * @param array|false $expected
   *   The expected fetch() result.
   *
   * @covers ::fetch
   * @dataProvider dataProviderForFetch
   */
  public function testFetch(string $body, array|false $expected): void {
    $logger = $this->createMock(LoggerChannelInterface::class);
    $logger->expects($this->never())
      ->method('warning');

    $this->assertSame($expected, $this->createAutoDiscover(new Response(200, [], $body), $logger)->fetch('https://idp.example.com'));
  }

  /**
   * Data provider for testFetch().
   *
   * @return array[]
   *   Test parameters to pass to testFetch().
   */
  public static function dataProviderForFetch(): array {
    return [
      'JSON object' => [
        '{"issuer":"https://idp.example.com"}',
        ['issuer' => 'https://idp.example.com'],
      ],
      'Malformed JSON' => ['<html>Not found</html>', FALSE],
      'JSON string' => ['"https://idp.example.com"', FALSE],
      'JSON number' => ['42', FALSE],
      'JSON null' => ['null', FALSE],
      'Empty body' => ['', FALSE],
    ];
  }

  /**
   * Tests that a failed request is logged and returns FALSE.
   *
   * @param \GuzzleHttp\Psr7\Response|\Throwable $response
   *   The response, or exception, the HTTP client returns.
   *
   * @covers ::fetch
   * @dataProvider dataProviderForFetchRequestFailure
   */
  public function testFetchRequestFailure(Response|\Throwable $response): void {
    $logger = $this->createMock(LoggerChannelInterface::class);
    $logger->expects($this->once())
      ->method('warning');

    $this->assertFalse($this->createAutoDiscover($response, $logger)->fetch('https://idp.example.com'));
  }

  /**
   * Data provider for testFetchRequestFailure().
   *
   * @return array[]
   *   Test parameters to pass to testFetchRequestFailure().
   */
  public static function dataProviderForFetchRequestFailure(): array {
    $request = new Request('GET', 'https://idp.example.com/.well-known/openid-configuration');
    return [
      'HTTP error response' => [new Response(404)],
      'Connection failure' => [new ConnectException('Connection refused', $request)],
    ];
  }

  /**
   * Creates the service under test with a mocked HTTP response.
   *
   * @param \GuzzleHttp\Psr7\Response|\Throwable $response
   *   The response, or exception, the HTTP client returns.
   * @param \Drupal\Core\Logger\LoggerChannelInterface $logger
   *   The openid_connect logger channel.
   *
   * @return \Drupal\openid_connect\OpenIDConnectAutoDiscover
   *   The service under test.
   */
  protected function createAutoDiscover(Response|\Throwable $response, LoggerChannelInterface $logger): OpenIDConnectAutoDiscover {
    $client = new Client(['handler' => HandlerStack::create(new MockHandler([$response]))]);
    $clientFactory = $this->createMock(ClientFactory::class);
    $clientFactory->method('fromOptions')
      ->willReturn($client);

    $loggerFactory = $this->createMock(LoggerChannelFactoryInterface::class);
    $loggerFactory->method('get')
      ->with('openid_connect')
      ->willReturn($logger);

    return new OpenIDConnectAutoDiscover($clientFactory, $loggerFactory);
  }

}
