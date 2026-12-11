<?php
/*
 * V5iD Office 365 Integration for EspoCRM
 * Copyright (C) 2026 V5iD, Inc.
 *
 * This program is free software: you can redistribute it and/or modify it under the terms of the
 * GNU Affero General Public License as published by the Free Software Foundation, either version 3
 * of the License, or (at your option) any later version. See the LICENSE file for details.
 */

namespace Espo\Modules\Office365Integration\Jobs;

use DateTimeImmutable;
use Espo\Core\Job\Preparator;
use Espo\Core\Job\Preparator\CollectionHelper;
use Espo\Core\Job\Preparator\Data;
use Espo\Entities\User;
use Espo\Modules\Office365Integration\Entities\Office365Account;
use Espo\ORM\EntityManager;

/**
 * For the "Microsoft 365 Sync" scheduled job: one queued job per connected account of an active user.
 */
class SyncAccountsPreparator implements Preparator
{
    public function __construct(
        private EntityManager $entityManager,
        private CollectionHelper $helper,
    ) {}

    public function prepare(Data $data, DateTimeImmutable $executeTime): void
    {
        $collection = $this->entityManager
            ->getRDBRepository(Office365Account::ENTITY_TYPE)
            ->join('user', 'userAdditional')
            ->where([
                'status' => Office365Account::STATUS_CONNECTED,
                'userAdditional.isActive' => true,
                // Internal users only (see UserAccess): never portal, API or system users.
                'userAdditional.type' => [User::TYPE_REGULAR, User::TYPE_ADMIN, User::TYPE_SUPER_ADMIN],
                'OR' => [
                    ['syncMail' => true],
                    ['syncCalendar' => true],
                    ['syncContacts' => true],
                ],
            ])
            ->find();

        $this->helper->prepare($collection, $data, $executeTime);
    }
}
