# AGENTS.md

## Project
Building Management System: A web application for residents and managers to handle community chat rooms, maintenance requests, and building announcements.
Roles: admin (app owner, sees everything), manager (responsible for their buildings), worker (maintenance, can serve several buildings), resident (belongs to one building). Entities: users, buildings, stairways, building_workers, channels, messages, maintenance_requests, announcements. Think of it as one Discord server: each building is a category.

## Project status
- Milestone 1 (done): project structure, static SPAP frontend, draft ERD.
- Milestone 2 (done): MySQL database with sample data and the DAO layer.
- Milestone 3 (done): services, FlightPHP routes, OpenAPI/Swagger, external weather API.
- Milestone 4 (in review): buildings as categories with four roles (admin, manager, worker, resident), private ticket chats, temporary-password accounts (no public registration), JWT authentication, middleware (auth, roles, request logging, errors), role and ownership rules, frontend fully connected through AJAX (services/controllers), PHPUnit and Postman tests.

## Technology stack
- Frontend: HTML, CSS, vanilla JavaScript (fetch, no jQuery), Bootstrap 5 (SB Admin 2 template), Font Awesome, single-page application (SPA) with hash routing
- Backend: PHP 8.2 with FlightPHP (REST API), PDO, MySQL
- Local server: XAMPP
- Libraries: flightphp/core, firebase/php-jwt ^7 (Composer, backend/composer.json), phpunit/phpunit ^11.5 (dev only), Swagger UI 5.17.14 from a CDN. Ask before adding others.
- External API: Open-Meteo (geocoding + forecast, no API key).

## Folder structure
- frontend/: index.html, css/, views/ (one HTML file per view), static/,
  js/ (config.js, auth.js, rest-client.js, utils.js, router.js, app.js, services/, controllers/)
- backend/: index.php, rest/ (routes/, services/, dao/), middleware/, config/, logs/, tests/ (unit/, api/), phpunit.xml, swagger/
- docs/: AI_LOG.md, DATABASE.md, openapi.json, building_management.sql, ERD.png, postman/ (collection + environment)
- Root: README.md, AGENTS.md

## Database 
- Database name: building_management (MySQL, InnoDB, utf8mb4). Schema and sample data: docs/building_management.sql. Documentation: docs/DATABASE.md. Diagram: docs/ERD.png.
- Tables and primary keys: users (user_id), buildings (building_id), stairways (stairway_id), building_workers (building_id + user_id), channels (channel_id), messages (message_id), maintenance_requests (request_id), announcements (announcement_id).
- Foreign keys: messages.channel_id -> channels, messages.user_id -> users (SET NULL), maintenance_requests.user_id -> users (SET NULL), maintenance_requests.building_id -> buildings, announcements.created_by -> users (SET NULL), stairways.building_id -> buildings, channels.building_id -> buildings, channels.stairway_id -> stairways, channels.request_id -> maintenance_requests, building_workers -> buildings and users: ON DELETE CASCADE. buildings.manager_id, users.home_building_id, users.stairway_id (-> stairways) and maintenance_requests.assigned_to use ON DELETE SET NULL.
- Allowed values: users.role is admin, manager, worker or resident; channels.type is public or private; maintenance_requests.status is new, in_review, assigned, in_progress, done or cancelled; category is plumbing, electrical, heating, elevator, common_area or other; priority is low, normal or urgent. stairways.name is A-D, unique per building (1 to 4 per building, checked in the service); floors and apartments_per_floor are greater than 0. channels.is_general = 1 is a building's general chat; a channel with stairway_id is that stairway's chat; channels.building_id NULL = management channel (Committee), always private; a channel with request_id is the private ticket chat of that request.
- A deleted user's messages, requests and announcements stay and show as "Deleted user". A building with is_active = 0 is visible to the admin only and read-only until reactivated. A worker with open requests in a building cannot be removed from it. A password change ends older tokens. Changing a user's role away from manager or worker removes their buildings and unfinished requests.
- Password handling: users.password_hash stores a password_hash() hash. It is never returned by the API.
- If the schema is changed (only after asking the user), update docs/building_management.sql, docs/DATABASE.md and the column list of the affected DAO in the same change.

## Frontend rules
- Each view is in its own file in frontend/views/.
- Use Bootstrap 5 classes; avoid inline styles.
- Views (views/*.html) contain only HTML: no `<script>`, no AJAX, no hard-coded data. Repeated markup (rows, cards) is a `<template>` that the controller copies.
- js/services/*-service.js are the ONLY files that call the backend, always through RestClient. Services know URLs, not the DOM.
- js/rest-client.js is the only place with fetch(): JSON in/out, adds `Authorization: Bearer <token>`, 401 -> login page, 403 -> message.
- js/controllers/*-controller.js handle the DOM and events and call services. One controller per view, registered in js/router.js.
- The JWT is stored in localStorage (js/auth.js). Role-based UI uses the classes `admin-only`, `staff-only` (admin + manager), `resident-only` and `worker-only` (set from `<body>` role classes in Utils.renderCurrentUser), but the backend checks every permission again.
- A user with a temporary password is sent to #/profile (RestClient on the 403 "You must change your temporary password first", LoginController on login) until the password is changed.
- Data from the API is put into the page with textContent (Utils.fill), never innerHTML, to prevent XSS.

## Backend rules
- Requests go: route -> service -> DAO -> database.
- Only services call DAO classes. Routes never call DAO classes directly.
- All SQL uses PDO prepared statements.
- Routes return JSON with correct HTTP status codes.
- DAO layer lives in backend/rest/dao/. Database.php creates the shared PDO connection from backend/config/config.php. BaseDao.php holds the reusable CRUD methods (getAll, getById, insert, update, delete).
- Every entity has its own DAO that extends BaseDao (UserDao, BuildingDao, ChannelDao, MessageDao, MaintenanceRequestDao, AnnouncementDao). A DAO passes its table name, primary key and list of writable columns to BaseDao.
- Entity-specific queries (for example getByEmail) go into that entity's DAO, never into a route or a service. No SQL outside backend/rest/dao/.
- DAO methods never decide HTTP status codes or business rules; that is the job of services and routes.
- Entry point is backend/index.php. Each entity has a service in backend/rest/services/ (extends BaseService) and a routes class in backend/rest/routes/.
- Services validate input and throw ApiException(message, status). Responses never contain password_hash, stack traces, SQL or file paths.
- Errors are JSON: {"error": "..."} (validation errors add "details"). Status codes: 200, 201, 400, 401, 403, 404, 429 (login limit), 500, 503.
- Every new endpoint must be added to docs/openapi.json.
- External API: WeatherService (Open-Meteo, no key), fixed building coordinates from config.php (weatherLatitude/weatherLongitude, so one call per request), 5 second timeout, every call logged to info.log, failures to error.log, friendly 503 message.

## Security and middleware rules
- Middleware classes live in backend/middleware/: AuthMiddleware (401), RoleMiddleware (403), RequestLogMiddleware (info.log), ErrorMiddleware (JSON errors + error.log). Never copy token or role checks into routes.
- Public routes: GET /, GET /openapi.json, POST /auth/login (there is no public registration; admins and managers create accounts). Every other route is inside the Flight::group with AuthMiddleware in index.php.
- Admin-only routes get RoleMiddleware(['admin']) and admin-or-manager routes RoleMiddleware(['admin','manager']) through RouteHelper::registerCrud($path, $factory, $adminOnly, $adminAndManager).
- The logged-in user is Flight::get('user') (user_id, full_name, email, role). AuthMiddleware loads it from the database on every request (AuthService::me), so role changes and deleted accounts take effect at once. Services receive it in the constructor. Never trust user_id, created_by or role from the request body.
- Permission rules: all building and role rules live in AccessPolicy (backend/rest/services/AccessPolicy.php); services call it, routes never do. Admins can do everything. Only admins write announcements (app-wide, every role reads all of them) and create, edit or delete channels. General and stairway chats are created and renamed with their building or stairway and cannot be deleted or renamed by hand. Managers act only inside the buildings they manage (requests, workers; they create, edit and delete resident accounts of those buildings, never other roles, and delete messages in those buildings' channels); they read every channel of those buildings, including all stairway chats, and the management channels, and in a home building they do not manage they read like a resident. Ticket chats are named buildingName_ticketNo (names ending in _<number> are reserved, and extra channels cannot end in " General" or " Stairway A-D"; general and stairway chats cannot be changed or deleted by hand). Residents see their home building's general and extra public channels, their own stairway chat, their own ticket chats and only their own maintenance requests; a resident account needs a stairway_id of its home building (admins and managers set it, residents cannot change it); only residents and managers with a home building create requests (a manager has management powers only over requests of buildings they manage, elsewhere they act as a resident). Workers see the ticket chats of requests assigned to them (with a home building, also what a resident of it would see). A ticket chat (private channel per assigned request) is readable by the requester, the assigned worker, the building manager and admins. Only admin/manager change category, priority, status or assignee; the assigned worker moves assigned -> in_progress -> done. Accounts are created by admin/manager with a random temporary password shown once (temporary_password); must_change_password = 1 blocks every route except GET/PUT /auth/me until the user sets a new one. An admin cannot delete their own account or change their own role, and the last admin cannot be deleted or demoted.
- Login limit: LoginThrottle (5 failed logins per email or 50 per IP in 15 minutes -> 429), stored in files in the system temp folder (no table).
- Ownership and private-channel rules live in the services (checkCanRead / checkCanModify in BaseService).
- JWT: firebase/php-jwt, HS256, created and checked only in TokenService. jwtSecret (at least 32 characters) and jwtExpiration are in config.php.
- Logging: Logger::info() / Logger::error(). info.log: every request (method, route, status, user, role, ms), logins, registrations, external API calls. error.log: exceptions, database errors, failed logins, 401/403 responses, external API failures. Never log passwords or tokens.

## Testing rules
- Unit tests (backend/tests/unit): services with mocked DAOs, no database. Run: `C:\xampp\php\php.exe vendor\bin\phpunit --testsuite unit` (or `composer test`).
- API tests (backend/tests/api): real HTTP requests to the running API; every test deletes what it creates. Run with `--testsuite api --fail-on-skipped` (or `composer test:api`).
- Postman: docs/postman/BuildingManagement.postman_collection.json + environment (run with Postman or `newman run`).
- A new rule or endpoint gets at least one unit or API test. Every permission rule gets a test per role it affects (allowed and forbidden).
- API tests need the sample data of docs/building_management.sql (re-import reset_database.sql then building_management.sql if the database was changed).

## Conventions
- PHP classes: PascalCase (UserService, UserDao). Files are named after the class.
- JavaScript and PHP variables: camelCase. Database tables and columns: snake_case.
- JavaScript files: kebab-case (maintenance-request-service.js); JS objects: PascalCase (MaintenanceRequestService, ChannelsController).

## Rules for AI assistants
- Do not add new libraries or frameworks without asking me first.
- Do not change the database schema without asking me first.
- Never put passwords, keys or secrets in code; they belong in backend/config/config.php, which is not committed. Update config.example.php instead.
- Do not edit files in backend/logs/.
- Make small changes and explain what you changed and why.
- Never commit, push or merge. The student reviews every change and opens the pull request.
- Never run write requests (POST/PUT/DELETE) against the local database outside the test suites, which clean up after themselves.
- **Existing File & Folder Protection:** If a file or folder already exists in the project workspace, keep it as-is. Do not overwrite, delete, or recreate existing files or directories unless explicitly instructed.

