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

use Espo\Modules\Office365Integration\Account\AccountService;

/**
 * The per-account sync lease held by one run. Long loops call renew() regularly; if the lease was lost (another
 * run took over after it expired), the run must stop without writing further.
 */
class Lease
{
    private const RENEW_INTERVAL_SECONDS = 60;

    private int $renewedAt;

    public function __construct(
        private AccountService $accountService,
        private string $accountId,
        private string $token,
    ) {
        $this->renewedAt = time();
    }

    /**
     * @throws LeaseLostException
     */
    public function renew(bool $force = false): void
    {
        if (!$force && time() - $this->renewedAt < self::RENEW_INTERVAL_SECONDS) {
            return;
        }

        if (!$this->accountService->renewLock($this->accountId, $this->token)) {
            throw new LeaseLostException("Office365: sync lease lost for account {$this->accountId}.");
        }

        $this->renewedAt = time();
    }

    public function release(): void
    {
        $this->accountService->releaseLock($this->accountId, $this->token);
    }
}
