<?php
/*
 * V5iD Office 365 Integration for EspoCRM
 * Copyright (C) 2026 V5iD, Inc.
 *
 * This program is free software: you can redistribute it and/or modify it under the terms of the
 * GNU Affero General Public License as published by the Free Software Foundation, either version 3
 * of the License, or (at your option) any later version. See the LICENSE file for details.
 */

namespace Espo\Modules\Office365Integration\Graph;

use Closure;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\RequestException;
use JsonException;
use Psr\Http\Message\ResponseInterface;

/**
 * A minimal Microsoft Graph v1.0 client with throttling-aware retries.
 *
 * Paths may be relative ("/me/events") or absolute URLs (nextLink / deltaLink values returned by Graph).
 * Absolute URLs are only accepted for the configured Graph host, so a tampered state value can never make
 * the client send the user's bearer token elsewhere.
 */
class GraphClient
{
    public const DEFAULT_BASE_URL = 'https://graph.microsoft.com/v1.0';

    private const MAX_ATTEMPTS = 5;
    private const MAX_RETRY_AFTER_SECONDS = 60;
    private const TIMEOUT_SECONDS = 60;

    private ClientInterface $http;
    private Closure $sleeper;
    private string $baseUrl;
    private string $baseOrigin;

    /**
     * @param Closure(): string $tokenProvider Returns a valid access token.
     * @param ?Closure(int): void $sleeper For tests.
     */
    public function __construct(
        private readonly Closure $tokenProvider,
        ?ClientInterface $http = null,
        ?Closure $sleeper = null,
        string $baseUrl = self::DEFAULT_BASE_URL,
    ) {
        $this->http = $http ?? new Client(['timeout' => self::TIMEOUT_SECONDS, 'http_errors' => false]);
        $this->sleeper = $sleeper ?? static function (int $seconds): void {
            sleep($seconds);
        };
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->baseOrigin = self::origin($this->baseUrl);
    }

    /**
     * @param array<string, scalar> $query
     * @param array<string, string> $headers
     * @return array<string, mixed>
     */
    public function get(string $path, array $query = [], array $headers = []): array
    {
        return $this->decode($this->send('GET', $path, $query, null, $headers)) ?? [];
    }

    /**
     * Get a raw (non-JSON) body, e.g. the MIME content of a message.
     */
    public function getRaw(string $path): string
    {
        return (string) $this->send('GET', $path)->getBody();
    }

    /**
     * @param array<string, mixed>|string|null $body An array is sent as JSON, a string as-is.
     * @param array<string, string> $headers
     * @param bool $idempotent Whether repeating the request is harmless (e.g. an event create carrying a
     *   transactionId). Otherwise a POST is not retried after a failure that may have happened after Graph acted.
     * @return ?array<string, mixed>
     */
    public function post(
        string $path,
        array|string|null $body = null,
        array $headers = [],
        bool $idempotent = false,
    ): ?array {
        return $this->decode($this->send('POST', $path, [], $body, $headers, $idempotent));
    }

    /**
     * @param array<string, mixed> $body
     * @return ?array<string, mixed>
     */
    public function patch(string $path, array $body): ?array
    {
        return $this->decode($this->send('PATCH', $path, [], $body));
    }

    public function delete(string $path): void
    {
        $this->send('DELETE', $path);
    }

    /**
     * @param array<string, scalar> $query
     * @param array<string, mixed>|string|null $body
     * @param array<string, string> $headers
     */
    public function send(
        string $method,
        string $path,
        array $query = [],
        array|string|null $body = null,
        array $headers = [],
        ?bool $idempotent = null,
    ): ResponseInterface {
        $url = $this->buildUrl($path, $query);

        // GET, PUT, PATCH and DELETE can be repeated safely; a POST (send mail, create a contact) only when flagged.
        $idempotent ??= $method !== 'POST';

        $options = ['headers' => $headers, 'http_errors' => false];

        if (is_array($body)) {
            $options['body'] = json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            $options['headers']['Content-Type'] = 'application/json';
        } else if (is_string($body)) {
            $options['body'] = $body;
        }

        $attempt = 0;

        while (true) {
            $attempt++;

            $options['headers']['Authorization'] = 'Bearer ' . ($this->tokenProvider)();

            try {
                $response = $this->http->request($method, $url, $options);
            } catch (ConnectException $e) {
                // The request may have reached Graph before the connection failed (e.g. a timeout): only repeat it if
                // that is harmless.
                if (!$idempotent || $attempt >= self::MAX_ATTEMPTS) {
                    throw new GraphException("Graph connection error: {$e->getMessage()}", 0, null, $e);
                }

                ($this->sleeper)($this->backoffSeconds($attempt));

                continue;
            } catch (RequestException $e) {
                $response = $e->getResponse();

                if (!$response) {
                    throw new GraphException("Graph request error: {$e->getMessage()}", 0, null, $e);
                }
            } catch (GuzzleException $e) {
                throw new GraphException("Graph request error: {$e->getMessage()}", 0, null, $e);
            }

            $status = $response->getStatusCode();

            if ($status < 400) {
                return $response;
            }

            // 429 and 503 mean Graph did not process the request (throttled / unavailable), so any request may be
            // retried. 502 and 504 are ambiguous: Graph may have completed it behind the gateway.
            $retryable = in_array($status, [429, 503], true) ||
                ($idempotent && in_array($status, [502, 504], true));

            if ($retryable && $attempt < self::MAX_ATTEMPTS) {
                ($this->sleeper)($this->retryAfterSeconds($response, $attempt));

                continue;
            }

            throw $this->createException($response);
        }
    }

    /**
     * @param array<string, scalar> $query
     */
    private function buildUrl(string $path, array $query): string
    {
        if (preg_match('#^[a-z][a-z0-9+.\-]*://#i', $path)) {
            // Same scheme, host and port as the configured Graph endpoint, or refuse.
            if (self::origin($path) !== $this->baseOrigin) {
                throw new GraphException("Refusing to call a non-Graph URL.");
            }

            $url = $path;
        } else {
            $url = $this->baseUrl . '/' . ltrim($path, '/');
        }

        if ($query) {
            $url .= (str_contains($url, '?') ? '&' : '?') . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        }

        return $url;
    }

    private static function origin(string $url): string
    {
        $parts = parse_url($url);

        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            return '';
        }

        $scheme = strtolower($parts['scheme']);
        $port = $parts['port'] ?? ($scheme === 'https' ? 443 : ($scheme === 'http' ? 80 : 0));

        return $scheme . '://' . strtolower($parts['host']) . ':' . $port;
    }

    private function retryAfterSeconds(ResponseInterface $response, int $attempt): int
    {
        $header = $response->getHeaderLine('Retry-After');

        if ($header !== '' && ctype_digit($header)) {
            return max(1, min((int) $header, self::MAX_RETRY_AFTER_SECONDS));
        }

        return $this->backoffSeconds($attempt);
    }

    private function backoffSeconds(int $attempt): int
    {
        return min(2 ** $attempt, self::MAX_RETRY_AFTER_SECONDS);
    }

    private function createException(ResponseInterface $response): GraphException
    {
        $status = $response->getStatusCode();
        $code = null;
        $message = "Graph error HTTP $status.";

        try {
            $data = json_decode((string) $response->getBody(), true, 64, JSON_THROW_ON_ERROR);

            if (is_array($data) && isset($data['error']) && is_array($data['error'])) {
                $code = isset($data['error']['code']) ? (string) $data['error']['code'] : null;
                $text = isset($data['error']['message']) ? (string) $data['error']['message'] : '';
                $message = "Graph error HTTP $status" . ($code ? " ($code)" : '') . ($text !== '' ? ": $text" : '.');
            }
        } catch (JsonException) {}

        return new GraphException($message, $status, $code);
    }

    /**
     * @return ?array<string, mixed>
     */
    private function decode(ResponseInterface $response): ?array
    {
        $body = (string) $response->getBody();

        if ($body === '') {
            return null;
        }

        try {
            $data = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new GraphException("Graph returned invalid JSON.", $response->getStatusCode(), null, $e);
        }

        return is_array($data) ? $data : null;
    }
}
