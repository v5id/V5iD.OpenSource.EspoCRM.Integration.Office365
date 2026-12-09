<?php
/*
 * V5iD Office 365 Integration for EspoCRM
 * Copyright (C) 2026 V5iD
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
        $draftId = '';

        try {
            if (!$bcc) {
                $this->client->post('/me/sendMail', $mime, $headers);

                return;
            }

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
        } catch (GraphException|AuthException $e) {
            if ($draftId !== '') {
                try {
                    $this->client->delete('/me/messages/' . rawurlencode($draftId));
                } catch (GraphException|AuthException) {}
            }

            throw new TransportException("Microsoft 365: " . $e->getMessage(), 0, $e);
        }
    }

    public function __toString(): string
    {
        return 'office365+graph://me';
    }
}
