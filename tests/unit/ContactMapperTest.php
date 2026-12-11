<?php
/*
 * V5iD Office 365 Integration for EspoCRM
 * Copyright (C) 2026 V5iD, Inc.
 *
 * This program is free software: you can redistribute it and/or modify it under the terms of the
 * GNU Affero General Public License as published by the Free Software Foundation, either version 3
 * of the License, or (at your option) any later version. See the LICENSE file for details.
 */

namespace Tests\Unit;

use Espo\Modules\Office365Integration\Contacts\ContactMapper;
use PHPUnit\Framework\TestCase;

class ContactMapperTest extends TestCase
{
    public function testFromGraph(): void
    {
        $m = ContactMapper::fromGraph([
            'givenName' => 'Jane',
            'surname' => 'Doe',
            'jobTitle' => 'CTO',
            'companyName' => 'Fabrikam',
            'emailAddresses' => [
                ['address' => 'Jane@Fabrikam.com'],
                ['address' => 'jane@fabrikam.com'],
                ['address' => 'bad'],
            ],
            'businessPhones' => ['+1 425 555 0100'],
            'mobilePhone' => '+1 425 555 0101',
            'homePhones' => [],
            'businessAddress' => ['city' => 'Redmond', 'countryOrRegion' => 'USA'],
        ]);

        $this->assertSame('Jane', $m['attributes']['firstName']);
        $this->assertSame('Doe', $m['attributes']['lastName']);
        $this->assertSame('CTO', $m['attributes']['title']);
        $this->assertSame('Redmond', $m['attributes']['addressCity']);
        $this->assertSame(['jane@fabrikam.com'], $m['emails']);
        $this->assertSame([
            ['phoneNumber' => '+1 425 555 0100', 'type' => 'Office'],
            ['phoneNumber' => '+1 425 555 0101', 'type' => 'Mobile'],
        ], $m['phones']);
        $this->assertSame('Fabrikam', $m['companyName']);
    }

    public function testLastNameIsAlwaysSet(): void
    {
        $this->assertSame('Jane', ContactMapper::fromGraph(['givenName' => 'Jane'])['attributes']['lastName']);
        $this->assertNull(ContactMapper::fromGraph(['givenName' => 'Jane'])['attributes']['firstName']);
        $this->assertSame('ACME Desk', ContactMapper::fromGraph(['displayName' => 'ACME Desk'])['attributes']['lastName']);
        $this->assertSame('info', ContactMapper::fromGraph([
            'emailAddresses' => [['address' => 'info@acme.com']],
        ])['attributes']['lastName']);
        $this->assertSame('(no name)', ContactMapper::fromGraph([])['attributes']['lastName']);
    }

    public function testToGraphRespectsLimitsAndPrimaryFirst(): void
    {
        $p = ContactMapper::toGraph([
            'firstName' => 'Jane',
            'lastName' => 'Doe',
            'accountName' => 'Fabrikam',
            'emailAddressData' => [
                ['emailAddress' => 'b@x.com', 'primary' => false],
                ['emailAddress' => 'a@x.com', 'primary' => true],
                ['emailAddress' => 'c@x.com', 'primary' => false, 'invalid' => true],
                ['emailAddress' => 'd@x.com', 'primary' => false],
                ['emailAddress' => 'e@x.com', 'primary' => false],
            ],
            'phoneNumberData' => [
                ['phoneNumber' => '111', 'type' => 'Office'],
                ['phoneNumber' => '222', 'type' => 'Mobile'],
                ['phoneNumber' => '333', 'type' => 'Mobile'],
                ['phoneNumber' => '444', 'type' => 'Home'],
                ['phoneNumber' => '555', 'type' => 'Fax'],
            ],
        ]);

        $this->assertSame('Jane Doe', $p['displayName']);
        $this->assertSame('Fabrikam', $p['companyName']);
        $this->assertSame(['a@x.com', 'b@x.com', 'd@x.com'], array_column($p['emailAddresses'], 'address'));
        $this->assertSame(['111'], $p['businessPhones']);
        $this->assertSame('222', $p['mobilePhone']);
        $this->assertSame(['444'], $p['homePhones']);
    }

    public function testMergeIsAdditive(): void
    {
        $emails = ContactMapper::mergeEmails(
            [(object) ['emailAddress' => 'Jane@x.com', 'primary' => true]],
            ['jane@x.com', 'new@x.com']
        );

        $this->assertCount(2, $emails);
        $this->assertTrue($emails[0]->primary);
        $this->assertSame('new@x.com', $emails[1]->emailAddress);
        $this->assertFalse($emails[1]->primary);

        $phones = ContactMapper::mergePhones(
            [(object) ['phoneNumber' => '+1 (425) 555-0100', 'type' => 'Office', 'primary' => true]],
            [['phoneNumber' => '+14255550100', 'type' => 'Office'], ['phoneNumber' => '555', 'type' => 'Mobile']]
        );

        $this->assertCount(2, $phones);
        $this->assertSame('555', $phones[1]->phoneNumber);
    }
}
