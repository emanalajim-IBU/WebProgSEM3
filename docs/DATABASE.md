# Database design (Milestone 2)

Database name: `building_management` (MySQL / MariaDB, InnoDB, utf8mb4).
Schema and sample data: [`building_management.sql`](building_management.sql). Diagram: [`ERD.png`](ERD.png).

## Tables

| Table | Columns | Keys |
| --- | --- | --- |
| `users` | `user_id`, `full_name`, `email`, `password_hash`, `role`, `home_building_id` INT NULL, `stairway_id` INT NULL, `must_change_password` TINYINT | PK `user_id`; `email` unique; `role` is `admin`, `manager`, `worker` or `resident`; FK `home_building_id` -> `buildings` (SET NULL); FK `stairway_id` -> `stairways` (SET NULL) |
| `buildings` | `building_id`, `name`, `address`, `manager_id` INT NULL, `is_active` | PK `building_id`; `name` unique; FK `manager_id` -> `users` (SET NULL) |
| `stairways` | `stairway_id`, `building_id`, `name`, `floors`, `apartments_per_floor` | PK `stairway_id`; FK `building_id` -> `buildings` (CASCADE); (`building_id`, `name`) unique; `name` is `A` to `D` (1-4 per building, checked by the API); `floors` and `apartments_per_floor` > 0 |
| `building_workers` | `building_id`, `user_id` | composite PK; FKs -> `buildings`, `users` (CASCADE). A worker can serve many buildings |
| `channels` | `channel_id`, `name`, `type`, `building_id` INT NULL, `request_id` INT NULL, `stairway_id` INT NULL, `is_general` TINYINT | PK `channel_id`; `name` unique; `type` is `public` or `private`; `building_id` NULL = private management channel (admins and managers); `is_general` 1 = the building's general chat; `stairway_id` = chat of that stairway (FK, CASCADE); `request_id` unique = ticket chat of that request |
| `messages` | `message_id`, `channel_id`, `user_id`, `message_text` | PK `message_id`; FK `channel_id` -> `channels`; FK `user_id` -> `users` |
| `maintenance_requests` | `request_id`, `user_id`, `building_id`, `assigned_to` INT NULL, `title`, `category`, `priority`, `status` | PK `request_id`; FKs `user_id`, `building_id`, `assigned_to`; `status` is `new`, `in_review`, `assigned`, `in_progress`, `done` or `cancelled`; `category` is `plumbing`, `electrical`, `heating`, `elevator`, `common_area` or `other`; `priority` is `low`, `normal` or `urgent` |
| `announcements` | `announcement_id`, `created_by`, `title`, `content` | PK `announcement_id`; FK `created_by` -> `users`. App-wide: everyone sees every announcement |

All primary keys are `AUTO_INCREMENT` (except the composite key of `building_workers`). Foreign keys use `ON DELETE CASCADE`, except `messages.user_id`, `maintenance_requests.user_id`, `announcements.created_by`, `users.stairway_id`, `buildings.manager_id`, `users.home_building_id` and `maintenance_requests.assigned_to`, which use `ON DELETE SET NULL` (deleting a manager, building or worker must not delete the people or requests that point to them).

## Relationships

- one building has one manager (a user) and many residents (`users.home_building_id`); a resident belongs to one building only
- a worker serves many buildings through `building_workers`
- one building has 1 to 4 stairways; a resident lives in one of them (`users.stairway_id`)
- one building has many channels and maintenance requests; the API creates its general chat and one chat per stairway together with the building
- one maintenance request has at most one private ticket channel (`channels.request_id`), created when a worker is assigned
- one user writes many messages; one channel contains many messages
## DAO layer

`backend/rest/dao/`: `Database.php` (one shared PDO connection, credentials from `backend/config/config.php`), `BaseDao.php` (reusable `getAll`, `getById`, `insert`, `update`, `delete`) and one class per entity: `UserDao`, `BuildingDao`, `StairwayDao`, `ChannelDao`, `MessageDao`, `MaintenanceRequestDao`, `AnnouncementDao`.
Each DAO lists its writable columns, so a new column only needs to be added to that list. All SQL uses prepared statements.
The `password_hash` field in the `users` table only stores the hash of the password that is entered.

## Setup

1. Start Apache and MySQL in XAMPP.
2. In phpMyAdmin, open the **Import** tab and import `docs/building_management.sql`. It contains no `DROP TABLE`, so it can never wipe existing data (it stops with "Table already exists" instead).
   To reset a **local** database to the sample data, import [`reset_database.sql`](reset_database.sql) first: it drops all tables.
3. Copy `backend/config/config.example.php` to `backend/config/config.php` and set `host`, `name` (`building_management`), `user` and `pass` for your machine.

Deleting a user keeps their messages, requests and announcements (shown as "Deleted user"). `buildings.is_active = 0` marks a deactivated building: only the admin sees it, and it is read-only.
