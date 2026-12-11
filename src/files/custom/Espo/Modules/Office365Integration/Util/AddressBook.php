<?php
/*
 * V5iD Office 365 Integration for EspoCRM
 * Copyright (C) 2026 V5iD, Inc.
 *
 * This program is free software: you can redistribute it and/or modify it under the terms of the
 * GNU Affero General Public License as published by the Free Software Foundation, either version 3
 * of the License, or (at your option) any later version. See the LICENSE file for details.
 */

namespace Espo\Modules\Office365Integration\Util;

use Espo\Core\Entities\Person;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;

/**
 * Email address / phone number access through EspoCRM's public APIs (value objects and the ORM), rather than the
 * repositories marked internal.
 */
class AddressBook
{
    public function __construct(private EntityManager $entityManager) {}

    /**
     * Find a record of the given type that has the email address (case-insensitive).
     */
    /**
     * All records of the type with this email address (IDs only).
     *
     * @return Entity[]
     */
    public function findAllByEmail(string $entityType, string $address, int $limit = 20): array
    {
        $address = strtolower(trim($address));

        if ($address === '' || !$this->entityManager->getDefs()->getEntity($entityType)->hasRelation('emailAddresses')) {
            return [];
        }

        return iterator_to_array(
            $this->entityManager
                ->getRDBRepository($entityType)
                ->select(['id'])
                ->join('emailAddresses', 'office365EmailAddress')
                ->where(['office365EmailAddress.lower' => $address])
                ->limit(0, $limit)
                ->find(),
            false
        );
    }

    public function findByEmail(string $entityType, string $address): ?Entity
    {
        $address = strtolower(trim($address));

        if ($address === '' || !$this->entityManager->getDefs()->getEntity($entityType)->hasRelation('emailAddresses')) {
            return null;
        }

        return $this->entityManager
            ->getRDBRepository($entityType)
            ->select(['id'])
            ->join('emailAddresses', 'office365EmailAddress')
            ->where(['office365EmailAddress.lower' => $address])
            ->findOne();
    }

    /**
     * Email addresses in EspoCRM's `emailAddressData` format, primary first.
     *
     * @return object[]
     */
    public function getEmailData(Person $entity): array
    {
        $group = $entity->getEmailAddressGroup();
        $primary = $group->getPrimaryAddress();
        $list = [];

        foreach ($group->getList() as $item) {
            $list[] = (object) [
                'emailAddress' => $item->getAddress(),
                'primary' => $item->getAddress() === $primary,
                'optOut' => $item->isOptedOut(),
                'invalid' => $item->isInvalid(),
            ];
        }

        return $list;
    }

    /**
     * Phone numbers in EspoCRM's `phoneNumberData` format, primary first.
     *
     * @return object[]
     */
    public function getPhoneData(Person $entity): array
    {
        $group = $entity->getPhoneNumberGroup();
        $primary = $group->getPrimaryNumber();
        $list = [];

        foreach ($group->getList() as $item) {
            $list[] = (object) [
                'phoneNumber' => $item->getNumber(),
                'type' => $item->getType(),
                'primary' => $item->getNumber() === $primary,
                'optOut' => $item->isOptedOut(),
                'invalid' => $item->isInvalid(),
            ];
        }

        return $list;
    }

    public function hasEmail(Person $entity, string $address): bool
    {
        return $this->findEmail($entity, $address) !== null;
    }

    /**
     * The entity's own spelling of an address, matched case-insensitively. EspoCRM compares addresses
     * case-sensitively in places (e.g. the From list in the email composer), so callers should store this spelling.
     */
    public function findEmail(Person $entity, string $address): ?string
    {
        $lower = strtolower($address);

        foreach ($entity->getEmailAddressGroup()->getAddressList() as $item) {
            if (strtolower($item) === $lower) {
                return $item;
            }
        }

        return null;
    }
}
