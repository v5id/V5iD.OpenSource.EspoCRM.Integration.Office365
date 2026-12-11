<?php
/*
 * V5iD Office 365 Integration for EspoCRM
 * Copyright (C) 2026 V5iD
 *
 * This program is free software: you can redistribute it and/or modify it under the terms of the
 * GNU Affero General Public License as published by the Free Software Foundation, either version 3
 * of the License, or (at your option) any later version. See the LICENSE file for details.
 */

namespace Espo\Modules\Office365Integration\Contacts;

use Espo\Core\FieldProcessing\EmailAddress\Saver as EmailAddressSaver;
use Espo\Core\FieldProcessing\PhoneNumber\Saver as PhoneNumberSaver;
use Espo\Core\FieldProcessing\Saver\Params as SaverParams;
use Espo\Core\ORM\Repository\Option\SaveOption;
use Espo\Core\Utils\Log;
use Espo\Modules\Office365Integration\Entities\Office365Account;
use Espo\Modules\Office365Integration\Entities\Office365SyncLink;
use Espo\Modules\Office365Integration\Graph\GraphClient;
use Espo\Modules\Office365Integration\Graph\GraphException;
use Espo\Modules\Office365Integration\Office365Config;
use Espo\Modules\Office365Integration\Sync\Lease;
use Espo\Modules\Office365Integration\Sync\CreateReconciler;
use Espo\Modules\Office365Integration\Sync\LinkRepository;
use Espo\Modules\Office365Integration\Sync\RecordAccess;
use Espo\Modules\Office365Integration\Sync\WriteOptions;
use Espo\Modules\Office365Integration\Util\AddressBook;
use Espo\Core\Entities\Person;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;

/**
 * Two-way sync between EspoCRM Contacts assigned to the user and a dedicated Outlook contact folder ("EspoCRM" by
 * default). Using a dedicated folder keeps personal contacts out of the CRM; to bring an Outlook contact into the
 * CRM, the user moves it into that folder.
 *
 * Deleting a contact in Outlook never deletes the CRM contact; it only removes the mapping.
 */
class ContactSync
{
    public const STATE_KEY = 'contacts';

    /** The managed folder's actual name, and the configured name last applied to it. */
    public const FOLDER_STATE_KEY = 'contactFolder';

    private const PUSH_BATCH = 200;
    private const PULL_BUDGET = 500;
    private const PAGE_SIZE = 50;

    private const SELECT = 'id,changeKey,givenName,middleName,surname,displayName,jobTitle,companyName,' .
        'emailAddresses,businessPhones,homePhones,mobilePhone,businessAddress,homeAddress';

    public function __construct(
        private EntityManager $entityManager,
        private LinkRepository $linkRepository,
        private Office365Config $config,
        private EmailAddressSaver $emailAddressSaver,
        private PhoneNumberSaver $phoneNumberSaver,
        private AddressBook $addressBook,
        private CreateReconciler $createReconciler,
        private RecordAccess $recordAccess,
        private Log $log,
    ) {}

    /**
     * A contact in the integration's folder. Graph documents /me/contacts/{id} for the default contacts folder and
     * the folder-scoped path for contacts in another folder, so the folder-scoped path is used throughout.
     */
    private static function contactPath(string $folderId, string $contactId): string
    {
        return '/me/contactFolders/' . rawurlencode($folderId) . '/contacts/' . rawurlencode($contactId);
    }

    public function ensureFolder(Office365Account $account, GraphClient $client): string
    {
        $currentId = $account->get('contactFolderId');
        $name = $this->config->getContactFolderName();
        $folderState = $account->getSyncState(self::FOLDER_STATE_KEY);

        if ($currentId) {
            try {
                $folder = $client->get(
                    '/me/contactFolders/' . rawurlencode($currentId),
                    ['$select' => 'id,displayName']
                );

                $actual = (string) ($folder['displayName'] ?? '');

                // The administrator changed the folder name since this folder was set up: rename it once, so the
                // name shown to the user is the folder that is synced. (A later rename by the user in Outlook is
                // left alone.)
                if (($folderState['appliedName'] ?? $actual) !== $name) {
                    $actual = $this->renameFolder($account, $client, $currentId, $name) ?? $actual;
                    $folderState['appliedName'] = $name;
                }

                $this->storeFolderState($account, [
                    'appliedName' => $folderState['appliedName'] ?? $name,
                    'name' => $actual,
                ]);

                return $currentId;
            } catch (GraphException $e) {
                if (!$e->isNotFound()) {
                    throw $e;
                }
            }
        }

        $list = $client->get('/me/contactFolders', [
            '$filter' => "displayName eq '" . str_replace("'", "''", $name) . "'",
            '$select' => 'id,displayName',
        ]);

        $folderId = $list['value'][0]['id'] ?? null;

        if (!$folderId) {
            $created = $client->post('/me/contactFolders', ['displayName' => $name]);
            $folderId = $created['id'] ?? null;
        }

        if (!is_string($folderId) || $folderId === '') {
            throw new GraphException("Could not create the '$name' contact folder.");
        }

        if ($currentId && $currentId !== $folderId) {
            // The folder was deleted in Outlook: everything must be pushed again.
            $this->linkRepository->resetRemote($account->getId(), Office365SyncLink::RESOURCE_CONTACTS);
            $account->setSyncState(self::STATE_KEY, null);
        }

        $account->set('contactFolderId', $folderId);
        $this->storeFolderState($account, ['appliedName' => $name, 'name' => $name]);

        return $folderId;
    }

    /**
     * @return ?string The new name, or null if the folder could not be renamed (e.g. a folder with that name already
     *     exists); it is then kept and synced under its current name, which the user's page shows.
     * @throws GraphException
     */
    private function renameFolder(
        Office365Account $account,
        GraphClient $client,
        string $folderId,
        string $name,
    ): ?string {
        try {
            $client->patch('/me/contactFolders/' . rawurlencode($folderId), ['displayName' => $name]);

            return $name;
        } catch (GraphException $e) {
            if ($e->isFatalForRun()) {
                throw $e;
            }

            $this->log->warning(
                "Office365: could not rename the contact folder of account {$account->getId()} to '$name': " .
                $e->getMessage()
            );

            return null;
        }
    }

    /**
     * @param array{appliedName: string, name: string} $state
     */
    private function storeFolderState(Office365Account $account, array $state): void
    {
        $account->setSyncState(self::FOLDER_STATE_KEY, $state);
        $this->entityManager->saveEntity($account);
    }

    public function push(
        Office365Account $account,
        GraphClient $client,
        string $folderId,
        ?Lease $lease = null,
    ): int
    {
        $count = 0;

        foreach ($this->linkRepository->findPending(
            $account->getId(),
            Office365SyncLink::RESOURCE_CONTACTS,
            self::PUSH_BATCH
        ) as $link) {
            $lease?->renew();

            try {
                $this->pushLink($account, $client, $link, $folderId);
                $count++;
            } catch (GraphException $e) {
                if ($e->isFatalForRun()) {
                    throw $e;
                }

                $this->log->warning("Office365: contact push failed for link {$link->getId()}: {$e->getMessage()}");
                $this->linkRepository->markError($link, $e->getMessage());
            }
        }

        return $count;
    }

    private function pushLink(
        Office365Account $account,
        GraphClient $client,
        Office365SyncLink $link,
        string $folderId,
    ): void
    {
        $entity = $link->getPendingAction() === Office365SyncLink::ACTION_DELETE ? null :
            $this->entityManager->getEntityById('Contact', $link->getTargetId());

        if (!$entity) {
            $remoteId = $link->getRemoteId();

            if (!$remoteId && $link->get('createKey')) {
                // Deleted in EspoCRM before a lost create was confirmed: remove what that create made.
                $created = $this->createReconciler->findCreated(
                    $client,
                    '/me/contactFolders/' . rawurlencode($folderId) . '/contacts',
                    (string) $link->get('createKey')
                );

                $remoteId = $created ? (string) $created['id'] : null;
            }

            if ($remoteId) {
                try {
                    $client->delete(self::contactPath($folderId, $remoteId));
                } catch (GraphException $e) {
                    if (!$e->isNotFound()) {
                        throw $e;
                    }
                }
            }

            $this->linkRepository->removeIfUnchanged($link);

            return;
        }

        $userId = $account->getUserId();

        if (!$this->recordAccess->canRead($userId, $entity)) {
            // The user may no longer see this contact (access revoked, reassigned): send nothing more to their
            // mailbox. The mapping is retired; their Outlook copy keeps what it already had.
            $this->linkRepository->removeIfUnchanged($link);

            return;
        }

        $payload = ContactMapper::withoutForbidden(
            ContactMapper::toGraph($this->getContactData($entity)),
            $this->recordAccess->forbiddenToRead($userId, 'Contact')
        );

        $result = null;
        $remoteId = $link->getRemoteId();

        if ($remoteId) {
            try {
                $result = $client->patch(self::contactPath($folderId, $remoteId), $payload);
            } catch (GraphException $e) {
                if (!$e->isNotFound()) {
                    throw $e;
                }
            }
        }

        if (!$result) {
            $collection = '/me/contactFolders/' . rawurlencode($folderId) . '/contacts';
            [$createKey, $isRetry] = $this->linkRepository->prepareCreate($link);

            // A create is not idempotent: if an earlier attempt's response was lost, update that contact instead.
            $existing = $isRetry ? $this->createReconciler->findCreated($client, $collection, $createKey) : null;

            if ($existing) {
                $result = $client->patch(self::contactPath($folderId, (string) $existing['id']), $payload);
            } else {
                $payload['singleValueExtendedProperties'] = [CreateReconciler::marker($createKey)];

                $result = $client->post($collection, $payload);
            }
        }

        $this->linkRepository->markSynced(
            $link,
            (string) ($result['id'] ?? $remoteId),
            isset($result['changeKey']) ? (string) $result['changeKey'] : null
        );
    }

    public function pull(
        Office365Account $account,
        GraphClient $client,
        string $folderId,
        ?Lease $lease = null,
    ): int
    {
        $state = $account->getSyncState(self::STATE_KEY);

        $url = $state['nextLink'] ?? $state['deltaLink'] ?? null;
        $query = [];

        if (!$url) {
            $url = '/me/contactFolders/' . rawurlencode($folderId) . '/contacts/delta';
            $query = ['$select' => self::SELECT];
        }

        $processed = 0;

        while ($processed < self::PULL_BUDGET) {
            $lease?->renew();

            try {
                $page = $client->get($url, $query, ['Prefer' => 'odata.maxpagesize=' . self::PAGE_SIZE]);
            } catch (GraphException $e) {
                if ($e->isSyncStateInvalid()) {
                    $account->setSyncState(self::STATE_KEY, null);
                    $this->entityManager->saveEntity($account);

                    return $processed;
                }

                throw $e;
            }

            $query = [];

            foreach ($page['value'] ?? [] as $contact) {
                if (is_array($contact)) {
                    // Each contact can take Graph lookups and several saves: keep the lease for the whole page.
                    $lease?->renew();
                    $this->processRemote($account, $client, $folderId, $contact);
                    $processed++;
                }
            }

            if (!empty($page['@odata.nextLink'])) {
                $url = (string) $page['@odata.nextLink'];
                $account->setSyncState(self::STATE_KEY, ['nextLink' => $url]);
                $this->entityManager->saveEntity($account);

                continue;
            }

            if (!empty($page['@odata.deltaLink'])) {
                $account->setSyncState(self::STATE_KEY, ['deltaLink' => (string) $page['@odata.deltaLink']]);
                $this->entityManager->saveEntity($account);
            }

            break;
        }

        return $processed;
    }

    /**
     * @param array<string, mixed> $contact
     */
    private function processRemote(
        Office365Account $account,
        GraphClient $client,
        string $folderId,
        array $contact,
    ): void
    {
        $remoteId = (string) ($contact['id'] ?? '');

        if ($remoteId === '') {
            return;
        }

        $link = $this->linkRepository->findByRemoteId($account->getId(), Office365SyncLink::RESOURCE_CONTACTS, $remoteId);

        if (isset($contact['@removed'])) {
            if ($link) {
                // A local change already queued wins: the contact is recreated in Outlook by the next push.
                $this->linkRepository->removeAfterRemoteDelete($link);
            }

            return;
        }

        $changeKey = isset($contact['changeKey']) ? (string) $contact['changeKey'] : null;

        if ($link) {
            if (
                ($changeKey !== null && $changeKey === $link->getRemoteChangeKey()) ||
                $link->getPendingAction() !== Office365SyncLink::ACTION_NONE
            ) {
                return;
            }

            $entity = $this->entityManager->getEntityById('Contact', $link->getTargetId());

            if (!$entity) {
                if (!$this->linkRepository->removeIfUnchanged($link)) {
                    return;
                }

                $link = null;
            } else {
                if (!$this->recordAccess->canEdit($account->getUserId(), $entity)) {
                    // The user may no longer edit this contact (reassigned, permissions changed): never write their
                    // Outlook data into it. Drop the mapping; the CRM contact and the Outlook copy stay as they are.
                    $this->linkRepository->removeIfUnchanged($link);

                    return;
                }

                // Serialized with local saves: skipped if a CRM change is queued for the contact (EspoCRM wins),
                // including one made after the check above. The contact is re-read under the lock.
                $mapped = ContactMapper::fromGraph($contact);
                $contactId = $entity->getId();

                $written = $this->linkRepository->writeIncoming(
                    'Contact',
                    $contactId,
                    $link,
                    function () use ($account, $contactId, $mapped): void {
                        $fresh = $this->entityManager->getEntityById('Contact', $contactId);

                        if ($fresh) {
                            $this->save($account, $fresh, $mapped, false);
                        }
                    }
                );

                if ($written) {
                    $this->linkRepository->markSynced($link, $remoteId, $changeKey);
                }

                return;
            }
        }

        $ownCreate = $this->createReconciler->matchUnlinked(
            $client,
            $account->getId(),
            Office365SyncLink::RESOURCE_CONTACTS,
            self::contactPath($folderId, $remoteId)
        );

        if ($ownCreate) {
            // Created by a push whose response was lost: not a new Outlook contact. The queued push updates it.
            $this->linkRepository->attachRemote($ownCreate, $remoteId);

            return;
        }

        $mapped = ContactMapper::fromGraph($contact);
        $entity = $this->findByEmails($mapped['emails'], $account->getUserId());

        if ($entity) {
            $existing = $this->linkRepository->findForTarget($account->getId(), 'Contact', $entity->getId());

            if ($existing) {
                // A queued CRM change stays queued and is applied to this contact by the next push.
                $this->linkRepository->adoptRemote($existing, $remoteId, $changeKey);

                return;
            }

            // Not over a CRM change queued for this contact by another user's sync link (EspoCRM wins).
            $contactId = $entity->getId();

            $this->linkRepository->writeIncoming(
                'Contact',
                $contactId,
                null,
                function () use ($account, $contactId, $mapped): void {
                    $fresh = $this->entityManager->getEntityById('Contact', $contactId);

                    if ($fresh) {
                        $this->save($account, $fresh, $mapped, false);
                    }
                }
            );
        } else {
            if (!$this->recordAccess->canCreate($account->getUserId(), 'Contact')) {
                // The user may not create contacts in EspoCRM: their Outlook contact is not imported.
                return;
            }

            $entity = $this->entityManager->getNewEntity('Contact');
            $entity->set('assignedUserId', $account->getUserId());

            $canSetAccount = !in_array(
                'accountId',
                $this->recordAccess->forbiddenToEdit($account->getUserId(), 'Contact'),
                true
            );

            if ($mapped['companyName'] && $canSetAccount) {
                // Only an account the user may see: an Outlook company name must not attach the contact to
                // another team's account.
                $companies = $this->entityManager
                    ->getRDBRepository('Account')
                    ->where(['name' => $mapped['companyName']])
                    ->limit(0, 20)
                    ->find();

                foreach ($companies as $company) {
                    if ($this->recordAccess->canRead($account->getUserId(), $company)) {
                        $entity->set('accountId', $company->getId());

                        break;
                    }
                }
            }

            $this->save($account, $entity, $mapped, true);
        }

        $link = $this->linkRepository->create(
            $account->getId(),
            Office365SyncLink::RESOURCE_CONTACTS,
            'Contact',
            $entity->getId(),
            Office365SyncLink::ORIGIN_OFFICE365
        );

        // create() returns the existing link if another request created it first; keep any work queued on it.
        $this->linkRepository->adoptRemote($link, $remoteId, $changeKey);
    }

    /**
     * @param array{
     *     attributes: array<string, ?string>,
     *     emails: string[],
     *     phones: array<int, array{phoneNumber: string, type: string}>,
     *     companyName: ?string,
     * } $mapped
     */
    private function save(Office365Account $account, Entity $entity, array $mapped, bool $isNew): void
    {
        // Fields the user may not edit (field-level permissions) are never written from their mailbox.
        $forbidden = array_flip($this->recordAccess->forbiddenToEdit($account->getUserId(), 'Contact'));

        foreach ($mapped['attributes'] as $name => $value) {
            // Never blank out CRM data with an empty Outlook field.
            if (!$entity->hasAttribute($name) || isset($forbidden[$name]) || ($value === null && !$isNew)) {
                continue;
            }

            $entity->set($name, $value);
        }

        if (isset($forbidden['emailAddress']) || isset($forbidden['emailAddressData'])) {
            $mapped['emails'] = [];
        }

        if (isset($forbidden['phoneNumber']) || isset($forbidden['phoneNumberData'])) {
            $mapped['phones'] = [];
        }

        $existingEmails = $isNew || !$entity instanceof Person ? [] : $this->addressBook->getEmailData($entity);
        $existingPhones = $isNew || !$entity instanceof Person ? [] : $this->addressBook->getPhoneData($entity);

        $emails = ContactMapper::mergeEmails($existingEmails, $mapped['emails']);
        $phones = ContactMapper::mergePhones($existingPhones, $mapped['phones']);

        $emailsChanged = count($emails) !== count($existingEmails);
        $phonesChanged = count($phones) !== count($existingPhones);

        if ($emailsChanged) {
            $entity->set('emailAddressData', $emails);
        }

        if ($phonesChanged) {
            $entity->set('phoneNumberData', $phones);
        }

        $options = WriteOptions::forUser($account->getUserId(), $isNew) + [
            SaveOption::KEEP_NEW => true,
            SaveOption::KEEP_DIRTY => true,
        ];

        $this->entityManager->saveEntity($entity, $options);

        $params = SaverParams::create()->withRawOptions($options);

        if ($emailsChanged || $isNew) {
            $this->emailAddressSaver->process($entity, $params);
        }

        if ($phonesChanged || $isNew) {
            $this->phoneNumberSaver->process($entity, $params);
        }

        $entity->setAsNotNew();
        $entity->updateFetchedValues();
    }

    /**
     * An existing contact with one of these addresses that the user may edit. Contacts the user may not edit are
     * never matched (an Outlook contact can carry any address), so the Outlook contact becomes a new CRM contact.
     *
     * @param string[] $emails
     */
    private function findByEmails(array $emails, string $userId): ?Entity
    {
        foreach ($emails as $address) {
            foreach ($this->addressBook->findAllByEmail('Contact', $address) as $found) {
                $entity = $this->entityManager->getEntityById('Contact', $found->getId());

                if ($entity && $this->recordAccess->canEdit($userId, $entity)) {
                    return $entity;
                }
            }
        }

        return null;
    }

    /**
     * Queue all contacts assigned to the user (used when contact sync is switched on).
     */
    public function queueExisting(Office365Account $account): int
    {
        $collection = $this->entityManager
            ->getRDBRepository('Contact')
            ->select(['id'])
            ->where(['assignedUserId' => $account->getUserId()])
            ->limit(0, 5000)
            ->find();

        $count = 0;

        foreach ($collection as $entity) {
            if ($this->linkRepository->findForTarget($account->getId(), 'Contact', $entity->getId())) {
                continue;
            }

            $this->linkRepository->create(
                $account->getId(),
                Office365SyncLink::RESOURCE_CONTACTS,
                'Contact',
                $entity->getId(),
                Office365SyncLink::ORIGIN_ESPO,
                Office365SyncLink::ACTION_PUSH
            );

            $count++;
        }

        return $count;
    }

    /**
     * @return array<string, mixed>
     */
    private function getContactData(Entity $entity): array
    {
        $data = [];

        foreach ([
            'firstName', 'middleName', 'lastName', 'title', 'addressStreet', 'addressCity', 'addressState',
            'addressCountry', 'addressPostalCode',
        ] as $name) {
            $data[$name] = $entity->hasAttribute($name) ? $entity->get($name) : null;
        }

        $data['accountName'] = null;

        if ($entity->get('accountId')) {
            $account = $this->entityManager->getEntityById('Account', $entity->get('accountId'));
            $data['accountName'] = $account?->get('name');
        }

        $data['emailAddressData'] = [];
        $data['phoneNumberData'] = [];

        if ($entity instanceof Person) {
            $data['emailAddressData'] = array_map(fn ($o) => (array) $o, $this->addressBook->getEmailData($entity));
            $data['phoneNumberData'] = array_map(fn ($o) => (array) $o, $this->addressBook->getPhoneData($entity));
        }

        return $data;
    }

}
