<?php
/*
 * V5iD Office 365 Integration for EspoCRM
 * Copyright (C) 2026 V5iD, Inc.
 *
 * This program is free software: you can redistribute it and/or modify it under the terms of the
 * GNU Affero General Public License as published by the Free Software Foundation, either version 3
 * of the License, or (at your option) any later version. See the LICENSE file for details.
 */

namespace Espo\Modules\Office365Integration\Hooks\Office365Account;

use Espo\Core\Hook\Hook\BeforeSave;
use Espo\Modules\Office365Integration\Entities\Office365Account;
use Espo\ORM\Entity;
use Espo\ORM\Repository\Option\SaveOptions;

/**
 * Keeps `activeMsUserId` equal to the Microsoft 365 user ID while the connection is not Disconnected, and empty
 * otherwise. Its unique index lets the database refuse a second active connection to the same mailbox, even when
 * two users finish connecting at the same moment.
 *
 * @implements BeforeSave<Office365Account>
 */
class ActiveIdentity implements BeforeSave
{
    public function beforeSave(Entity $entity, SaveOptions $options): void
    {
        $msUserId = $entity->get('msUserId');
        $active = $entity->get('status') !== Office365Account::STATUS_DISCONNECTED && $msUserId ? $msUserId : null;

        if ($entity->get('activeMsUserId') !== $active) {
            $entity->set('activeMsUserId', $active);
        }
    }
}
