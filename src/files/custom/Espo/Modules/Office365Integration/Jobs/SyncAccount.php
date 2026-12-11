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

use Espo\Core\Job\Job;
use Espo\Core\Job\Job\Data;
use Espo\Modules\Office365Integration\Sync\SyncService;
use RuntimeException;

/**
 * Syncs one connected account. Created per account by SyncAccountsPreparator, or on demand ("Sync now").
 */
class SyncAccount implements Job
{
    public function __construct(private SyncService $syncService) {}

    public function run(Data $data): void
    {
        $id = $data->getTargetId() ?? $data->get('accountId');

        if (!is_string($id) || $id === '') {
            throw new RuntimeException("Office365 sync: no account ID.");
        }

        $this->syncService->sync($id);
    }
}
