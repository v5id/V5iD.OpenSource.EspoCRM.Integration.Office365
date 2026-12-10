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

use Espo\Core\FileStorage\Manager as FileStorageManager;
use Espo\Core\Mail\Importer;
use Espo\Core\Mail\Importer\Data as ImporterData;
use Espo\Core\Mail\MessageWrapper;
use Espo\Core\Mail\Parsers\MailMimeParser;
use Espo\Entities\Attachment;
use Espo\Entities\Email;
use Espo\Modules\Office365Integration\Sync\RecordAccess;
use Espo\ORM\EntityManager;
use Throwable;
use ZBateson\MailMimeParser\Message as MimeMessage;
use ZBateson\MailMimeParser\Message\MimePart;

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
        private RecordAccess $recordAccess,
        private FileStorageManager $fileStorageManager,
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
    /** Headers match: compare the downloaded message's content before sharing (linkIfSameContent). */
    public const EXISTING_VERIFY = 'verify';

    /**
     * EspoCRM's importer stores at most this many characters of the subject.
     */
    private const SUBJECT_MAX_LENGTH = 255;

    /**
     * Decide what to do with a message whose Message-ID may already exist in EspoCRM.
     *
     * Message-ID, sender, subject and date are all chosen by the sender, so they never prove that the user may see an
     * existing record. An existing email is shared with the user only if:
     * - they may already read it (EspoCRM permissions), or
     * - the message in their mailbox has the same content: its headers match (a quick pre-check; then
     *   EXISTING_VERIFY is returned and the caller downloads the message for linkIfSameContent()), and its body and
     *   every attachment are identical to what EspoCRM stores. Someone able to produce that copy already has the
     *   content, so nothing is disclosed.
     * Anything else is not imported: EspoCRM's importer would attach the user to the existing record by Message-ID.
     *
     * @param array{subject?: ?string, from?: ?string, sentDateTime?: ?string} $remote Metadata from Graph.
     * @return self::EXISTING_* constant.
     */
    public function resolveExisting(string $internetMessageId, string $userId, array $remote): string
    {
        $email = $this->findByMessageId($internetMessageId);

        if (!$email) {
            return self::EXISTING_NONE;
        }

        $relation = $this->entityManager
            ->getRDBRepository(Email::ENTITY_TYPE)
            ->getRelation($email, 'users');

        if ($relation->isRelatedById($userId)) {
            return self::EXISTING_VISIBLE;
        }

        if ($this->recordAccess->canRead($userId, $email)) {
            $relation->relateById($userId);

            return self::EXISTING_LINKED;
        }

        $matches = self::matches(
            $remote,
            (string) $email->get('name'),
            (string) $email->get('fromString'),
            $email->get('dateSent')
        );

        return $matches ? self::EXISTING_VERIFY : self::EXISTING_MISMATCH;
    }

    /**
     * Share an existing email with the user if the message from their mailbox has identical content.
     *
     * @return self::EXISTING_* constant: NONE (the email no longer exists: import), LINKED or MISMATCH.
     */
    public function linkIfSameContent(string $internetMessageId, string $userId, string $mime): string
    {
        $email = $this->findByMessageId($internetMessageId);

        if (!$email) {
            return self::EXISTING_NONE;
        }

        try {
            $same = self::fingerprintMime($mime) === $this->fingerprintStored($email);
        } catch (Throwable) {
            $same = false;
        }

        if (!$same) {
            return self::EXISTING_MISMATCH;
        }

        $this->entityManager
            ->getRDBRepository(Email::ENTITY_TYPE)
            ->getRelation($email, 'users')
            ->relateById($userId);

        return self::EXISTING_LINKED;
    }

    /**
     * Content fingerprint of a raw message, built the way EspoCRM's parser stores it: the HTML parts (joined) or
     * else the text parts, as visible text, and the SHA-256 of every attachment part (inline ones included).
     *
     * @return array{body: string, attachments: string[]}
     */
    public static function fingerprintMime(string $mime): array
    {
        $message = MimeMessage::from($mime, false);

        $html = [];
        $text = [];

        for ($i = 0; $i < $message->getHtmlPartCount(); $i++) {
            $html[] = (string) $message->getHtmlPart($i)?->getContent();
        }

        for ($i = 0; $i < $message->getTextPartCount(); $i++) {
            $text[] = (string) $message->getTextPart($i)?->getContent();
        }

        $body = implode('<br>', $html);

        if ($body === '') {
            $body = implode("\n", $text);
        }

        $attachments = [];

        foreach ($message->getAllAttachmentParts() as $part) {
            if ($part instanceof MimePart) {
                $attachments[] = hash('sha256', (string) $part->getBinaryContentStream()?->getContents());
            }
        }

        sort($attachments);

        return ['body' => self::visibleText($body), 'attachments' => $attachments];
    }

    /**
     * @return array{body: string, attachments: string[]}
     */
    private function fingerprintStored(Email $email): array
    {
        $attachments = [];

        $list = $this->entityManager
            ->getRDBRepositoryByClass(Attachment::class)
            ->where([
                'OR' => [
                    ['parentType' => Email::ENTITY_TYPE, 'parentId' => $email->getId()],
                    ['relatedType' => Email::ENTITY_TYPE, 'relatedId' => $email->getId()],
                ],
            ])
            ->find();

        foreach ($list as $attachment) {
            $attachments[] = hash('sha256', $this->fileStorageManager->getContents($attachment));
        }

        sort($attachments);

        return ['body' => self::visibleText((string) $email->get('body')), 'attachments' => $attachments];
    }

    /**
     * Text as a reader sees it: tags removed (so EspoCRM's rewritten inline-image links do not matter), entities
     * decoded, whitespace folded.
     */
    public static function visibleText(string $body): string
    {
        $text = html_entity_decode(strip_tags($body), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    private function findByMessageId(string $internetMessageId): ?Email
    {
        $bare = trim(trim($internetMessageId), '<>');

        if ($bare === '') {
            return null;
        }

        /** @var ?Email */
        return $this->entityManager
            ->getRDBRepository(Email::ENTITY_TYPE)
            ->where(['messageId' => ['<' . $bare . '>', $bare]])
            ->findOne();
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
