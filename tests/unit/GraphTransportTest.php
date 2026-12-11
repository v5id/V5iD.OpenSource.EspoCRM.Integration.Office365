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
use Espo\Modules\Office365Integration\Mail\GraphTransport;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mime\Email;

class GraphTransportTest extends TestCase
{
    /** @var array<int, array<string, mixed>> */
    private array $history = [];

    private function transport(array $responses): GraphTransport
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->history));

        return new GraphTransport(new GraphClient(fn () => 't', new Client(['handler' => $stack]), fn () => null));
    }

    private function email(): Email
    {
        return (new Email())
            ->from('jane@contoso.com')
            ->to('bob@fabrikam.com')
            ->subject('Hello')
            ->html('<p>Hi</p>');
    }

    public function testSendsMimeInOneCallWithoutBcc(): void
    {
        $this->transport([new Response(202)])->send($this->email());

        $this->assertCount(1, $this->history);

        $request = $this->history[0]['request'];

        $this->assertSame('POST', $request->getMethod());
        $this->assertSame('/v1.0/me/sendMail', $request->getUri()->getPath());
        $this->assertSame('text/plain', $request->getHeaderLine('Content-Type'));

        $mime = base64_decode((string) $request->getBody(), true);

        $this->assertNotFalse($mime);
        $this->assertStringContainsString('Subject: Hello', $mime);
        $this->assertStringContainsString('To: bob@fabrikam.com', $mime);
    }

    public function testBccGoesThroughDraftPatchAndSend(): void
    {
        $email = $this->email()->bcc('audit@contoso.com');

        $this->transport([
            new Response(201, [], '{"id":"draft/1=="}'),
            new Response(200, [], '{"id":"draft/1=="}'),
            new Response(202),
        ])->send($email);

        $this->assertCount(3, $this->history);

        [$create, $patch, $send] = array_map(fn ($h) => $h['request'], $this->history);

        $this->assertSame('/v1.0/me/messages', $create->getUri()->getPath());
        $this->assertStringNotContainsString('audit@contoso.com', base64_decode((string) $create->getBody()));

        $this->assertSame('PATCH', $patch->getMethod());
        $this->assertSame('/v1.0/me/messages/draft%2F1%3D%3D', $patch->getUri()->getPath());
        $this->assertSame(
            ['bccRecipients' => [['emailAddress' => ['address' => 'audit@contoso.com']]]],
            json_decode((string) $patch->getBody(), true)
        );

        $this->assertSame('POST', $send->getMethod());
        $this->assertSame('/v1.0/me/messages/draft%2F1%3D%3D/send', $send->getUri()->getPath());
    }

    public function testFailedBccSendDeletesTheDraft(): void
    {
        try {
            $this->transport([
                new Response(201, [], '{"id":"d1"}'),
                new Response(400, [], '{"error":{"code":"ErrorInvalidRecipients","message":"Bad"}}'),
                new Response(204),
            ])->send($this->email()->bcc('x@y.com'));

            $this->fail();
        } catch (TransportException $e) {
            $this->assertStringContainsString('ErrorInvalidRecipients', $e->getMessage());
        }

        $this->assertSame('DELETE', $this->history[2]['request']->getMethod());
        $this->assertSame('/v1.0/me/messages/d1', $this->history[2]['request']->getUri()->getPath());
    }

    public function testRejectsOversizedMessageWithoutCallingGraph(): void
    {
        $email = $this->email()->attach(str_repeat('A', GraphTransport::MAX_MIME_BYTES), 'big.bin');

        try {
            $this->transport([])->send($email);
            $this->fail();
        } catch (TransportException $e) {
            $this->assertStringContainsString('too large', $e->getMessage());
        }

        $this->assertCount(0, $this->history);
    }

    public function testDraftWithoutIdIsFoundByMessageIdAndDeleted(): void
    {
        $email = $this->email()->bcc('x@y.com');
        $email->getHeaders()->addIdHeader('Message-ID', 'abc123@contoso.com');

        try {
            $this->transport([
                new Response(201, [], ''),
                new Response(200, [], '{"value":[{"id":"orphan"}]}'),
                new Response(204),
            ])->send($email);

            $this->fail();
        } catch (TransportException $e) {
            $this->assertStringContainsString('did not return a draft ID', $e->getMessage());
        }

        $this->assertCount(3, $this->history);

        $lookup = $this->history[1]['request'];
        parse_str($lookup->getUri()->getQuery(), $query);

        $this->assertSame('/v1.0/me/mailFolders/drafts/messages', $lookup->getUri()->getPath());
        $this->assertSame("internetMessageId eq '<abc123@contoso.com>'", $query['$filter']);
        $this->assertSame('DELETE', $this->history[2]['request']->getMethod());
        $this->assertSame('/v1.0/me/messages/orphan', $this->history[2]['request']->getUri()->getPath());
    }

    public function testLostDraftCreateResponseStillCleansUp(): void
    {
        $email = $this->email()->bcc('x@y.com');
        $email->getHeaders()->addIdHeader('Message-ID', 'lost@contoso.com');

        try {
            $this->transport([
                new Response(502, [], 'Bad gateway'),
                new Response(200, [], '{"value":[{"id":"made-anyway"}]}'),
                new Response(204),
            ])->send($email);

            $this->fail();
        } catch (TransportException) {
        }

        $this->assertSame('POST', $this->history[0]['request']->getMethod());
        $this->assertSame('/v1.0/me/messages/made-anyway', $this->history[2]['request']->getUri()->getPath());
    }
}
