<?php
/*
 * V5iD Office 365 Integration for EspoCRM
 * Copyright (C) 2026 V5iD, Inc.
 *
 * This program is free software: you can redistribute it and/or modify it under the terms of the
 * GNU Affero General Public License as published by the Free Software Foundation, either version 3
 * of the License, or (at your option) any later version. See the LICENSE file for details.
 */

namespace Espo\Modules\Office365Integration\Mail;

use Espo\Core\Mail\Smtp\Handler;
use Espo\Core\Mail\SmtpParams;
use Espo\Modules\Office365Integration\Entities\Office365Account;
use Espo\Modules\Office365Integration\Office365Config;
use Espo\ORM\EntityManager;
use RuntimeException;

/**
 * Set as `smtpHandler` on the managed personal EmailAccount. Instead of SMTP credentials it points EspoCRM at
 * a transport that sends through Microsoft Graph (no SMTP AUTH needed, which many tenants disable).
 */
class SmtpHandler implements Handler
{
    public const CONNECTION_OPTION_ACCOUNT_ID = 'office365AccountId';

    public function __construct(
        private EntityManager $entityManager,
        private Office365Config $config,
    ) {}

    public function handle(SmtpParams $params, ?string $id): SmtpParams
    {
        if (!$id) {
            throw new RuntimeException("Office365: no email account ID.");
        }

        /** @var ?Office365Account $account */
        $account = $this->entityManager
            ->getRDBRepository(Office365Account::ENTITY_TYPE)
            ->where(['emailAccountId' => $id])
            ->findOne();

        if (!$account || !$account->isConnected()) {
            throw new RuntimeException(
                "The Microsoft 365 account for this mailbox is not connected. Reconnect it under Microsoft 365."
            );
        }

        // Sending is part of the Mail feature: it stops when the user switches Mail off or the administrator
        // removes Mail from the allowed features, even if the managed email account is still active.
        if (!$account->syncMail() || !$this->config->isFeatureAllowed(Office365Config::FEATURE_MAIL)) {
            throw new RuntimeException(
                "Sending through Microsoft 365 is turned off for this mailbox (Mail sync is disabled)."
            );
        }

        return $params
            ->withAuth(false)
            ->withConnectionOptions([self::CONNECTION_OPTION_ACCOUNT_ID => $account->getId()])
            ->withTransportPreparatorClassName(GraphTransportPreparator::class);
    }
}
