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

    /**
     * If the message is already in EspoCRM, make sure the user can see it and return true. Avoids downloading
     * MIME for mail EspoCRM sent itself or that another user already imported.
     */
    public function linkExisting(string $internetMessageId, string $userId): bool
    {
        $internetMessageId = trim($internetMessageId);

        if ($internetMessageId === '') {
            return false;
        }

        $bare = trim($internetMessageId, '<>');

        /** @var ?Email $email */
        $email = $this->entityManager
            ->getRDBRepository(Email::ENTITY_TYPE)
            ->where(['messageId' => ['<' . $bare . '>', $bare]])
            ->findOne();

        if (!$email) {
            return false;
        }

        $relation = $this->entityManager
            ->getRDBRepository(Email::ENTITY_TYPE)
            ->getRelation($email, 'users');

        if (!$relation->isRelatedById($userId)) {
            $relation->relateById($userId);
        }

        return true;
    }
}
