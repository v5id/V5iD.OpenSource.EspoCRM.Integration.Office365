<?php
/*
 * V5iD Office 365 Integration for EspoCRM
 * Copyright (C) 2026 V5iD, Inc.
 *
 * This program is free software: you can redistribute it and/or modify it under the terms of the
 * GNU Affero General Public License as published by the Free Software Foundation, either version 3
 * of the License, or (at your option) any later version. See the LICENSE file for details.
 */

namespace Espo\Modules\Office365Integration\Mail;

use Espo\Modules\Office365Integration\Graph\AuthException;
use Espo\Modules\Office365Integration\Graph\GraphClient;
use Espo\Modules\Office365Integration\Graph\GraphException;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Throwable;

/**
 * Sends the MIME message EspoCRM built through Microsoft Graph.
 *
 * Symfony strips the Bcc header when serializing a message, and Graph's MIME send has no separate recipient
 * list. Messages with Bcc recipients are therefore created as a draft from MIME, given their Bcc recipients
 * through JSON, then sent.
 */
class GraphTransport extends AbstractTransport
{
    /**
     * Graph rejects request bodies over ~4 MB; base64 adds a third.
     */
    public const MAX_MIME_BYTES = 3 * 1024 * 1024 - 64 * 1024;

    public function __construct(private GraphClient $client)
    {
        parent::__construct();
    }

    protected function doSend(SentMessage $message): void
    {
        $raw = $message->toString();

        if (strlen($raw) > self::MAX_MIME_BYTES) {
            throw new TransportException(
                "The message is too large to send through Microsoft Graph (limit is about 3 MB including " .
                "attachments)."
            );
        }

        $original = $message->getOriginalMessage();
        $bcc = $original instanceof Email ? $original->getBcc() : [];

        $mime = base64_encode($raw);
        $headers = ['Content-Type' => 'text/plain'];

        if (!$bcc) {
            try {
                $this->client->post('/me/sendMail', $mime, $headers);
            } catch (GraphException|AuthException $e) {
                throw new TransportException("Microsoft 365: " . $e->getMessage(), 0, $e);
            }

            return;
        }

        // Graph's MIME send has no Bcc support: create a draft, add the Bcc recipients, send it.
        $draftId = '';

        try {
            $draft = $this->client->post('/me/messages', $mime, $headers);
            $draftId = is_array($draft) ? (string) ($draft['id'] ?? '') : '';

            if ($draftId === '') {
                throw new TransportException("Microsoft Graph did not return a draft ID.");
            }

            $path = '/me/messages/' . rawurlencode($draftId);

            $this->client->patch($path, [
                'bccRecipients' => array_map(
                    static fn (Address $a) => ['emailAddress' => array_filter([
                        'address' => $a->getAddress(),
                        'name' => $a->getName() ?: null,
                    ])],
                    $bcc
                ),
            ]);

            $this->client->post($path . '/send');
        } catch (Throwable $e) {
            // Whatever failed after the draft request, do not leave the message in the user's Drafts folder.
            $this->discardDraft($draftId, $message->getMessageId());

            if ($e instanceof GraphException || $e instanceof AuthException) {
                throw new TransportException("Microsoft 365: " . $e->getMessage(), 0, $e);
            }

            throw $e;
        }
    }

    /**
     * Delete a draft left by a failed send. Without its ID (no or a malformed response) it is found by its
     * Message-ID, which Graph keeps from the MIME content.
     */
    private function discardDraft(string $draftId, string $messageId): void
    {
        try {
            if ($draftId === '' && $messageId !== '') {
                $page = $this->client->get('/me/mailFolders/drafts/messages', [
                    '$filter' => "internetMessageId eq '" . str_replace("'", "''", '<' . trim($messageId, '<>') . '>') . "'",
                    '$select' => 'id',
                    '$top' => 1,
                ]);

                $draftId = (string) ($page['value'][0]['id'] ?? '');
            }

            if ($draftId !== '') {
                $this->client->delete('/me/messages/' . rawurlencode($draftId));
            }
        } catch (GraphException|AuthException) {
            // Best effort: the send already failed and that error is what the user needs to see.
        }
    }

    public function __toString(): string
    {
        return 'office365+graph://me';
    }
}
