<?php

use PHPUnit\Framework\TestCase;

/** Base class of the service tests: gives them an AccessPolicy that needs no database. */
abstract class ServiceTestCase extends TestCase
{
    /** An AccessPolicy with mocked DAOs: Ana manages building 1, Marko serves buildings 1 and 2, stairways 1-2 are in building 1 and 3-4 in building 2. */
    protected function policy(array $user): AccessPolicy
    {
        $buildings = $this->createMock(BuildingDao::class);
        $buildings->method('getManagedIds')->willReturn([1]);
        $buildings->method('getServedIds')->willReturn([1, 2]);
        $buildings->method('getById')->willReturnCallback(fn (int $id) => in_array($id, [1, 2], true) ? ['building_id' => $id] : null);
        $buildings->method('isWorkerOf')->willReturnCallback(fn (int $b, int $u) => $u === 8 && in_array($b, [1, 2], true));
        $stairways = $this->createMock(StairwayDao::class);
        $stairways->method('getById')->willReturnCallback(fn (int $id) => $id <= 4 ? ['stairway_id' => $id, 'building_id' => $id <= 2 ? 1 : 2] : null);
        return new AccessPolicy($user, $buildings, $stairways);
    }
}
