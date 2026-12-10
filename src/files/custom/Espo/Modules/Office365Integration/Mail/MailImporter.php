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

use Espo\Core\Mail\Importer;
use Espo\Core\Mail\Importer\Data as ImporterData;
use Espo\Core\Mail\MessageWrapper;
use Espo\Core\Mail\Parsers\MailMimeParser;
use Espo\Entities\Email;
use Espo\ORM\EntityManager;

/**
 * Imports raw MIME through EspoCRM's own importer, so duplicate detection (Message-ID), parent look-up,
 * threading and attachments behave exactly as for IMAP-fetched mail.
 */
class MailImporter
{
    public function __construct(
        private Importer $importer,
        private MailMimeParser $parser,
        private EntityManager $entityManager,
    ) {}

    public function import(string $mime, string $userId): ?Email
    {
        $message = new MessageWrapper(1, null, $this->parser, $mime);

        $data = ImporterData::create()
            ->withUserIdList([$userId])
            ->withAssignedUserId($userId);

        return $this->importer->import($message, $data);
    }

    public const EXISTING_NONE = 'none';
    public const EXISTING_VISIBLE = 'visible';
    public const EXISTING_LINKED = 'linked';
    public const EXISTING_MISMATCH = 'mismatch';

    /**
     * EspoCRM's importer stores at most this many characters of the subject.
     */
    private const SUBJECT_MAX_LENGTH = 255;

    /**
     * Decide what to do with a message whose Message-ID may already exist in EspoCRM.
     *
     * Message-ID is chosen by the sender, so it is not proof that the user may see an existing record. An existing
     * email is shared with the user only if they can already see it, or if the message in their mailbox matches it
     * (sender, subject and sent time). A mismatch is not imported: EspoCRM's importer would also attach the user to
     * the existing record by Message-ID.
     *
     * @param array{subject?: ?string, from?: ?string, sentDateTime?: ?string} $remote Metadata from Graph.
     * @return self::EXISTING_* constant.
     */
    public function resolveExisting(string $internetMessageId, string $userId, array $remote): string
    {
        $internetMessageId = trim($internetMessageId);

        if ($internetMessageId === '') {
            return self::EXISTING_NONE;
        }

        $bare = trim($internetMessageId, '<>');

        /** @var ?Email $email */
        $email = $this->entityManager
            ->getRDBRepository(Email::ENTITY_TYPE)
            ->where(['messageId' => ['<' . $bare . '>', $bare]])
            ->findOne();

        if (!$email) {
            return self::EXISTING_NONE;
        }

        $relation = $this->entityManager
            ->getRDBRepository(Email::ENTITY_TYPE)
            ->getRelation($email, 'users');

        if ($relation->isRelatedById($userId)) {
            return self::EXISTING_VISIBLE;
        }

        $matches = self::matches(
            $remote,
            (string) $email->get('name'),
            (string) $email->get('fromString'),
            $email->get('dateSent')
        );

        if (!$matches) {
            return self::EXISTING_MISMATCH;
        }

        $relation->relateById($userId);

        return self::EXISTING_LINKED;
    }

    /**
     * Whether the mailbox copy is the same message as the EspoCRM record: the same sender address (exactly), the same
     * subject as EspoCRM would store it, and a sent time within ten minutes.
     *
     * @param array{subject?: ?string, from?: ?string, sentDateTime?: ?string} $remote
     */
    public static function matches(array $remote, string $name, string $fromString, ?string $dateSent): bool
    {
        $from = strtolower(trim((string) ($remote['from'] ?? '')));

        if ($from === '' || !in_array($from, self::addressesIn($fromString), true)) {
            return false;
        }

        if (self::normalizeSubject((string) ($remote['subject'] ?? '')) !== self::normalizeSubject($name)) {
            return false;
        }

        $sent = strtotime((string) ($remote['sentDateTime'] ?? ''));
        $stored = $dateSent ? strtotime($dateSent . ' UTC') : false;

        return $sent !== false && $stored !== false && abs($sent - $stored) <= 600;
    }

    /**
     * The addresses in an EspoCRM from string ("Name <address>", "address", or a list of either), lowercase.
     *
     * @return string[]
     */
    public static function addressesIn(string $fromString): array
    {
        if (preg_match_all('/<([^<>\s]+@[^<>\s]+)>/', $fromString, $m)) {
            return array_map('strtolower', $m[1]);
        }

        $addresses = [];

        foreach (preg_split('/[,;\s]+/', $fromString) ?: [] as $token) {
            $token = trim($token, " \t\"'");

            if (str_contains($token, '@')) {
                $addresses[] = strtolower($token);
            }
        }

        return $addresses;
    }

    /**
     * The subject as EspoCRM's importer stores it (trimmed, a placeholder when empty, cut to 255 characters), with
     * runs of whitespace folded so header folding does not matter.
     */
    public static function normalizeSubject(string $subject): string
    {
        $subject = trim($subject);

        if ($subject === '') {
            $subject = '(No Subject)';
        }

        $subject = mb_substr($subject, 0, self::SUBJECT_MAX_LENGTH);

        return trim((string) preg_replace('/\s+/u', ' ', $subject));
    }
}
