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

use Espo\Modules\Office365Integration\Sync\Backfill;
use PHPUnit\Framework\TestCase;

class BackfillTest extends TestCase
{
    /**
     * Run a pass to completion over in-memory records.
     *
     * @param array<string, string[]> $records Entity type => IDs.
     * @param string[] $linked IDs that already have a link.
     * @return array{queued: string[], steps: int, perStep: int[]}
     */
    private static function runPass(array $records, int $batchSize, array $linked = []): array
    {
        $state = ['targets' => []];

        foreach (array_keys($records) as $type) {
            $state['targets'][$type] = ['where' => [], 'after' => ''];
        }

        $fetch = function (string $type, array $where, string $after, int $limit) use ($records): array {
            $ids = $records[$type];
            sort($ids, SORT_STRING);

            return array_slice(array_values(array_filter($ids, fn ($id) => $after === '' || $id > $after)), 0, $limit);
        };

        $queued = [];
        $queue = function (string $type, string $id) use (&$queued, $linked): bool {
            if (in_array($id, $linked, true)) {
                return false;
            }

            $queued[] = $id;

            return true;
        };

        $steps = 0;
        $perStep = [];

        while ($state !== null) {
            [$state, $count] = Backfill::step($state, $batchSize, $fetch, $queue);
            $perStep[] = $count;
            $steps++;

            if ($steps > 1000) {
                self::fail('The pass does not finish.');
            }
        }

        return ['queued' => $queued, 'steps' => $steps, 'perStep' => $perStep];
    }

    /**
     * @return string[]
     */
    private static function ids(string $prefix, int $count): array
    {
        return array_map(fn ($i) => sprintf('%s%06d', $prefix, $i), range(1, $count));
    }

    public function testEveryRecordIsQueuedBeyondTheBatchSize(): void
    {
        $contacts = self::ids('c', 5001);

        $result = self::runPass(['Contact' => $contacts], 500);

        $this->assertCount(5001, $result['queued']);
        $this->assertSame($contacts, $result['queued']);
        $this->assertSame(11, $result['steps']);
        $this->assertSame(500, max($result['perStep']), 'no batch exceeds the batch size');
    }

    public function testRecordsAlreadyLinkedAreSkippedButPassed(): void
    {
        $contacts = self::ids('c', 1200);
        $linked = array_slice($contacts, 0, 1000);

        $result = self::runPass(['Contact' => $contacts], 500, $linked);

        $this->assertSame(array_slice($contacts, 1000), $result['queued']);
        $this->assertSame([0, 0, 200], $result['perStep']);
    }

    public function testExactMultipleOfTheBatchSizeFinishes(): void
    {
        $result = self::runPass(['Contact' => self::ids('c', 1000)], 500);

        $this->assertCount(1000, $result['queued']);
        $this->assertSame([500, 500, 0], $result['perStep']);
    }

    public function testNothingToQueueFinishesAtOnce(): void
    {
        $result = self::runPass(['Contact' => []], 500);

        $this->assertSame([], $result['queued']);
        $this->assertSame(1, $result['steps']);
    }

    public function testSeveralEntityTypesShareTheBatch(): void
    {
        $meetings = self::ids('m', 2300);
        $calls = self::ids('k', 450);

        $result = self::runPass(['Meeting' => $meetings, 'Call' => $calls], 1000);

        $this->assertCount(2750, $result['queued']);
        $this->assertSame(array_merge($meetings, $calls), $result['queued']);
        $this->assertLessThanOrEqual(1000, max($result['perStep']));
    }

    public function testCursorIsKeptBetweenSteps(): void
    {
        $state = ['targets' => ['Contact' => ['where' => ['assignedUserId' => 'u1'], 'after' => '']]];
        $fetch = fn (string $t, array $w, string $after, int $limit) =>
            $after === '' ? ['c000001', 'c000002'] : ['c000003'];

        [$state, $count] = Backfill::step($state, 2, $fetch, fn () => true);

        $this->assertSame(2, $count);
        $this->assertSame('c000002', $state['targets']['Contact']['after']);
        $this->assertSame(['assignedUserId' => 'u1'], $state['targets']['Contact']['where']);

        [$state, $count] = Backfill::step($state, 2, $fetch, fn () => true);

        $this->assertSame(1, $count);
        $this->assertNull($state);
    }
}
