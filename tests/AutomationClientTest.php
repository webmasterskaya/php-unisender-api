<?php

declare(strict_types=1);

namespace Webmasterskaya\Unisender\Tests;

use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;
use Webmasterskaya\Unisender\AutomationClient;
use Webmasterskaya\Unisender\Exception\InvalidArgumentException;
use Webmasterskaya\Unisender\Exception\NetworkException;

final class AutomationClientTest extends TestCase
{
    private const ENDPOINT = 'https://api.unisender.ru/ru/api/triggerBlock/00000000-0000-0000-0000-000000000000';

    public function testDiscoversInstalledPsrImplementations(): void
    {
        self::assertInstanceOf(AutomationClient::class, new AutomationClient(self::ENDPOINT));
    }

    public function testSendsJsonToTriggerWithDiscoveredFactories(): void
    {
        $http = $this->createMock(ClientInterface::class);
        $http->expects(self::once())->method('sendRequest')->willReturnCallback(
            static function (RequestInterface $request): ResponseInterface {
                self::assertSame('POST', $request->getMethod());
                self::assertSame(self::ENDPOINT, (string) $request->getUri());
                self::assertSame('application/json', $request->getHeaderLine('Content-Type'));
                self::assertSame('{"email":"buyer@example.invalid","seeds":[{"name":"Томат"}]}', (string) $request->getBody());

                return new Response(200, [], '{"success":true}');
            },
        );
        $client = new AutomationClient(self::ENDPOINT, httpClient: $http);

        self::assertTrue($client->trigger(['email' => 'buyer@example.invalid', 'seeds' => [['name' => 'Томат']]]));
    }

    public function testRejectsAnUntrustedEndpointBeforeMakingARequest(): void
    {
        $http = $this->createMock(ClientInterface::class);
        $http->expects(self::never())->method('sendRequest');
        $factory = new HttpFactory();

        $this->expectException(InvalidArgumentException::class);
        new AutomationClient(str_replace('unisender.ru', 'unisender.ru.example.invalid', self::ENDPOINT), $http, $factory, $factory);
    }

    public function testSendsThroughAnExplicitReverseProxyAndLogsOnlyTheHttpStatus(): void
    {
        $http = $this->createMock(ClientInterface::class);
        $http->expects(self::once())->method('sendRequest')->willReturnCallback(
            static function (RequestInterface $request): ResponseInterface {
                self::assertSame(
                    'https://proxy.example.invalid:8443/unisender/ru/api/triggerBlock/00000000-0000-0000-0000-000000000000',
                    (string) $request->getUri(),
                );

                return new Response(202, [], '{"success":true,"email":"buyer@example.invalid"}');
            },
        );
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('debug')->with('UniSender automation trigger request', []);
        $logger->expects(self::once())->method('info')->with('UniSender automation trigger acknowledged', ['status' => 202]);
        $factory = new HttpFactory();
        $client = new AutomationClient(
            self::ENDPOINT,
            $http,
            $factory,
            $factory,
            logger: $logger,
            baseUri: 'https://proxy.example.invalid:8443/unisender/',
        );

        self::assertTrue($client->trigger(['email' => 'buyer@example.invalid']));
    }

    #[DataProvider('invalidProxyBaseUris')]
    public function testRejectsAnInvalidProxyBaseUri(string $baseUri): void
    {
        $http = $this->createMock(ClientInterface::class);
        $http->expects(self::never())->method('sendRequest');
        $factory = new HttpFactory();

        $this->expectException(InvalidArgumentException::class);
        new AutomationClient(self::ENDPOINT, $http, $factory, $factory, baseUri: $baseUri);
    }

    /** @return iterable<string, array{string}> */
    public static function invalidProxyBaseUris(): iterable
    {
        yield 'cleartext transport' => ['http://proxy.example.invalid'];
        yield 'relative URL' => ['//proxy.example.invalid'];
        yield 'user info' => ['https://user:pass@proxy.example.invalid'];
        yield 'query string' => ['https://proxy.example.invalid/base?key=value'];
        yield 'fragment' => ['https://proxy.example.invalid/base#fragment'];
        yield 'parent segment' => ['https://proxy.example.invalid/base/../other'];
        yield 'encoded segment' => ['https://proxy.example.invalid/base/%2e%2e'];
    }

    public function testRequiresBothSuccessfulHttpStatusAndAnAcknowledgement(): void
    {
        $http = $this->createMock(ClientInterface::class);
        $http->expects(self::exactly(3))->method('sendRequest')->willReturn(
            new Response(302, [], '{"success":true}'),
            new Response(200, [], '{invalid json'),
            new Response(200, [], '{"success":false}'),
        );
        $factory = new HttpFactory();
        $client = new AutomationClient(self::ENDPOINT, $http, $factory, $factory);

        self::assertFalse($client->sendJson('{}'));
        self::assertFalse($client->sendJson('{}'));
        self::assertFalse($client->sendJson('{}'));
    }

    public function testTransportExceptionDoesNotExposeTheTriggerUrl(): void
    {
        $error = new class ('Failed URL: ' . self::ENDPOINT) extends \RuntimeException implements ClientExceptionInterface {};
        $http = $this->createMock(ClientInterface::class);
        $http->expects(self::once())->method('sendRequest')->willThrowException($error);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')->with('UniSender automation trigger transport error', []);
        $factory = new HttpFactory();
        $client = new AutomationClient(self::ENDPOINT, $http, $factory, $factory, logger: $logger);

        try {
            $client->sendJson('{}');
            self::fail('Expected network error.');
        } catch (NetworkException $exception) {
            self::assertStringNotContainsString(self::ENDPOINT, $exception->getMessage());
            self::assertNull($exception->getPrevious());
        }
    }
}
