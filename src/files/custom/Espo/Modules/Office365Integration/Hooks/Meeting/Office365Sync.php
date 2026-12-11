<?php
/*
 * V5iD Office 365 Integration for EspoCRM
 * Copyright (C) 2026 V5iD, Inc.
 *
 * This program is free software: you can redistribute it and/or modify it under the terms of the
 * GNU Affero General Public License as published by the Free Software Foundation, either version 3
 * of the License, or (at your option) any later version. See the LICENSE file for details.
 */

namespace Espo\Modules\Office365Integration\Hooks\Meeting;

use Espo\Core\Hook\Hook\AfterRemove;
use Espo\Core\Hook\Hook\AfterSave;
use Espo\Core\Hook\Hook\BeforeSave;
use Espo\Modules\Office365Integration\Sync\ChangeTracker;
use Espo\Modules\Office365Integration\Sync\WriteOptions;
use Espo\ORM\Entity;
use Espo\ORM\Repository\Option\RemoveOptions;
use Espo\ORM\Repository\Option\SaveOptions;

/**
 * Queues Meeting changes for Microsoft 365. Never calls Graph itself.
 *
 * @implements AfterSave<Entity>
 * @implements AfterRemove<Entity>
 */
class Office365Sync implements BeforeSave, AfterSave, AfterRemove
{
    public static int $order = 100;

    public function __construct(private ChangeTracker $changeTracker) {}

    public function beforeSave(Entity $entity, SaveOptions $options): void
    {
        // Existing records: queue before the write (serializes with incoming writes) ...
        $this->changeTracker->trackCalendarSave($entity, (bool) $options->get(WriteOptions::MARKER), true);
    }

    public function afterSave(Entity $entity, SaveOptions $options): void
    {
        // ... and again after it, so a push that read the old values cannot complete the edit. New records: here only.
        $this->changeTracker->trackCalendarSave($entity, (bool) $options->get(WriteOptions::MARKER));
    }

    public function afterRemove(Entity $entity, RemoveOptions $options): void
    {
        $this->changeTracker->trackRemove($entity, (bool) $options->get(WriteOptions::MARKER));
    }
}
