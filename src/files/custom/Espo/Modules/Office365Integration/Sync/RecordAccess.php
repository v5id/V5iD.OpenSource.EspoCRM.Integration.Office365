<?php
/*
 * V5iD Office 365 Integration for EspoCRM
 * Copyright (C) 2026 V5iD, Inc.
 *
 * This program is free software: you can redistribute it and/or modify it under the terms of the
 * GNU Affero General Public License as published by the Free Software Foundation, either version 3
 * of the License, or (at your option) any later version. See the LICENSE file for details.
 */

namespace Espo\Modules\Office365Integration\Sync;

use Espo\Core\Acl\Table;
use Espo\Core\AclManager;
use Espo\Core\ORM\Entity as CoreEntity;
use Espo\Entities\User;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;

/**
 * EspoCRM permissions of the connected user, for the sync. The sync runs as the system, so every match between an
 * Outlook item and an existing CRM record (by email address, iCalUId or Message-ID: all data the user controls) and
 * every write of Outlook data into a CRM record must be checked against what the user may read or edit.
 */
class RecordAccess
{
    /** @var array<string, ?User> */
    private array $users = [];

    public function __construct(
        private EntityManager $entityManager,
        private AclManager $aclManager,
    ) {}

    public function canRead(string $userId, Entity $entity): bool
    {
        $user = $this->user($userId);

        return $user !== null && $this->aclManager->checkEntityRead($user, $this->prepare($entity));
    }

    public function canEdit(string $userId, Entity $entity): bool
    {
        $user = $this->user($userId);

        return $user !== null && $this->aclManager->checkEntityEdit($user, $this->prepare($entity));
    }

    /**
     * Whether the user may create records of the type at all (scope-level permission).
     */
    public function canCreate(string $userId, string $entityType): bool
    {
        $user = $this->user($userId);

        return $user !== null && $this->aclManager->checkScope($user, $entityType, Table::ACTION_CREATE);
    }

    public function canDelete(string $userId, Entity $entity): bool
    {
        $user = $this->user($userId);

        return $user !== null && $this->aclManager->checkEntityDelete($user, $this->prepare($entity));
    }

    /**
     * Attributes of the entity type the user may not read (field-level permissions): left out of what is sent to
     * their Microsoft 365 mailbox.
     *
     * @return string[]
     */
    public function forbiddenToRead(string $userId, string $entityType): array
    {
        $user = $this->user($userId);

        return $user ? $this->aclManager->getScopeForbiddenAttributeList($user, $entityType, Table::ACTION_READ) : [];
    }

    /**
     * Attributes of the entity type the user may not edit: never written from their mailbox.
     *
     * @return string[]
     */
    public function forbiddenToEdit(string $userId, string $entityType): array
    {
        $user = $this->user($userId);

        return $user ? $this->aclManager->getScopeForbiddenAttributeList($user, $entityType, Table::ACTION_EDIT) : [];
    }

    /**
     * EspoCRM's access checkers read link-multiple IDs from the entity (e.g. a meeting's attendees count as "own"
     * through `usersIds`; team access through `teamsIds`). Records fetched by the sync do not carry them, so they are
     * loaded first, as EspoCRM's own record services do before an access check.
     */
    private function prepare(Entity $entity): Entity
    {
        if (!$entity instanceof CoreEntity) {
            return $entity;
        }

        foreach (['users', 'teams', 'assignedUsers'] as $field) {
            if (
                $entity->hasLinkMultipleField($field) &&
                !$entity->has($field . 'Ids')
            ) {
                $entity->loadLinkMultipleField($field);
            }
        }

        return $entity;
    }

    private function user(string $userId): ?User
    {
        if (!array_key_exists($userId, $this->users)) {
            $user = $this->entityManager->getEntityById(User::ENTITY_TYPE, $userId);

            $this->users[$userId] = $user instanceof User && $user->isActive() ? $user : null;
        }

        return $this->users[$userId];
    }
}
