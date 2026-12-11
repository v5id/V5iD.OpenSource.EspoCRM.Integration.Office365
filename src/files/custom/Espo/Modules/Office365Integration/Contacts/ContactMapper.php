<?php
/*
 * V5iD Office 365 Integration for EspoCRM
 * Copyright (C) 2026 V5iD, Inc.
 *
 * This program is free software: you can redistribute it and/or modify it under the terms of the
 * GNU Affero General Public License as published by the Free Software Foundation, either version 3
 * of the License, or (at your option) any later version. See the LICENSE file for details.
 */

namespace Espo\Modules\Office365Integration\Contacts;

/**
 * Pure mapping between Graph `contact` resources and EspoCRM Contact data.
 *
 * Outlook -> EspoCRM is additive for email addresses and phone numbers (CRM data is never removed by a sync);
 * EspoCRM -> Outlook sends the full set, within Outlook's limits.
 */
final class ContactMapper
{
    private const MAX_EMAILS = 3;
    private const MAX_PHONES_PER_KIND = 2;

    /**
     * @param array<string, mixed> $contact
     * @return array{
     *     attributes: array<string, ?string>,
     *     emails: string[],
     *     phones: array<int, array{phoneNumber: string, type: string}>,
     *     companyName: ?string,
     * }
     */
    public static function fromGraph(array $contact): array
    {
        $first = self::clean($contact['givenName'] ?? null);
        $last = self::clean($contact['surname'] ?? null);
        $middle = self::clean($contact['middleName'] ?? null);

        $emails = [];

        foreach ($contact['emailAddresses'] ?? [] as $item) {
            $address = strtolower(trim((string) ($item['address'] ?? '')));

            if ($address !== '' && filter_var($address, FILTER_VALIDATE_EMAIL)) {
                $emails[] = $address;
            }
        }

        $emails = array_values(array_unique($emails));

        if ($last === null) {
            // EspoCRM requires a last name.
            $display = self::clean($contact['displayName'] ?? null);

            if ($display !== null && $first === null) {
                $last = $display;
            } else if ($first !== null) {
                $last = $first;
                $first = null;
            } else if ($emails) {
                $last = strstr($emails[0], '@', true) ?: $emails[0];
            } else {
                $last = '(no name)';
            }
        }

        $phones = [];

        foreach ($contact['businessPhones'] ?? [] as $number) {
            self::addPhone($phones, $number, 'Office');
        }

        self::addPhone($phones, $contact['mobilePhone'] ?? null, 'Mobile');

        foreach ($contact['homePhones'] ?? [] as $number) {
            self::addPhone($phones, $number, 'Home');
        }

        $address = $contact['businessAddress'] ?? null;

        if (!self::hasAddress($address)) {
            $address = $contact['homeAddress'] ?? null;
        }

        $attributes = [
            'firstName' => $first,
            'lastName' => mb_substr($last, 0, 100),
            'middleName' => $middle,
            'title' => self::clean($contact['jobTitle'] ?? null),
        ];

        if (self::hasAddress($address)) {
            $attributes += [
                'addressStreet' => self::clean($address['street'] ?? null),
                'addressCity' => self::clean($address['city'] ?? null),
                'addressState' => self::clean($address['state'] ?? null),
                'addressCountry' => self::clean($address['countryOrRegion'] ?? null),
                'addressPostalCode' => self::clean($address['postalCode'] ?? null),
            ];
        }

        return [
            'attributes' => $attributes,
            'emails' => $emails,
            'phones' => $phones,
            'companyName' => self::clean($contact['companyName'] ?? null),
        ];
    }

    /**
     * Graph properties carrying each EspoCRM attribute.
     */
    private const GRAPH_PROPERTIES = [
        'firstName' => ['givenName', 'displayName'],
        'middleName' => ['middleName', 'displayName'],
        'lastName' => ['surname', 'displayName'],
        'title' => ['jobTitle'],
        'accountId' => ['companyName'],
        'accountName' => ['companyName'],
        'emailAddress' => ['emailAddresses'],
        'emailAddressData' => ['emailAddresses'],
        'phoneNumber' => ['businessPhones', 'homePhones', 'mobilePhone'],
        'phoneNumberData' => ['businessPhones', 'homePhones', 'mobilePhone'],
        'addressStreet' => ['businessAddress'],
        'addressCity' => ['businessAddress'],
        'addressState' => ['businessAddress'],
        'addressCountry' => ['businessAddress'],
        'addressPostalCode' => ['businessAddress'],
    ];

    /**
     * Leave out of a Graph payload everything derived from attributes the user may not read. Left-out properties are
     * not sent at all, so Outlook keeps whatever it had.
     *
     * @param array<string, mixed> $payload
     * @param string[] $forbiddenAttributes
     * @return array<string, mixed>
     */
    public static function withoutForbidden(array $payload, array $forbiddenAttributes): array
    {
        $nameHidden = false;

        foreach ($forbiddenAttributes as $attribute) {
            foreach (self::GRAPH_PROPERTIES[$attribute] ?? [] as $property) {
                unset($payload[$property]);

                if ($property === 'displayName') {
                    $nameHidden = true;
                }
            }
        }

        // Email entries repeat the display name.
        if ($nameHidden && isset($payload['emailAddresses'])) {
            $payload['emailAddresses'] = array_map(
                static function (array $email): array {
                    unset($email['name']);

                    return $email;
                },
                $payload['emailAddresses']
            );
        }

        return $payload;
    }

    /**
     * @param array<string, mixed> $data Keys: firstName, middleName, lastName, title, accountName, addressStreet,
     *   addressCity, addressState, addressCountry, addressPostalCode, emailAddressData (list of
     *   {emailAddress, primary, invalid}), phoneNumberData (list of {phoneNumber, type, primary, invalid}).
     * @return array<string, mixed>
     */
    public static function toGraph(array $data): array
    {
        $first = self::clean($data['firstName'] ?? null);
        $middle = self::clean($data['middleName'] ?? null);
        $last = self::clean($data['lastName'] ?? null);

        $displayName = trim(implode(' ', array_filter([$first, $middle, $last])));

        $emails = [];

        foreach (self::sortPrimaryFirst($data['emailAddressData'] ?? []) as $item) {
            if (!empty($item['invalid']) || empty($item['emailAddress'])) {
                continue;
            }

            $emails[] = ['address' => (string) $item['emailAddress'], 'name' => $displayName ?: null];

            if (count($emails) >= self::MAX_EMAILS) {
                break;
            }
        }

        $business = [];
        $home = [];
        $mobile = null;

        foreach (self::sortPrimaryFirst($data['phoneNumberData'] ?? []) as $item) {
            $number = self::clean($item['phoneNumber'] ?? null);

            if ($number === null || !empty($item['invalid'])) {
                continue;
            }

            switch ($item['type'] ?? 'Other') {
                case 'Mobile':
                    $mobile ??= $number;
                    break;
                case 'Home':
                    $home[] = $number;
                    break;
                case 'Office':
                case 'Other':
                    $business[] = $number;
                    break;
            }
        }

        return [
            'givenName' => $first,
            'middleName' => $middle,
            'surname' => $last,
            'displayName' => $displayName !== '' ? $displayName : null,
            'jobTitle' => self::clean($data['title'] ?? null),
            'companyName' => self::clean($data['accountName'] ?? null),
            'emailAddresses' => array_map(fn ($e) => array_filter($e, fn ($v) => $v !== null), $emails),
            'businessPhones' => array_slice($business, 0, self::MAX_PHONES_PER_KIND),
            'homePhones' => array_slice($home, 0, self::MAX_PHONES_PER_KIND),
            'mobilePhone' => $mobile,
            'businessAddress' => [
                'street' => self::clean($data['addressStreet'] ?? null),
                'city' => self::clean($data['addressCity'] ?? null),
                'state' => self::clean($data['addressState'] ?? null),
                'countryOrRegion' => self::clean($data['addressCountry'] ?? null),
                'postalCode' => self::clean($data['addressPostalCode'] ?? null),
            ],
        ];
    }

    /**
     * Additively merge Outlook email addresses into EspoCRM email address data.
     *
     * @param array<int, object|array<string, mixed>> $existing
     * @param string[] $addresses
     * @return object[]
     */
    public static function mergeEmails(array $existing, array $addresses): array
    {
        $result = [];
        $seen = [];

        foreach ($existing as $item) {
            $item = (object) $item;
            $result[] = $item;
            $seen[strtolower((string) ($item->emailAddress ?? ''))] = true;
        }

        foreach ($addresses as $address) {
            if (isset($seen[strtolower($address)])) {
                continue;
            }

            $result[] = (object) [
                'emailAddress' => $address,
                'primary' => count($result) === 0,
                'optOut' => false,
                'invalid' => false,
            ];

            $seen[strtolower($address)] = true;
        }

        return $result;
    }

    /**
     * @param array<int, object|array<string, mixed>> $existing
     * @param array<int, array{phoneNumber: string, type: string}> $phones
     * @return object[]
     */
    public static function mergePhones(array $existing, array $phones): array
    {
        $result = [];
        $seen = [];

        foreach ($existing as $item) {
            $item = (object) $item;
            $result[] = $item;
            $seen[self::normalizePhone((string) ($item->phoneNumber ?? ''))] = true;
        }

        foreach ($phones as $phone) {
            $key = self::normalizePhone($phone['phoneNumber']);

            if ($key === '' || isset($seen[$key])) {
                continue;
            }

            $result[] = (object) [
                'phoneNumber' => $phone['phoneNumber'],
                'type' => $phone['type'],
                'primary' => count($result) === 0,
                'optOut' => false,
                'invalid' => false,
            ];

            $seen[$key] = true;
        }

        return $result;
    }

    public static function normalizePhone(string $number): string
    {
        $digits = preg_replace('/[^\d+]/', '', $number) ?? '';

        return ltrim($digits, '+');
    }

    /**
     * @param array<int, array{phoneNumber: string, type: string}> $phones
     */
    private static function addPhone(array &$phones, mixed $number, string $type): void
    {
        $number = self::clean(is_string($number) ? $number : null);

        if ($number === null) {
            return;
        }

        $phones[] = ['phoneNumber' => $number, 'type' => $type];
    }

    /**
     * @param iterable<mixed> $items
     * @return array<int, array<string, mixed>>
     */
    private static function sortPrimaryFirst(iterable $items): array
    {
        $list = [];

        foreach ($items as $item) {
            $list[] = (array) $item;
        }

        usort($list, fn ($a, $b) => (int) !empty($b['primary']) <=> (int) !empty($a['primary']));

        return $list;
    }

    private static function hasAddress(mixed $address): bool
    {
        if (!is_array($address)) {
            return false;
        }

        foreach (['street', 'city', 'state', 'countryOrRegion', 'postalCode'] as $key) {
            if (self::clean($address[$key] ?? null) !== null) {
                return true;
            }
        }

        return false;
    }

    private static function clean(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value === '' ? null : $value;
    }
}
