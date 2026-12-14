# Building Management System

A web application for residents and building managers to handle community chat rooms, maintenance requests and building announcements. Built for the IT 2001 Web Programming course.

> **Status: Milestone 1** – project structure, static single-page frontend and draft ERD.
> **Status: Milestone 2** – MySQL database with sample data and the DAO layer.
> **Status: Milestone 3** – services, REST API with Swagger and an external weather API.
> **Status: Milestone 4** – JWT login, middleware (authentication, roles, request logging, error handling), role and ownership rules, frontend fully connected to the backend with AJAX, PHPUnit and Postman tests.
> **Milestone 4 extension** – the app works like one Discord server: every **building** is a category with its own manager, residents, workers, stairways and chats (announcements are app-wide). Four roles (admin, manager, worker, resident), a private ticket chat for every assigned maintenance request, accounts created by admins and managers with a temporary password (no public registration), and a frontend rebuilt around it (buildings page, role-based maintenance page, channels grouped by building, first-login password screen). Backend, API tests, OpenAPI, Postman and frontend are updated.

## Entities and relationships

![ERD](docs/ERD.png)

| Entity | Main fields | Relationships |
| --- | --- | --- |
| `users` | `user_id`, `full_name`, `email`, `password_hash`, `role`, `home_building_id`, `stairway_id`, `must_change_password` | a resident belongs to one building and one of its stairways; writes `messages`; submits `maintenance_requests` |
| `buildings` | `building_id`, `name`, `address`, `manager_id`, `is_active` | one manager (a user); 1 to 4 stairways; many residents, channels and requests |
| `stairways` | `stairway_id`, `building_id`, `name`, `floors`, `apartments_per_floor` | belongs to a building (`A` to `D`); has its own chat |
| `building_workers` | `building_id`, `user_id` | links a worker to every building they serve (many to many) |
| `channels` | `channel_id`, `name`, `type`, `building_id`, `stairway_id`, `is_general`, `request_id` | general chat of a building (`is_general`) or chat of a stairway; `building_id` empty = management channel (Committee); `request_id` set = private ticket chat of that request |
| `messages` | `message_id`, `channel_id`, `user_id`, `message_text` | belongs to one channel and one user |
| `maintenance_requests` | `request_id`, `user_id`, `building_id`, `assigned_to`, `title`, `category`, `priority`, `status` | belongs to a resident, a building and (once assigned) a worker |
| `announcements` | `announcement_id`, `created_by`, `title`, `content` | app-wide: everyone reads all of them |

Foreign keys use `ON DELETE CASCADE`, except `messages.user_id`, `maintenance_requests.user_id`, `announcements.created_by` (a deleted user's history stays), `buildings.manager_id`, `users.home_building_id`, `users.stairway_id` and `maintenance_requests.assigned_to` (`SET NULL`). Details: [docs/DATABASE.md](docs/DATABASE.md).

## Roles and test accounts

The city has buildings with 1 to 4 stairways each (floors and apartments per floor are only stored and shown). Every sample account has the password **`Demo1234!`**. Think of the app as one Discord server: each building is a category.

| Role | Test account | What the role can do |
| --- | --- | --- |
| `admin` | `admin@example.com` (Eman Alajim) | everything, in every building; the only role that writes announcements and manages channels |
| `manager` | `ana.kovac@example.com` (Maple Court), `omar.hadzic@example.com` (Linden Tower) | runs their own buildings: maintenance requests, workers, resident accounts, moderation |
| `worker` | `marko.fixit@example.com` (serves both buildings) | reads the announcements, works on assigned requests, chats in the ticket chat |
| `resident` | `liam.novak@example.com`, `sofia.marin@example.com` (Maple Court), `noah.berg@example.com`, `mia.duran@example.com` (Linden Tower); Liam and Noah live in stairway A, Sofia and Mia in stairway B | their building's general chat, their stairway's chat, the announcements, their own maintenance requests |

Permission matrix (all rules live in `backend/rest/services/AccessPolicy.php`):

| Resource | resident | worker | manager | admin |
| --- | --- | --- | --- | --- |
| buildings | read own | read served | read own | full CRUD; the only role that creates, edits or deletes buildings |
| announcements | read all | read all | read all | full CRUD; the only role that writes them |
| channels | general and extra public channels of their building, their own stairway chat | none besides ticket chats (with a home building: like a resident) | reads every channel of their buildings and the Committee (in their home building, if not theirs: like a resident) | full CRUD, sees all |
| ticket chats (`Maple Court_1`) | their own request | requests assigned to them | requests of their buildings | all |
| messages | read and write where allowed, edit/delete own | same | same, and delete any message in their buildings' channels | everything |
| maintenance requests | create (residents, and managers who live in a building: for that building), see only their own, cancel or retitle while `new` | see assigned ones, move `assigned` → `in_progress` → `done` | see all of their buildings, set category / priority / status, assign a worker | everything |
| users | only the numbers (`GET /users/summary`) | same | list, create, edit and delete the **residents** of their buildings | full CRUD (never the password hash); cannot delete themselves or change their own role; the last admin cannot be deleted or demoted |
| own profile (`/auth/me`) | change name, email, password | same | same | same |

**There is no public registration.** An admin or manager creates an account (`POST /users`). If no password is sent, the API generates a random 12-character one and returns it **once** as `temporary_password`; it is never logged. The new user can only use `GET` and `PUT /auth/me` (everything else answers 403) until they choose a new password, which must differ from the temporary one. A resident must be created with an existing `home_building_id` and a `stairway_id` of that building.

**Maintenance flow:** resident submits (`new`) → manager reviews (`in_review`) and assigns a worker (`assigned`, the private ticket chat `<Building>_<id>` is created for resident, worker, manager and admin) → worker sets `in_progress` and `done`. `done` and `cancelled` are final.

## Authentication and middleware

- `POST /auth/login` returns a **JWT** (firebase/php-jwt, HS256, valid 1 h; after that the app sends you back to the login page). The frontend keeps it in `localStorage` and sends `Authorization: Bearer <token>` with every request.
- `AuthMiddleware` loads the user from the database on every request, so a changed role or a deleted account takes effect immediately, not only when the token expires.
- Brute-force protection: after 5 failed logins for one email (or 50 from one IP address) within 15 minutes, login answers **429** until the 15 minutes are over.
- Request flow: `RequestLogMiddleware` → `AuthMiddleware` (401, 403 while the temporary password is still active) → `RoleMiddleware` (403, admin / manager routes) → route → service → DAO → MySQL. Any exception goes to `ErrorMiddleware`, which answers `{"error": "..."}`.
- Logs (not committed): `backend/logs/info.log` has every request, logins and external API calls; `backend/logs/error.log` has exceptions, database errors, failed logins, 401/403 answers and external API failures. Example:
  ```
  [2026-12-09 18:41:07] INFO GET /channels 200 user=2 role=resident 4ms
  [2026-12-09 18:41:07] ERROR GET /channels/5 403 user=2 role=resident You do not have access to this channel
  ```

## External API

The dashboard shows the **current weather at the building** from [Open-Meteo](https://open-meteo.com/) (free, no API key). The backend endpoint `GET /weather` loads the current temperature, humidity, wind and weather type (forecast API) for the building's fixed coordinates (`weatherLatitude` / `weatherLongitude` in `config.php`), so each dashboard load makes only one external call. Without coordinates it first looks up `weatherCity` (geocoding API). It uses a 5 second timeout, logs every call, and answers **503 "Weather information is currently unavailable."** when the API cannot be reached, so the rest of the dashboard keeps working.

## Project structure

```
frontend/   index.html, css/, views/ (one HTML file per view), static/,
            js/ config.js, auth.js, rest-client.js, utils.js, router.js, app.js,
                services/ (only files that call the API), controllers/ (one per view)
backend/    index.php, rest/ (routes/, services/, dao/), middleware/, config/, logs/,
            tests/ (unit/, api/), phpunit.xml, swagger/
docs/       ERD.png, AI_LOG.md, DATABASE.md, openapi.json, building_management.sql,
            reset_database.sql (local reset only), postman/
AGENTS.md   rules for AI assistants
```

Frontend views: login, dashboard, chat channels (grouped by building, with the private ticket chats), announcements, maintenance (each role gets its own buttons), buildings, users (admins and managers), profile (also the first-login password change), 404. Navigation is hash-based (`#/dashboard`), so pages change without a reload.

## Running locally (XAMPP)

1. Put the project folder in `C:\xampp\htdocs\` as `WebProgSEM3` (the URLs below, `backend/phpunit.xml` and the Postman environment use this name) and start **Apache** and **MySQL** in the XAMPP control panel.
2. In phpMyAdmin (`http://localhost/phpmyadmin`), open the **Import** tab and import `docs/building_management.sql`. It creates the `building_management` database with sample data. It never deletes anything: if the tables already exist, the import stops. To reset a local database to the sample data, import `docs/reset_database.sql` first (it drops all tables, so never use it on a server with real data). If phpMyAdmin then answers `#1451 Cannot delete or update a parent row`, untick **Enable foreign key checks** on the Import tab and import it again.
3. Copy `backend/config/config.example.php` to `backend/config/config.php` and set:
   - `db`: host, name (`building_management`), user, pass (XAMPP default: `root` and an empty password)
   - `jwtSecret`: a random string of at least 32 characters, for example from `C:\xampp\php\php.exe -r "echo bin2hex(random_bytes(32));"`
   - `weatherCity`, `weatherLatitude`, `weatherLongitude`: the building's city and coordinates, for example `Sarajevo`, `43.8563`, `18.4131`
4. Install the PHP libraries (Composer is not on the PATH in XAMPP, so call it through PHP). XAMPP does not ship it: download `composer.phar` from https://getcomposer.org/download/ into `C:\xampp\php\` first.
   ```
   cd C:\xampp\htdocs\WebProgSEM3\backend
   C:\xampp\php\php.exe C:\xampp\php\composer.phar install
   ```
5. Check the API: `http://localhost/WebProgSEM3/backend/` must show `{"name":"Building Management System API", ...}`. A 404 means Apache is not running or the folder name is different; `{"error":"Internal server error"}` means `config.php` is wrong (details in `backend/logs/error.log`).
6. Open the app: `http://localhost/WebProgSEM3/frontend/` and log in with a test account above.
7. API: `http://localhost/WebProgSEM3/backend/`, Swagger: `http://localhost/WebProgSEM3/backend/swagger/` (log in with `POST /auth/login`, click **Authorize**, paste the token).

## Tests

From the `backend` folder:

```
C:\xampp\php\php.exe vendor\bin\phpunit --testsuite unit    # 145 unit tests, no database needed
C:\xampp\php\php.exe vendor\bin\phpunit --testsuite api --fail-on-skipped     # 55 API tests, Apache + MySQL must run; they are skipped (and the run fails) unless the sample data is imported
```

Postman (75 requests, 101 checks): import `docs/postman/BuildingManagement.postman_collection.json` and `BuildingManagement.postman_environment.json`, select the environment and click **Run collection**. From the command line: `newman run docs/postman/BuildingManagement.postman_collection.json -e docs/postman/BuildingManagement.postman_environment.json` (`npm install -g newman`).

## Links

- Swagger documentation: [http://localhost/WebProgSEM3/backend/swagger/](http://localhost/WebProgSEM3/backend/swagger/)
- Deployed application: _added in Milestone 5_
