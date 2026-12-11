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

use Espo\Core\Mail\Sender\TransportPreparator;
use Espo\Core\Mail\SmtpParams;
use Espo\Modules\Office365Integration\Account\AccountService;
use Espo\Modules\Office365Integration\Graph\GraphClientFactory;
use RuntimeException;
use Symfony\Component\Mailer\Transport\TransportInterface;

class GraphTransportPreparator implements TransportPreparator
{
    public function __construct(
        private AccountService $accountService,
        private GraphClientFactory $graphClientFactory,
    ) {}

    public function prepare(SmtpParams $smtpParams): TransportInterface
    {
        $options = $smtpParams->getConnectionOptions() ?? [];
        $id = $options[SmtpHandler::CONNECTION_OPTION_ACCOUNT_ID] ?? null;

        if (!is_string($id) || $id === '') {
            throw new RuntimeException("Office365: no account in SMTP params.");
        }

        $account = $this->accountService->getById($id);

        if (!$account || !$account->isConnected()) {
            throw new RuntimeException("Office365: account is not connected.");
        }

        return new GraphTransport($this->graphClientFactory->create($account));
    }
}
