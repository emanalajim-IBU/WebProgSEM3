-- Building Management System: database schema and sample data (Milestone 2, extended in Milestone 4/5)
-- Import with phpMyAdmin (Import tab) or: mysql -u root < docs/building_management.sql
--
-- This file never deletes anything: if the tables already exist, CREATE TABLE stops the
-- import with "Table already exists" and the existing data stays untouched.
-- To reset a LOCAL database to this sample data, import docs/reset_database.sql first.
--
-- Think of the app as one Discord server: a building is a category with a general chat and one chat
-- per stairway, and the role of a user decides what they can see and do.

CREATE DATABASE IF NOT EXISTS building_management
  CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE building_management;

-- users and buildings point at each other (home_building_id / manager_id), so the foreign key
-- from users to buildings is added with ALTER TABLE after both tables exist.
CREATE TABLE users (
  user_id   INT          NOT NULL AUTO_INCREMENT,
  full_name VARCHAR(100) NOT NULL,
  email     VARCHAR(150) NOT NULL,
  password_hash VARCHAR(255) NOT NULL,
  role      VARCHAR(20)  NOT NULL DEFAULT 'resident',
  home_building_id INT NULL,
  stairway_id INT NULL,
  must_change_password TINYINT(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (user_id),
  UNIQUE KEY uq_users_email (email),
  KEY idx_users_home_building (home_building_id),
  KEY idx_users_stairway (stairway_id),
  CONSTRAINT chk_users_role CHECK (role IN ('admin', 'manager', 'worker', 'resident'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE buildings (
  building_id INT          NOT NULL AUTO_INCREMENT,
  name        VARCHAR(100) NOT NULL,
  address     VARCHAR(200) NOT NULL,
  manager_id  INT NULL,
  is_active   TINYINT(1)   NOT NULL DEFAULT 1,
  PRIMARY KEY (building_id),
  UNIQUE KEY uq_buildings_name (name),
  KEY idx_buildings_manager (manager_id),
  CONSTRAINT fk_buildings_manager FOREIGN KEY (manager_id) REFERENCES users (user_id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

ALTER TABLE users
  ADD CONSTRAINT fk_users_home_building FOREIGN KEY (home_building_id) REFERENCES buildings (building_id) ON DELETE SET NULL;

-- A building has 1 to 4 stairways (A to D); the upper limit is checked by the API
CREATE TABLE stairways (
  stairway_id INT        NOT NULL AUTO_INCREMENT,
  building_id INT        NOT NULL,
  name        VARCHAR(1) NOT NULL,
  floors      INT        NOT NULL,
  apartments_per_floor INT NOT NULL,
  PRIMARY KEY (stairway_id),
  UNIQUE KEY uq_stairways_building_name (building_id, name),
  CONSTRAINT fk_stairways_building FOREIGN KEY (building_id) REFERENCES buildings (building_id) ON DELETE CASCADE,
  CONSTRAINT chk_stairways_floors CHECK (floors > 0),
  CONSTRAINT chk_stairways_apartments CHECK (apartments_per_floor > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

ALTER TABLE users
  ADD CONSTRAINT fk_users_stairway FOREIGN KEY (stairway_id) REFERENCES stairways (stairway_id) ON DELETE SET NULL;

-- The buildings a worker serves (only users with the role worker get rows here)
CREATE TABLE building_workers (
  building_id INT NOT NULL,
  user_id     INT NOT NULL,
  PRIMARY KEY (building_id, user_id),
  KEY idx_building_workers_user (user_id),
  CONSTRAINT fk_building_workers_building FOREIGN KEY (building_id) REFERENCES buildings (building_id) ON DELETE CASCADE,
  CONSTRAINT fk_building_workers_user     FOREIGN KEY (user_id)     REFERENCES users (user_id)         ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE maintenance_requests (
  request_id  INT          NOT NULL AUTO_INCREMENT,
  user_id     INT          NULL,
  building_id INT          NOT NULL,
  assigned_to INT NULL,
  title       VARCHAR(200) NOT NULL,
  category    VARCHAR(20)  NOT NULL DEFAULT 'other',
  priority    VARCHAR(20)  NOT NULL DEFAULT 'normal',
  status      VARCHAR(20)  NOT NULL DEFAULT 'new',
  PRIMARY KEY (request_id),
  KEY idx_requests_user (user_id),
  KEY idx_requests_building (building_id),
  KEY idx_requests_assigned (assigned_to),
  CONSTRAINT fk_requests_user     FOREIGN KEY (user_id)     REFERENCES users (user_id)         ON DELETE SET NULL,
  CONSTRAINT fk_requests_building FOREIGN KEY (building_id) REFERENCES buildings (building_id) ON DELETE CASCADE,
  CONSTRAINT fk_requests_assigned FOREIGN KEY (assigned_to) REFERENCES users (user_id)         ON DELETE SET NULL,
  CONSTRAINT chk_requests_category CHECK (category IN ('plumbing', 'electrical', 'heating', 'elevator', 'common_area', 'other')),
  CONSTRAINT chk_requests_priority CHECK (priority IN ('low', 'normal', 'urgent')),
  CONSTRAINT chk_requests_status   CHECK (status IN ('new', 'in_review', 'assigned', 'in_progress', 'done', 'cancelled'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- building_id empty = the private management channel (admins and managers). is_general = 1: the
-- building's general chat; stairway_id set: the chat of that stairway. request_id set: the private
-- ticket chat of one maintenance request (created when a worker is assigned).
CREATE TABLE channels (
  channel_id  INT          NOT NULL AUTO_INCREMENT,
  name        VARCHAR(100) NOT NULL,
  type        VARCHAR(20)  NOT NULL DEFAULT 'public',
  building_id INT NULL,
  request_id  INT NULL,
  stairway_id INT NULL,
  is_general  TINYINT(1)   NOT NULL DEFAULT 0,
  PRIMARY KEY (channel_id),
  UNIQUE KEY uq_channels_name (name),
  UNIQUE KEY uq_channels_request (request_id),
  KEY idx_channels_building (building_id),
  KEY idx_channels_stairway (stairway_id),
  CONSTRAINT fk_channels_building FOREIGN KEY (building_id) REFERENCES buildings (building_id)           ON DELETE CASCADE,
  CONSTRAINT fk_channels_request  FOREIGN KEY (request_id)  REFERENCES maintenance_requests (request_id) ON DELETE CASCADE,
  CONSTRAINT fk_channels_stairway FOREIGN KEY (stairway_id) REFERENCES stairways (stairway_id)          ON DELETE CASCADE,
  CONSTRAINT chk_channels_type CHECK (type IN ('public', 'private'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE messages (
  message_id   INT  NOT NULL AUTO_INCREMENT,
  channel_id   INT  NOT NULL,
  user_id      INT  NULL,
  message_text TEXT NOT NULL,
  PRIMARY KEY (message_id),
  KEY idx_messages_channel (channel_id),
  KEY idx_messages_user (user_id),
  CONSTRAINT fk_messages_channel FOREIGN KEY (channel_id) REFERENCES channels (channel_id) ON DELETE CASCADE,
  CONSTRAINT fk_messages_user    FOREIGN KEY (user_id)    REFERENCES users (user_id)       ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Announcements are app-wide: everybody sees them, only the admin writes them
CREATE TABLE announcements (
  announcement_id INT          NOT NULL AUTO_INCREMENT,
  created_by      INT          NULL,
  title           VARCHAR(200) NOT NULL,
  content         TEXT         NOT NULL,
  PRIMARY KEY (announcement_id),
  KEY idx_announcements_author (created_by),
  CONSTRAINT fk_announcements_user     FOREIGN KEY (created_by)  REFERENCES users (user_id)         ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Sample data. The password of every sample account is "Demo1234!" (stored as a hash, never in plain text).
INSERT INTO users (user_id, full_name, email, password_hash, role) VALUES
  (1, 'Eman Alajim', 'admin@example.com', '$2y$10$mgvccyAGVtONiARxYtADPOzyXSewh9L9zIRwqDbnO8RRkDilikWtu', 'admin'),
  (2, 'Liam Novak',  'liam.novak@example.com', '$2y$10$mgvccyAGVtONiARxYtADPOzyXSewh9L9zIRwqDbnO8RRkDilikWtu', 'resident'),
  (3, 'Sofia Marin', 'sofia.marin@example.com', '$2y$10$mgvccyAGVtONiARxYtADPOzyXSewh9L9zIRwqDbnO8RRkDilikWtu',  'resident'),
  (4, 'Noah Berg',   'noah.berg@example.com', '$2y$10$mgvccyAGVtONiARxYtADPOzyXSewh9L9zIRwqDbnO8RRkDilikWtu', 'resident'),
  (5, 'Mia Duran',   'mia.duran@example.com', '$2y$10$mgvccyAGVtONiARxYtADPOzyXSewh9L9zIRwqDbnO8RRkDilikWtu', 'resident'),
  (6, 'Ana Kovac',   'ana.kovac@example.com', '$2y$10$mgvccyAGVtONiARxYtADPOzyXSewh9L9zIRwqDbnO8RRkDilikWtu', 'manager'),
  (7, 'Omar Hadzic', 'omar.hadzic@example.com', '$2y$10$mgvccyAGVtONiARxYtADPOzyXSewh9L9zIRwqDbnO8RRkDilikWtu', 'manager'),
  (8, 'Marko Fixit', 'marko.fixit@example.com', '$2y$10$mgvccyAGVtONiARxYtADPOzyXSewh9L9zIRwqDbnO8RRkDilikWtu', 'worker');

INSERT INTO buildings (building_id, name, address, manager_id, is_active) VALUES
  (1, 'Maple Court',  'Maple Street 12, Sarajevo', 6, 1),
  (2, 'Linden Tower', 'Linden Avenue 3, Sarajevo', 7, 1);

INSERT INTO stairways (stairway_id, building_id, name, floors, apartments_per_floor) VALUES
  (1, 1, 'A', 6, 3),
  (2, 1, 'B', 5, 2),
  (3, 2, 'A', 8, 4),
  (4, 2, 'B', 8, 4);

-- Residents live in exactly one building and stairway; managers and workers need neither
UPDATE users SET home_building_id = 1 WHERE user_id IN (2, 3);
UPDATE users SET home_building_id = 2 WHERE user_id IN (4, 5);
UPDATE users SET stairway_id = 1 WHERE user_id = 2;
UPDATE users SET stairway_id = 2 WHERE user_id = 3;
UPDATE users SET stairway_id = 3 WHERE user_id = 4;
UPDATE users SET stairway_id = 4 WHERE user_id = 5;

INSERT INTO building_workers (building_id, user_id) VALUES
  (1, 8),
  (2, 8);

-- Old statuses: open -> new, in_progress -> in_progress, resolved -> done
INSERT INTO maintenance_requests (request_id, user_id, building_id, assigned_to, title, category, priority, status) VALUES
  (1, 2, 1, 8,    'Broken light in 3rd floor hallway',     'electrical',  'normal', 'in_progress'),
  (2, 3, 1, NULL, 'Water leak under kitchen sink, apt 12', 'plumbing',    'urgent', 'new'),
  (3, 4, 2, NULL, 'Elevator makes a loud noise',           'elevator',    'normal', 'new'),
  (4, 5, 2, 8,    'Main entrance door does not lock',      'common_area', 'normal', 'done'),
  (5, 2, 1, NULL, 'Heating radiator not working, apt 7',   'heating',     'low',    'new');

INSERT INTO channels (channel_id, name, type, building_id, request_id, stairway_id, is_general) VALUES
  (1, 'Committee',               'private', NULL, NULL, NULL, 0),
  (2, 'Maple Court General',     'public',  1,    NULL, NULL, 1),
  (3, 'Linden Tower General',    'public',  2,    NULL, NULL, 1),
  (4, 'Maple Court Stairway A',  'public',  1,    NULL, 1,    0),
  (5, 'Maple Court Stairway B',  'public',  1,    NULL, 2,    0),
  (6, 'Linden Tower Stairway A', 'public',  2,    NULL, 3,    0),
  (7, 'Linden Tower Stairway B', 'public',  2,    NULL, 4,    0),
  (8, 'Maple Court_1',           'private', 1,    1,    NULL, 0);

INSERT INTO messages (message_id, channel_id, user_id, message_text) VALUES
  (1, 2, 6, 'Welcome to the Maple Court chat.'),
  (2, 2, 2, 'Does anyone know when the elevator inspection is scheduled?'),
  (3, 2, 6, 'Next Tuesday morning. Details are in the announcements.'),
  (4, 3, 4, 'Someone is parked in spot 14 again. Can the management check?'),
  (5, 3, 7, 'Thanks Noah, I will send a reminder to all residents today.'),
  (6, 4, 2, 'I left a parcel for apartment 5 next to the stairway door.'),
  (7, 5, 3, 'The stairway light on floor 2 is flickering.'),
  (8, 6, 4, 'Can we keep the bikes away from the entrance?'),
  (9, 7, 5, 'Would anyone like to organise a garden afternoon this month?'),
  (10, 1, 1, 'The roof repair budget is on the agenda for the next meeting.'),
  (11, 8, 8, 'Hi Liam, I can come tomorrow morning to replace the light. Is 9:00 ok?'),
  (12, 8, 2, '9:00 works, thank you!');

INSERT INTO announcements (announcement_id, created_by, title, content) VALUES
  (1, 1, 'Elevator inspection next Tuesday', 'The annual elevator inspection takes place next Tuesday from 8:00 to 12:00. Both elevators will be out of service during this time.'),
  (2, 1, 'Water shut-off on Friday',         'Water will be shut off on Friday between 10:00 and 13:00 for pipe maintenance.'),
  (3, 1, 'Garage cleaning on Saturday',      'The underground garage will be cleaned on Saturday. Please move your vehicles by 8:00.'),
  (4, 1, 'New recycling bins',               'New recycling bins have been placed next to the main entrance.'),
  (5, 1, 'Maple Court: hallway lights',      'The hallway lights on the 3rd floor of Maple Court will be replaced this week.'),
  (6, 1, 'Linden Tower: roof access closed', 'The roof of Linden Tower is closed to residents until the repair is finished.');
