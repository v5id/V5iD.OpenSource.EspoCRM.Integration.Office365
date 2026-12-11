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

use Espo\Modules\Office365Integration\Calendar\EventMapper;
use Espo\Modules\Office365Integration\Calendar\MappingException;
use PHPUnit\Framework\TestCase;

class EventMapperTest extends TestCase
{
    public function testTimedEventInUtc(): void
    {
        $a = EventMapper::toEspoAttributes([
            'subject' => 'Kick-off',
            'body' => ['contentType' => 'html', 'content' => '<p>Hello<br>world</p>'],
            'start' => ['dateTime' => '2026-12-10T15:00:00.0000000', 'timeZone' => 'UTC'],
            'end' => ['dateTime' => '2026-12-10T16:30:00.0000000', 'timeZone' => 'UTC'],
            'iCalUId' => 'ABC',
            'onlineMeeting' => ['joinUrl' => 'https://teams.microsoft.com/l/meetup-join/x'],
        ]);

        $this->assertSame('Kick-off', $a['name']);
        $this->assertSame("Hello\nworld", $a['description']);
        $this->assertFalse($a['isAllDay']);
        $this->assertSame('2026-12-10 15:00:00', $a['dateStart']);
        $this->assertSame('2026-12-10 16:30:00', $a['dateEnd']);
        $this->assertNull($a['dateStartDate']);
        $this->assertSame('ABC', $a['uid']);
        $this->assertSame('https://teams.microsoft.com/l/meetup-join/x', $a['joinUrl']);
    }

    /**
     * @requires extension intl
     */
    public function testWindowsTimeZoneIsConverted(): void
    {
        $a = EventMapper::toEspoAttributes([
            'subject' => 'x',
            'start' => ['dateTime' => '2026-07-01T09:00:00', 'timeZone' => 'Pacific Standard Time'],
            'end' => ['dateTime' => '2026-07-01T10:00:00', 'timeZone' => 'Pacific Standard Time'],
        ]);

        // PDT is UTC-7 in July.
        $this->assertSame('2026-07-01 16:00:00', $a['dateStart']);
        $this->assertSame('2026-07-01 17:00:00', $a['dateEnd']);
    }

    public function testAllDayEndBecomesInclusive(): void
    {
        $a = EventMapper::toEspoAttributes([
            'subject' => 'Offsite',
            'isAllDay' => true,
            'start' => ['dateTime' => '2026-12-10T00:00:00.0000000', 'timeZone' => 'UTC'],
            'end' => ['dateTime' => '2026-12-12T00:00:00.0000000', 'timeZone' => 'UTC'],
        ]);

        $this->assertTrue($a['isAllDay']);
        $this->assertSame('2026-12-10', $a['dateStartDate']);
        $this->assertSame('2026-12-11', $a['dateEndDate']);
        $this->assertArrayNotHasKey('dateStart', $a);
    }

    public function testSingleAllDayEvent(): void
    {
        $a = EventMapper::toEspoAttributes([
            'subject' => '',
            'isAllDay' => true,
            'start' => ['dateTime' => '2026-12-31T00:00:00', 'timeZone' => 'UTC'],
            'end' => ['dateTime' => '2027-01-01T00:00:00', 'timeZone' => 'UTC'],
        ]);

        // An empty subject is shown as "(no subject)"; a missing one maps to nothing (see the partial-event test).
        $this->assertSame('(no subject)', $a['name']);
        $this->assertSame('2026-12-31', $a['dateStartDate']);
        $this->assertSame('2026-12-31', $a['dateEndDate']);
    }

    public function testCancelledMapsToNotHeld(): void
    {
        $a = EventMapper::toEspoAttributes([
            'subject' => 'x',
            'isCancelled' => true,
            'start' => ['dateTime' => '2026-12-10T15:00:00', 'timeZone' => 'UTC'],
        ]);

        $this->assertSame('Not Held', $a['status']);
        $this->assertSame($a['dateStart'], $a['dateEnd']);
    }

    public function testMissingStartThrows(): void
    {
        $this->expectException(MappingException::class);

        EventMapper::toEspoAttributes(['subject' => 'x']);
    }

    public function testToGraphTimed(): void
    {
        $p = EventMapper::toGraphEvent([
            'name' => 'Call ACME',
            'description' => 'Notes',
            'isAllDay' => false,
            'dateStart' => '2026-12-10 15:00:00',
            'dateEnd' => '2026-12-10 15:30:00',
        ], 'America/Los_Angeles');

        $this->assertSame('Call ACME', $p['subject']);
        $this->assertSame(['contentType' => 'text', 'content' => 'Notes'], $p['body']);
        $this->assertFalse($p['isAllDay']);
        $this->assertSame(['dateTime' => '2026-12-10T15:00:00', 'timeZone' => 'UTC'], $p['start']);
        $this->assertSame(['dateTime' => '2026-12-10T15:30:00', 'timeZone' => 'UTC'], $p['end']);
    }

    /**
     * @requires extension intl
     */
    public function testToGraphAllDayIsExclusiveAndAnchoredToUserZone(): void
    {
        $p = EventMapper::toGraphEvent([
            'name' => 'Holiday',
            'isAllDay' => true,
            'dateStartDate' => '2026-12-24',
            'dateEndDate' => '2026-12-26',
        ], 'Europe/Berlin');

        $this->assertTrue($p['isAllDay']);
        $this->assertSame(['dateTime' => '2026-12-24T00:00:00', 'timeZone' => 'W. Europe Standard Time'], $p['start']);
        $this->assertSame(['dateTime' => '2026-12-27T00:00:00', 'timeZone' => 'W. Europe Standard Time'], $p['end']);
    }

    public function testRoundTripAllDay(): void
    {
        $graph = EventMapper::toGraphEvent([
            'name' => 'Trip',
            'isAllDay' => true,
            'dateStartDate' => '2027-02-27',
            'dateEndDate' => '2027-03-01',
        ], 'UTC');

        $espo = EventMapper::toEspoAttributes($graph);

        $this->assertSame('2027-02-27', $espo['dateStartDate']);
        $this->assertSame('2027-03-01', $espo['dateEndDate']);
    }

    public function testParticipantAddressesExcludeOwner(): void
    {
        $list = EventMapper::participantAddresses([
            'attendees' => [
                ['emailAddress' => ['address' => 'Me@Contoso.com']],
                ['emailAddress' => ['address' => 'jane@fabrikam.com']],
                ['emailAddress' => ['address' => 'JANE@fabrikam.com']],
                ['emailAddress' => ['address' => 'not-an-address']],
            ],
            'organizer' => ['emailAddress' => ['address' => 'boss@contoso.com']],
        ], 'me@contoso.com');

        $this->assertSame(['jane@fabrikam.com', 'boss@contoso.com'], $list);
    }

    public function testPartialEventDoesNotRenameOrBlank(): void
    {
        $a = EventMapper::toEspoAttributes([
            'id' => 'occ1',
            'type' => 'occurrence',
            'start' => ['dateTime' => '2027-01-04T17:30:00.0000000', 'timeZone' => 'UTC'],
            'end' => ['dateTime' => '2027-01-04T17:45:00.0000000', 'timeZone' => 'UTC'],
        ]);

        $this->assertArrayNotHasKey('name', $a);
        $this->assertArrayNotHasKey('description', $a);
        $this->assertSame('2027-01-04 17:30:00', $a['dateStart']);
    }

    public function testIsPartial(): void
    {
        $this->assertTrue(EventMapper::isPartial(['id' => 'x', 'type' => 'occurrence', 'start' => []]));
        $this->assertFalse(EventMapper::isPartial(['id' => 'x', 'subject' => '']));
        $this->assertFalse(EventMapper::isPartial(['id' => 'x', '@removed' => ['reason' => 'deleted']]));
    }

    public function testOccurrenceIsFilledFromMasterButKeepsItsOwnTimes(): void
    {
        $master = [
            'id' => 'MASTER', 'type' => 'seriesMaster', 'changeKey' => 'mk', 'iCalUId' => '040000008200E0',
            'subject' => 'V5iD Daily Standup', 'body' => ['contentType' => 'html', 'content' => '<p>Agenda</p>'],
            'isAllDay' => false, 'isOrganizer' => true,
            'start' => ['dateTime' => '2026-01-05T17:30:00.0000000', 'timeZone' => 'UTC'],
            'end' => ['dateTime' => '2026-01-05T17:45:00.0000000', 'timeZone' => 'UTC'],
            'onlineMeeting' => ['joinUrl' => 'https://teams.microsoft.com/l/meetup-join/s'],
            'recurrence' => ['pattern' => ['type' => 'daily']],
        ];
        $occurrence = [
            '@odata.type' => '#microsoft.graph.event', 'id' => 'OCC-1', 'seriesMasterId' => 'MASTER', 'type' => 'occurrence',
            'start' => ['dateTime' => '2027-01-04T17:30:00.0000000', 'timeZone' => 'UTC'],
            'end' => ['dateTime' => '2027-01-04T17:45:00.0000000', 'timeZone' => 'UTC'],
        ];

        $event = EventMapper::hydrateFromMaster($occurrence, $master);

        $this->assertSame('OCC-1', $event['id']);
        $this->assertSame('occurrence', $event['type']);
        $this->assertArrayNotHasKey('changeKey', $event);
        $this->assertArrayNotHasKey('recurrence', $event);
        $this->assertTrue($event['isOrganizer']);
        $this->assertSame('040000008200E0_2027-01-04T17:30:00', $event['iCalUId']);

        $a = EventMapper::toEspoAttributes($event);

        $this->assertSame('V5iD Daily Standup', $a['name']);
        $this->assertSame('Agenda', $a['description']);
        $this->assertSame('2027-01-04 17:30:00', $a['dateStart']);
        $this->assertSame('2027-01-04 17:45:00', $a['dateEnd']);
        $this->assertSame('https://teams.microsoft.com/l/meetup-join/s', $a['joinUrl']);
        $this->assertSame('040000008200E0_2027-01-04T17:30:00', $a['uid']);
    }

    public function testOccurrenceIdIsTheSameForEveryAttendee(): void
    {
        $occ = ['id' => 'A', 'start' => ['dateTime' => '2027-01-04T17:30:00.0000000', 'timeZone' => 'UTC']];
        $occOtherMailbox = ['id' => 'B', 'start' => ['dateTime' => '2027-01-04T17:30:00', 'timeZone' => 'UTC']];
        $master = ['iCalUId' => 'SERIES', 'subject' => 'x'];

        $this->assertSame(
            EventMapper::hydrateFromMaster($occ, $master)['iCalUId'],
            EventMapper::hydrateFromMaster($occOtherMailbox, $master)['iCalUId']
        );
    }

    /**
     * @requires extension intl
     */
    public function testZoneSentAsWindowsNameWithIntl(): void
    {
        $this->assertSame('Pacific Standard Time', EventMapper::toWindowsZone('America/Los_Angeles', true));
    }

    public function testZoneFallsBackToIanaNameWithoutIntl(): void
    {
        $this->assertSame('America/Los_Angeles', EventMapper::toWindowsZone('America/Los_Angeles', false));
        $this->assertSame('Europe/Berlin', EventMapper::toWindowsZone('Europe/Berlin', false));
    }

    public function testUtcAndUnknownZones(): void
    {
        $this->assertSame('UTC', EventMapper::toWindowsZone('', false));
        $this->assertSame('UTC', EventMapper::toWindowsZone('utc', false));
        $this->assertSame('UTC', EventMapper::toWindowsZone('Not/AZone', false));
    }
}
