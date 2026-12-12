<?php

require_once __DIR__ . '/BaseDao.php';

class StairwayDao extends BaseDao
{
    public function __construct()
    {
        parent::__construct('stairways', 'stairway_id', ['building_id', 'name', 'floors', 'apartments_per_floor']);
    }

    /** The stairways of these buildings, A first. */
    public function getByBuildingIds(array $buildingIds): array
    {
        $params = [];
        $list = $this->inList($buildingIds, 'b', $params);
        return $this->query(
            'SELECT stairway_id, building_id, name, floors, apartments_per_floor
             FROM stairways WHERE building_id IN ' . $list . ' ORDER BY building_id, name',
            $params
        );
    }
}
