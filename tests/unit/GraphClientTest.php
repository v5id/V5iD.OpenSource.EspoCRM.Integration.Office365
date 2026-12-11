<?php
/*
 * V5iD Office 365 Integration for EspoCRM
 * Copyright (C) 2026 V5iD, Inc.
 *
 * This program is free software: you can redistribute it and/or modify it under the terms of the
 * GNU Affero General Public License as published by the Free Software Foundation, either version 3
 * of the License, or (at your option) any later version. See the LICENSE file for details.
 */

namespace Tests\Unit;

use Espo\Modules\Office365Integration\Graph\GraphClient;
use Espo\Modules\Office365Integration\Graph\GraphException;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

class GraphClientTest extends TestCase
{
    /** @var array<int, array<string, mixed>> */
    private array $history = [];

    /** @var int[] */
    private array $sleeps = [];

    private function client(array $responses): GraphClient
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->history));

        return new GraphClient(
            fn () => 'token-123',
            new Client(['handler' => $stack]),
            function (int $s) { $this->sleeps[] = $s; }
        );
    }

    public function testRetriesThrottledRequestUsingRetryAfter(): void
    {
        $client = $this->client([
            new Response(429, ['Retry-After' => '7']),
            new Response(503),
            new Response(200, [], '{"id":"1"}'),
        ]);

        $this->assertSame(['id' => '1'], $client->get('/me'));
        $this->assertSame([7, 4], $this->sleeps);
        $this->assertCount(3, $this->history);
        $this->assertSame('Bearer token-123', $this->history[0]['request']->getHeaderLine('Authorization'));
        $this->assertSame('https://graph.microsoft.com/v1.0/me', (string) $this->history[0]['request']->getUri());
    }

    public function testParsesGraphError(): void
    {
        $client = $this->client([
            new Response(404, [], '{"error":{"code":"ErrorItemNotFound","message":"Not found."}}'),
        ]);

        try {
            $client->get('/me/events/x');
            $this->fail();
        } catch (GraphException $e) {
            $this->assertTrue($e->isNotFound());
            $this->assertSame('ErrorItemNotFound', $e->getErrorCode());
            $this->assertStringContainsString('Not found.', $e->getMessage());
        }
    }

    public function testSyncStateErrors(): void
    {
        $this->assertTrue((new GraphException('x', 410))->isSyncStateInvalid());
        $this->assertTrue((new GraphException('x', 400, 'SyncStateNotFound'))->isSyncStateInvalid());
        $this->assertFalse((new GraphException('x', 400, 'BadRequest'))->isSyncStateInvalid());
    }

    public function testFollowsAbsoluteGraphLinks(): void
    {
        $client = $this->client([new Response(200, [], '{"value":[]}')]);

        $client->get('https://graph.microsoft.com/v1.0/me/calendarView/delta?$deltatoken=abc');

        $this->assertSame(
            'https://graph.microsoft.com/v1.0/me/calendarView/delta?$deltatoken=abc',
            (string) $this->history[0]['request']->getUri()
        );
    }

    public function testRefusesForeignHostSoTokenCannotLeak(): void
    {
        $client = $this->client([new Response(200)]);

        $this->expectException(GraphException::class);

        $client->get('https://evil.example.com/steal');
    }

    public function testRefusesPlainHttpGraphUrl(): void
    {
        $client = $this->client([new Response(200)]);

        $this->expectException(GraphException::class);

        $client->get('http://graph.microsoft.com/v1.0/me');
    }

    public function testRefusesOtherPortOnGraphHost(): void
    {
        $client = $this->client([new Response(200)]);

        $this->expectException(GraphException::class);

        $client->get('https://graph.microsoft.com:8443/v1.0/me');
    }

    public function testRefusesLookalikeHost(): void
    {
        $client = $this->client([new Response(200)]);

        $this->expectException(GraphException::class);

        $client->get('https://graph.microsoft.com.evil.example/v1.0/me');
    }

    public function testQueryAndJsonBody(): void
    {
        $client = $this->client([new Response(201, [], '{"id":"e1","changeKey":"ck"}')]);

        $result = $client->post('/me/events', ['subject' => 'A/B']);

        $this->assertSame('e1', $result['id']);

        $request = $this->history[0]['request'];
        $this->assertSame('application/json', $request->getHeaderLine('Content-Type'));
        $this->assertSame('{"subject":"A/B"}', (string) $request->getBody());
    }

    public function testRawBodyForMime(): void
    {
        $client = $this->client([new Response(202)]);

        $this->assertNull($client->post('/me/sendMail', 'TUlNRQ==', ['Content-Type' => 'text/plain']));

        $request = $this->history[0]['request'];
        $this->assertSame('text/plain', $request->getHeaderLine('Content-Type'));
        $this->assertSame('TUlNRQ==', (string) $request->getBody());
    }

    public function testGivesUpAfterMaxAttempts(): void
    {
        $client = $this->client(array_fill(0, 5, new Response(429)));

        $this->expectException(GraphException::class);

        try {
            $client->get('/me');
        } finally {
            $this->assertCount(4, $this->sleeps);
        }
    }

    public function testPostIsNotRetriedAfterAmbiguousGatewayError(): void
    {
        // 504: Graph may already have sent the email behind the gateway.
        $client = $this->client([new Response(504), new Response(202)]);

        try {
            $client->post('/me/sendMail', 'TUlNRQ==', ['Content-Type' => 'text/plain']);
            $this->fail();
        } catch (GraphException $e) {
            $this->assertSame(504, $e->getStatus());
        }

        $this->assertCount(1, $this->history);
    }

    public function testPostIsNotRetriedAfterConnectionFailure(): void
    {
        $client = $this->client([
            new ConnectException('timed out', new Request('POST', 'https://graph.microsoft.com/v1.0/me/sendMail')),
            new Response(202),
        ]);

        try {
            $client->post('/me/sendMail', 'TUlNRQ==');
            $this->fail();
        } catch (GraphException $e) {
            $this->assertTrue($e->isTransportError());
        }

        $this->assertCount(0, $this->sleeps);
    }

    public function testPostIsRetriedWhenGraphDidNotProcessIt(): void
    {
        $client = $this->client([new Response(429, ['Retry-After' => '1']), new Response(503), new Response(202)]);

        $client->post('/me/sendMail', 'TUlNRQ==');

        $this->assertCount(3, $this->history);
    }

    public function testIdempotentPostIsRetriedAfterGatewayError(): void
    {
        $client = $this->client([new Response(502), new Response(201, [], '{"id":"e1"}')]);

        $this->assertSame('e1', $client->post('/me/events', ['transactionId' => 'x'], [], true)['id']);
        $this->assertCount(2, $this->history);
    }

    public function testGetIsRetriedAfterGatewayError(): void
    {
        $client = $this->client([new Response(504), new Response(200, [], '{"id":"me"}')]);

        $this->assertSame('me', $client->get('/me')['id']);
    }
}
