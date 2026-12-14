-- Building Management System: RESET of a LOCAL development database.
-- WARNING: this DELETES all tables and all their data. Never import it on a server with real data.
--
-- Local reset (for example after testing):
--   1. import docs/reset_database.sql   (drops the tables)
--   2. import docs/building_management.sql   (creates them again with the sample data)

USE building_management;

-- users and buildings reference each other, so the checks are switched off while dropping
SET FOREIGN_KEY_CHECKS = 0;
DROP TABLE IF EXISTS messages;
DROP TABLE IF EXISTS channels;
DROP TABLE IF EXISTS maintenance_requests;
DROP TABLE IF EXISTS announcements;
DROP TABLE IF EXISTS building_workers;
DROP TABLE IF EXISTS stairways;
DROP TABLE IF EXISTS buildings;
DROP TABLE IF EXISTS users;
SET FOREIGN_KEY_CHECKS = 1;
