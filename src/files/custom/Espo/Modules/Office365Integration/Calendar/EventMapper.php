<?php
/*
 * V5iD Office 365 Integration for EspoCRM
 * Copyright (C) 2026 V5iD, Inc.
 *
 * This program is free software: you can redistribute it and/or modify it under the terms of the
 * GNU Affero General Public License as published by the Free Software Foundation, either version 3
 * of the License, or (at your option) any later version. See the LICENSE file for details.
 */

namespace Espo\Modules\Office365Integration\Calendar;

use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use Espo\Modules\Office365Integration\Util\Html;
use Exception;
use IntlTimeZone;

/**
 * Pure mapping between Graph `event` resources and EspoCRM Meeting/Call attributes.
 *
 * Conventions:
 * - EspoCRM stores date-times in UTC as 'Y-m-d H:i:s'.
 * - EspoCRM's all-day `dateEndDate` is inclusive; Graph's all-day `end` is exclusive (next midnight).
 */
final class EventMapper
{
    private const SYSTEM_FORMAT = 'Y-m-d H:i:s';
    private const MAX_NAME = 255;
    private const MAX_DESCRIPTION = 65000;

    /**
     * @param array<string, mixed> $event
     * @return array<string, mixed> EspoCRM attributes.
     */
    public static function toEspoAttributes(array $event): array
    {
        // Only fields Graph actually sent are mapped, so a partial event never blanks or renames a record.
        $attributes = [];

        if (array_key_exists('subject', $event)) {
            $attributes['name'] = self::truncate(trim((string) $event['subject']) ?: '(no subject)', self::MAX_NAME);
        }

        if (array_key_exists('body', $event)) {
            $attributes['description'] = self::bodyToText($event['body']);
        }

        if (!empty($event['isAllDay'])) {
            $startDate = self::localDate($event['start'] ?? null);
            $endExclusive = self::localDate($event['end'] ?? null);

            if ($startDate === null) {
                throw new MappingException("All-day event without a start date.");
            }

            $endInclusive = $endExclusive !== null ? self::addDays($endExclusive, -1) : $startDate;

            if ($endInclusive < $startDate) {
                $endInclusive = $startDate;
            }

            $attributes += [
                'isAllDay' => true,
                'dateStartDate' => $startDate,
                'dateEndDate' => $endInclusive,
            ];
        } else {
            $start = self::toUtc($event['start'] ?? null);
            $end = self::toUtc($event['end'] ?? null) ?? $start;

            if ($start === null) {
                throw new MappingException("Event without a start time.");
            }

            $attributes += [
                'isAllDay' => false,
                'dateStart' => $start,
                'dateEnd' => $end,
                'dateStartDate' => null,
                'dateEndDate' => null,
            ];
        }

        if (!empty($event['isCancelled'])) {
            $attributes['status'] = 'Not Held';
        }

        $joinUrl = $event['onlineMeeting']['joinUrl'] ?? $event['onlineMeetingUrl'] ?? null;

        if (is_string($joinUrl) && $joinUrl !== '') {
            $attributes['joinUrl'] = $joinUrl;
        }

        if (!empty($event['iCalUId'])) {
            $attributes['uid'] = (string) $event['iCalUId'];
        }

        return $attributes;
    }

    /**
     * Graph's calendarView delta sends occurrences of a recurring series with only id, seriesMasterId, type, start and
     * end. Fill in the series' own properties from its master; the occurrence keeps its own times and identity.
     *
     * @param array<string, mixed> $occurrence
     * @param array<string, mixed> $master
     * @return array<string, mixed>
     */
    public static function hydrateFromMaster(array $occurrence, array $master): array
    {
        $inherited = array_diff_key($master, array_flip([
            'id', 'type', 'start', 'end', 'seriesMasterId', 'changeKey', 'iCalUId', 'uid', '@odata.etag',
            '@odata.type', 'recurrence', 'originalStart', 'createdDateTime', 'lastModifiedDateTime', 'transactionId',
            '@removed',
        ]));

        $event = $occurrence + $inherited;

        // A stable per-occurrence ID, identical for every attendee who syncs the same series.
        if (empty($occurrence['iCalUId']) && !empty($master['iCalUId'])) {
            $start = substr((string) ($occurrence['start']['dateTime'] ?? ''), 0, 19);
            $event['iCalUId'] = $master['iCalUId'] . '_' . $start;
        }

        return $event;
    }

    /**
     * Whether the event lacks the series' own properties and must be completed before mapping.
     *
     * @param array<string, mixed> $event
     */
    public static function isPartial(array $event): bool
    {
        return !array_key_exists('subject', $event) && !isset($event['@removed']);
    }

    /**
     * Lower-cased attendee and organizer addresses, excluding the mailbox owner.
     *
     * @param array<string, mixed> $event
     * @return string[]
     */
    public static function participantAddresses(array $event, ?string $ownerAddress): array
    {
        $list = [];

        foreach ($event['attendees'] ?? [] as $attendee) {
            $address = $attendee['emailAddress']['address'] ?? null;

            if (is_string($address) && $address !== '') {
                $list[] = strtolower($address);
            }
        }

        $organizer = $event['organizer']['emailAddress']['address'] ?? null;

        if (is_string($organizer) && $organizer !== '') {
            $list[] = strtolower($organizer);
        }

        $owner = strtolower((string) $ownerAddress);

        return array_values(array_unique(array_filter($list, fn ($a) => $a !== $owner && str_contains($a, '@'))));
    }

    /**
     * End of the event in UTC, for window checks.
     *
     * @param array<string, mixed> $event
     */
    public static function endUtc(array $event): ?string
    {
        if (!empty($event['isAllDay'])) {
            $date = self::localDate($event['end'] ?? null);

            return $date !== null ? $date . ' 00:00:00' : null;
        }

        return self::toUtc($event['end'] ?? null);
    }

    /**
     * @param array<string, mixed> $attributes EspoCRM attributes (name, description, isAllDay, dateStart, dateEnd,
     *   dateStartDate, dateEndDate).
     * @param string $timeZone IANA time zone of the user, used to anchor all-day events.
     * @return array<string, mixed> A Graph event payload.
     */
    public static function toGraphEvent(array $attributes, string $timeZone): array
    {
        $payload = [
            'subject' => (string) ($attributes['name'] ?? ''),
            'body' => [
                'contentType' => 'text',
                'content' => self::truncate((string) ($attributes['description'] ?? ''), self::MAX_DESCRIPTION),
            ],
        ];

        $isAllDay = !empty($attributes['isAllDay']) && !empty($attributes['dateStartDate']);

        if ($isAllDay) {
            $startDate = (string) $attributes['dateStartDate'];
            $endInclusive = (string) ($attributes['dateEndDate'] ?? '') ?: $startDate;

            $windowsZone = self::toWindowsZone($timeZone);

            $payload['isAllDay'] = true;
            $payload['start'] = ['dateTime' => $startDate . 'T00:00:00', 'timeZone' => $windowsZone];
            $payload['end'] = ['dateTime' => self::addDays($endInclusive, 1) . 'T00:00:00', 'timeZone' => $windowsZone];

            return $payload;
        }

        $start = (string) ($attributes['dateStart'] ?? '');

        if ($start === '') {
            throw new MappingException("Record has no start date.");
        }

        $end = (string) ($attributes['dateEnd'] ?? '') ?: $start;

        $payload['isAllDay'] = false;
        $payload['start'] = ['dateTime' => str_replace(' ', 'T', $start), 'timeZone' => 'UTC'];
        $payload['end'] = ['dateTime' => str_replace(' ', 'T', $end), 'timeZone' => 'UTC'];

        return $payload;
    }

    /**
     * @param mixed $dateTimeTimeZone Graph dateTimeTimeZone.
     */
    public static function toUtc(mixed $dateTimeTimeZone): ?string
    {
        if (!is_array($dateTimeTimeZone) || empty($dateTimeTimeZone['dateTime'])) {
            return null;
        }

        $value = substr((string) $dateTimeTimeZone['dateTime'], 0, 19);
        $zone = self::toDateTimeZone((string) ($dateTimeTimeZone['timeZone'] ?? 'UTC'));

        try {
            $dt = new DateTimeImmutable($value, $zone);
        } catch (Exception $e) {
            throw new MappingException("Bad date-time '$value'.", 0, $e);
        }

        return $dt->setTimezone(new DateTimeZone('UTC'))->format(self::SYSTEM_FORMAT);
    }

    /**
     * The calendar date of a Graph dateTimeTimeZone in its own zone (all-day events are midnight-aligned there).
     */
    private static function localDate(mixed $dateTimeTimeZone): ?string
    {
        if (!is_array($dateTimeTimeZone) || empty($dateTimeTimeZone['dateTime'])) {
            return null;
        }

        $date = substr((string) $dateTimeTimeZone['dateTime'], 0, 10);

        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) ? $date : null;
    }

    private static function addDays(string $date, int $days): string
    {
        $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $date, new DateTimeZone('UTC'));

        if (!$dt) {
            throw new MappingException("Bad date '$date'.");
        }

        $interval = new DateInterval('P' . abs($days) . 'D');

        return ($days >= 0 ? $dt->add($interval) : $dt->sub($interval))->format('Y-m-d');
    }

    private static function toDateTimeZone(string $name): DateTimeZone
    {
        if ($name === '' || strcasecmp($name, 'UTC') === 0 || strcasecmp($name, 'tzone://Microsoft/Utc') === 0) {
            return new DateTimeZone('UTC');
        }

        try {
            return new DateTimeZone($name);
        } catch (Exception) {}

        if (self::hasIntl()) {
            $iana = IntlTimeZone::getIDForWindowsID($name);

            if (is_string($iana) && $iana !== '') {
                try {
                    return new DateTimeZone($iana);
                } catch (Exception) {}
            }
        }

        throw new MappingException("Unknown time zone '$name'.");
    }

    /**
     * The time zone name to send to Graph for a user's IANA time zone.
     *
     * Windows names are Graph's broadest option, so the zone is converted with PHP's intl extension. Without intl
     * (EspoCRM does not require it), or for a zone intl cannot convert, the IANA name itself is sent: Graph's calendar
     * API also accepts IANA names (its "additional time zones"). Sending UTC instead would move all-day events by a
     * day for users far from UTC.
     *
     * @param ?bool $useIntl For tests; null detects the extension.
     */
    public static function toWindowsZone(string $iana, ?bool $useIntl = null): string
    {
        if ($iana === '' || strcasecmp($iana, 'UTC') === 0) {
            return 'UTC';
        }

        if ($useIntl ?? self::hasIntl()) {
            $windows = IntlTimeZone::getWindowsID($iana);

            if (is_string($windows) && $windows !== '') {
                return $windows;
            }
        }

        try {
            return (new DateTimeZone($iana))->getName();
        } catch (Exception) {
            return 'UTC';
        }
    }

    /**
     * Whether PHP's intl extension is available (needed to convert between Windows and IANA time zone names).
     */
    public static function hasIntl(): bool
    {
        return class_exists(IntlTimeZone::class);
    }

    private static function bodyToText(mixed $body): string
    {
        if (!is_array($body)) {
            return '';
        }

        $content = (string) ($body['content'] ?? '');

        if (strtolower((string) ($body['contentType'] ?? 'text')) === 'html') {
            $content = Html::toText($content);
        }

        return self::truncate(trim($content), self::MAX_DESCRIPTION);
    }

    private static function truncate(string $value, int $length): string
    {
        return mb_strlen($value) > $length ? mb_substr($value, 0, $length) : $value;
    }
}
