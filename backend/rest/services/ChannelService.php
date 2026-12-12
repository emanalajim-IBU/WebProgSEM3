<?php

require_once __DIR__ . '/BaseService.php';
require_once __DIR__ . '/../dao/ChannelDao.php';

/**
 * Chat channels. A channel belongs to a building, or to nobody (the management channel "Committee",
 * always private, for admins and all managers).
 * Reading: AccessPolicy::canReadChannel decides.
 * Writing: admins only. General and stairway chats follow their building or stairway (BuildingService),
 * ticket chats their maintenance request; neither is changed by hand.
 */
class ChannelService extends BaseService
{
    private ChannelDao $channelDao;

    public function __construct(?array $currentUser = null, ?ChannelDao $channelDao = null, ?AccessPolicy $accessPolicy = null)
    {
        $this->channelDao = $channelDao ?? new ChannelDao();
        parent::__construct($this->channelDao, $currentUser, $accessPolicy);
    }

    protected function entityName(): string
    {
        return 'Channel';
    }

    /** Only the channels the user may read. */
    public function listFiltered(array $query): array
    {
        return array_values(array_filter(
            $this->channelDao->getAll(),
            fn (array $channel) => $this->access()->canReadChannel($channel)
        ));
    }

    protected function checkCanRead(array $row): void
    {
        if (!$this->access()->canReadChannel($row)) {
            throw new ApiException('You do not have access to this channel', 403);
        }
    }

    protected function checkCanModify(array $row): void
    {
        $this->requireAdmin();
        AccessPolicy::requireActive($row);
        if ($row['request_id'] !== null) {
            throw new ApiException('Ticket chats are managed together with their maintenance request', 403);
        }
        if (!empty($row['is_general']) || ($row['stairway_id'] ?? null) !== null) {
            throw new ApiException('General and stairway chats are managed together with their building', 403);
        }
    }

    private function requireAdmin(): void
    {
        if (!$this->access()->isAdmin()) {
            throw new ApiException('Only admins can change channels', 403);
        }
    }

    protected function validate(array $data, bool $isCreate, ?int $id = null): array
    {
        $this->requireAdmin();
        $errors = [];
        $clean = [];

        $name = $this->readString($data, 'name', 100, $errors, $isCreate);
        if ($name !== null) {
            $existing = $this->channelDao->getByName($name);
            if ($existing !== null && (int) $existing['channel_id'] !== $id) {
                $errors['name'] = 'A channel with this name already exists';
            } elseif (preg_match('/_\d+$/', $name) === 1) {
                $errors['name'] = 'Names ending in _<number> (like Maple Court_1) are reserved for ticket chats';
            } elseif (preg_match('/ (General|Stairway [A-D])$/i', $name) === 1) {
                $errors['name'] = 'Names ending in "General" or "Stairway A-D" are reserved for building chats';
            } else {
                $clean['name'] = $name;
            }
        }

        $type = $this->oneOf($data, 'type', ['public', 'private'], $errors, false, $isCreate ? 'public' : null);
        if ($type !== null) {
            $clean['type'] = $type;
        }

        // The building is chosen when the channel is created and cannot change afterwards
        if ($isCreate) {
            $buildingId = null;
            if (array_key_exists('building_id', $data) && $data['building_id'] !== null) {
                $buildingId = $this->positiveInt($data, 'building_id', $errors, false);
            }
            if ($buildingId !== null && !$this->access()->buildingExists($buildingId)) {
                $errors['building_id'] = 'building does not exist';
            } elseif ($buildingId !== null && $this->access()->isArchivedBuilding($buildingId)) {
                $errors['building_id'] = 'this building is deactivated';
            }
            $clean['building_id'] = $buildingId;
        }

        // A channel without a building is the management's: always private
        $buildingId = $isCreate ? $clean['building_id'] : $this->find((int) $id)['building_id'];
        if ($buildingId === null && isset($clean['type'])) {
            $clean['type'] = 'private';
        }

        $this->throwIfErrors($errors);
        return $clean;
    }
}
