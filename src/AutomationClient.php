<?php

declare(strict_types=1);

namespace Webmasterskaya\Unisender;

use Http\Discovery\Psr17FactoryDiscovery;
use Http\Discovery\Psr18ClientDiscovery;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Webmasterskaya\Unisender\Exception\InvalidArgumentException;
use Webmasterskaya\Unisender\Exception\NetworkException;

/**
 * PSR-18 client for UniSender automation API triggers.
 *
 * @see https://www.unisender.com/ru/support/omnikanalnost/kak-ispolzovat-api-trigger/
 */
final readonly class AutomationClient
{
    private string $endpoint;
    private ClientInterface $httpClient;
    private RequestFactoryInterface $requestFactory;
    private StreamFactoryInterface $streamFactory;
    private LoggerInterface $logger;

    /** @throws InvalidArgumentException */
    public function __construct(
        #[\SensitiveParameter]
        string $endpoint,
        ?ClientInterface $httpClient = null,
        ?RequestFactoryInterface $requestFactory = null,
        ?StreamFactoryInterface $streamFactory = null,
        ?LoggerInterface $logger = null,
        ?string $baseUri = null,
    ) {
        $triggerPath = self::triggerPath($endpoint);
        if ($triggerPath === null) {
            throw new InvalidArgumentException('Invalid UniSender automation trigger URL.');
        }

        $this->endpoint = $baseUri === null ? $endpoint : self::normalizeBaseUri($baseUri) . $triggerPath;
        $this->httpClient = $httpClient ?? Psr18ClientDiscovery::find();
        $this->requestFactory = $requestFactory ?? Psr17FactoryDiscovery::findRequestFactory();
        $this->streamFactory = $streamFactory ?? Psr17FactoryDiscovery::findStreamFactory();
        $this->logger = $logger ?? new NullLogger();
    }

    /**
     * @param array<string, mixed> $parameters
     *
     * @throws \JsonException
     * @throws NetworkException
     */
    public function trigger(#[\SensitiveParameter] array $parameters): bool
    {
        return $this->sendJson(json_encode((object) $parameters, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    /**
     * Sends a JSON object and returns whether UniSender acknowledged the trigger.
     *
     * @throws NetworkException
     */
    public function sendJson(#[\SensitiveParameter] string $payload): bool
    {
        $request = $this->requestFactory->createRequest('POST', $this->endpoint)
            ->withHeader('Accept', 'application/json')
            ->withHeader('Content-Type', 'application/json')
            ->withBody($this->streamFactory->createStream($payload));

        $this->logger->debug('UniSender automation trigger request');

        try {
            $response = $this->httpClient->sendRequest($request);
        } catch (ClientExceptionInterface) {
            // Transport exception messages can contain the secret URL.
            $this->logger->error('UniSender automation trigger transport error');
            throw new NetworkException('UniSender automation trigger transport error.');
        }

        $status = $response->getStatusCode();
        if ($status < 200 || $status >= 300) {
            $this->logger->warning('UniSender automation trigger was not acknowledged', ['status' => $status]);

            return false;
        }

        /** @var mixed $decoded */
        $decoded = json_decode((string) $response->getBody(), true);
        $accepted = is_array($decoded) && ($decoded['success'] ?? false) === true;
        if ($accepted) {
            $this->logger->info('UniSender automation trigger acknowledged', ['status' => $status]);
        } else {
            $this->logger->warning('UniSender automation trigger was not acknowledged', ['status' => $status]);
        }

        return $accepted;
    }

    private static function triggerPath(#[\SensitiveParameter] string $endpoint): ?string
    {
        if (preg_match(
            '~\Ahttps://api\.unisender\.(?:com|ru)(/(?:en|ru)/api/triggerBlock/'
            . '[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12})\z~i',
            $endpoint,
            $matches,
        ) !== 1) {
            return null;
        }

        return $matches[1];
    }

    /** @throws InvalidArgumentException */
    private static function normalizeBaseUri(string $baseUri): string
    {
        $parts = parse_url($baseUri);
        if (
            $parts === false
            || strcasecmp($parts['scheme'] ?? '', 'https') !== 0
            || filter_var($baseUri, FILTER_VALIDATE_URL) === false
            || ($parts['port'] ?? 443) === 0
            || array_intersect_key($parts, ['user' => true, 'pass' => true, 'query' => true, 'fragment' => true]) !== []
        ) {
            throw new InvalidArgumentException('Invalid UniSender automation base URI.');
        }

        $path = $parts['path'] ?? '';
        if (preg_match('#\A(?:/[a-zA-Z0-9._~-]+)*/?\z#', $path) !== 1
            || preg_match('#/(?:\.|\.\.)(?:/|\z)#', $path) === 1
        ) {
            throw new InvalidArgumentException('Invalid UniSender automation base URI path.');
        }

        return rtrim($baseUri, '/');
    }
}
