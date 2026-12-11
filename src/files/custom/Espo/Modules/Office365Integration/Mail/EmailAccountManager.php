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

use Espo\Core\FieldProcessing\EmailAddress\Saver as EmailAddressSaver;
use Espo\Core\FieldProcessing\Saver\Params as SaverParams;
use Espo\Core\ORM\Repository\Option\SaveOption;
use Espo\Entities\EmailAccount;
use Espo\Entities\User;
use Espo\Modules\Office365Integration\Entities\Office365Account;
use Espo\ORM\EntityManager;
use Espo\Modules\Office365Integration\Util\AddressBook;

/**
 * Maintains a personal EmailAccount per connected user so EspoCRM's normal send pipeline picks it for the user's
 * Microsoft 365 address. The account has IMAP off and an SMTP handler that swaps the transport for Graph.
 */
class EmailAccountManager
{
    public const SMTP_HOST_PLACEHOLDER = 'graph.microsoft.com';

    public function __construct(
        private EntityManager $entityManager,
        private EmailAddressSaver $emailAddressSaver,
        private AddressBook $addressBook,
    ) {}

    public function ensure(Office365Account $account): ?EmailAccount
    {
        $address = $account->getMsEmail();

        if (!$address || !$account->isConnected()) {
            return null;
        }

        /** @var ?User $user */
        $user = $this->entityManager->getEntityById(User::ENTITY_TYPE, $account->getUserId());

        if (!$user) {
            return null;
        }

        // Use the user's own spelling of the address: EspoCRM matches From addresses to accounts case-sensitively.
        $address = $this->addressBook->findEmail($user, $address) ?? $address;

        $emailAccount = null;

        if ($account->getEmailAccountId()) {
            /** @var ?EmailAccount $emailAccount */
            $emailAccount = $this->entityManager
                ->getEntityById(EmailAccount::ENTITY_TYPE, $account->getEmailAccountId());
        }

        if (!$emailAccount) {
            /** @var EmailAccount $emailAccount */
            $emailAccount = $this->entityManager->getNewEntity(EmailAccount::ENTITY_TYPE);
        }

        $values = [
            'name' => 'Microsoft 365 - ' . $address,
            'emailAddress' => $address,
            'assignedUserId' => $user->getId(),
            'status' => EmailAccount::STATUS_ACTIVE,
            'useImap' => false,
            'useSmtp' => true,
            'smtpHost' => self::SMTP_HOST_PLACEHOLDER,
            'smtpPort' => 443,
            'smtpSecurity' => 'SSL',
            'smtpAuth' => false,
            'smtpHandler' => SmtpHandler::class,
            'storeSentEmails' => false,
        ];

        $needsSave = $emailAccount->isNew();

        foreach ($values as $name => $value) {
            if ($emailAccount->get($name) !== $value) {
                $needsSave = true;
            }
        }

        if ($needsSave) {
            $emailAccount->set($values);
            $this->entityManager->saveEntity($emailAccount);
        }

        if ($account->getEmailAccountId() !== $emailAccount->getId()) {
            $account->set('emailAccountId', $emailAccount->getId());
            $this->entityManager->saveEntity($account);
        }

        $this->ensureUserHasAddress($user, $address);

        return $emailAccount;
    }

    public function deactivate(Office365Account $account): void
    {
        if (!$account->getEmailAccountId()) {
            return;
        }

        /** @var ?EmailAccount $emailAccount */
        $emailAccount = $this->entityManager
            ->getEntityById(EmailAccount::ENTITY_TYPE, $account->getEmailAccountId());

        if (!$emailAccount) {
            return;
        }

        $emailAccount->set('status', 'Inactive');
        $this->entityManager->saveEntity($emailAccount);
    }

    /**
     * EspoCRM only uses a personal account when the From address belongs to the user, so the mailbox address is
     * added to the user's addresses (never as primary unless the user has none).
     */
    private function ensureUserHasAddress(User $user, string $address): void
    {
        if ($this->addressBook->hasEmail($user, $address)) {
            return;
        }

        $data = $this->addressBook->getEmailData($user);

        $data[] = (object) [
            'emailAddress' => $address,
            'primary' => count($data) === 0,
            'optOut' => false,
            'invalid' => false,
        ];

        $user->set('emailAddressData', $data);

        $this->entityManager->saveEntity($user, [
            SaveOption::SKIP_HOOKS => true,
            SaveOption::KEEP_DIRTY => true,
            SaveOption::SILENT => true,
        ]);

        $this->emailAddressSaver->process($user, SaverParams::create());
    }
}
