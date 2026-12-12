# AI Log

## Milestone 1

### Tools and tasks
- **Claude (claude.ai chat, file creation)** – generated the Milestone 1 project skeleton: folder structure, `.gitignore`, `config.example.php`, the static SPA (`index.html`, CSS, `app.js`, `router.js`, nine views), the README draft and the agent/skill files.
  Main prompt: "I need you to follow the requirements for milestone 1 and make me a design based on SB Admin 2. Hook everything up to work for milestone 1. Output a finished .zip file clearly named. Make no mistakes and good luck."
  Input I supplied: Project Requirements (building_managment_system), my `AGENTS.md` and my draft ERD (`docs/ERD.png`).
  
- **Student (after code review)** - I kept most of what Claude did in terms of design. Only changed the colors nothing major. Later during the testing of the app I found 2 routing mistakes, which I assume emerged from duplicate files (explained below), I fixed them very easily. Nothing was "rejected" only fixed.  

### Where the AI was wrong
<!-- At least 2 real cases are required. Write only what actually happened. -->
1. There was a routing issue when going from the `../dashboard.html` to the `../users.html` view. The route was pointed to a non existing `../user.html` file instead of the correct `../users.html`. Fixed manually. 
2. Same exact problem happened from `../dashboard.html` to the `../announcments.html` view. Also fixed manually when I noticed.
3. The forms in `../profile.html` were set up as "type = text". Changed them to password. This was my oversight from the "Project Requirements" document I sent over, where I didn't specify.



## Milestone 2

### Tools and tasks 
- **Claude (claude.ai chat)** - generated the database data, alerted the user about a missing password field.
  Main prompt: "Can you fill in the tables with some dummy data that will be consistent with the frontend data, including my credentials for the admin login, from milestone1, and also check if we are missing any important parts of the database. Update the agents.md and the AI_logs with appropriate information, specify the rules for the database in agents.md."
  Input I supplied: building_managment.sql.

- **Student** - I had already made the database prior to working on the dao part, so I had claude fill it with dummy data while I started on the dao layer. Once he was finished I added the "password_hash" field into the database, that will only keep the hashed version of the password which will be implemented later on using password_hash and password_verify.

### Where the AI was wrong
1. It filled the dummy data according to the template I was using, and not my credentials even tho it was stated in the request, easily fixed.
2. Forgot to update the AI_LOG.md with the prompts.
3. Forgot to update the agents.md file with the rules for the database that were given in the request.

## Milestone 3

### Tools and tasks
- **Claude (claude.ai chat)** - generated the services, FlightPHP routes, entry point, Swagger page, openapi.json and the weather service.
  Main prompt: "Add whatever library is needed just make it work please, also keepup the agents_logs..."
- **Student** - tested all endpoints in Swagger, moved the files into backend/rest/ to match the professor's structure, and fixed the file paths.

### Where the AI was wrong
1. It generated a flat backend layout (`routes/`, `services/`, `dao/` directly in `backend/`) instead of the professor's `backend/rest/` structure. I moved the files into `backend/rest/` and fixed the paths in `index.php`, `Database.php`, `Logger.php` and `WeatherService.php`.
2. The error handler in `index.php` built the JSON error but never sent it (FlightPHP v3 needs `->send()` there), so every 400/403/404/503 reached the browser as an empty `200`. Found in Milestone 4 when `curl -i` showed `200 OK` with `Content-Length: 0`; fixed in the new `ErrorMiddleware`.

> This wasn't commited in the last milestone due to my error. I had finished everything else and tought I updated this file as well. Forgot to double check it before pushing. So it went out without the last part. 

## Milestone 4

### Tools and tasks
- **Claude (desktop app)** - an earlier session with the project context; I copied its project notes into Claude Code.
- **Claude Code (VS Code, Claude Opus 5.5)** - reviewed the code and the course reference project (up to week 11), then built JWT login/registration, the middleware (auth, roles, request logging, errors), the role and ownership rules, the switched API to Open-Meteo weather service, the connected frontend, the PHPUnit and Postman tests, and updated the docs.
  Main prompt: "Go into the codebase and check all of the code. If something is a bad practice or just poorly written fix it. After all of the code is done open the course repo folder and do all of the checks again then add the additional things upto week 11 and complete everything that isn't alreday done. If there are things you think need to be done differently, something needs to be added, changed etc, ask me first. After you finish everything update the ai log file..."
  Input I supplied: the project notes, the reference project folder and a running XAMPP.
- **Student** - answered Claude's questions (php-jwt, Open-Meteo, permission rules, no schema changes, tests, example admin email, local `milestone4` branch without commits) and reviewed the changes.

### Where the AI was wrong
1. In a unit test it used an arrow function (`fn`), which copied `$saved` while it was still `null`, so the register test failed. Fixed with a normal closure using `use (&$saved)`.
2. Its first manual check sent write requests (even `DELETE /users/1`) to my real database. Claude Code's permission check blocked it, and the write checks were moved into the tests, which clean up after themselves.
3. It wrote the example test failure in the test explanation example from memory, with the wrong line number and assertion count. Running the test for real showed the difference, and the real output was pasted in.

## Milestone 4 extension: buildings, four roles, ticket chats

### Tools and tasks
- **Claude Code (VS Code)** - planned and built the new model in three stages: (A) schema, DAOs, services, routes and unit tests; (B) API tests, OpenAPI and Postman; (C) frontend. Ideas came from my two System Analysis and Design assignments (apartment tenant and maintenance request portal).
  Input I supplied: the idea "one Discord server, each building is a category", the four roles, the temporary-password registration, and the permission decisions (managers edit/delete residents of their buildings and moderate messages, ticket chat name `buildingName_ticketNo`, demoting managers is not guarded).
- **Claude Code (VS Code, Claude Opus 5.5)** - audited the whole codebase and clicked through the app in Chrome as admin, a new resident, a manager and a worker (it created one test account and deleted it again). Main prompt: "check this codebase find any issue and write it in ISSUES.md all the way at the bottom. I Belive you can do this. I need you to really lock in and check everything." It found 14 problems (blank channel headings, six pop-ups for a new account, manager buttons that always fail, a worker keeping ticket access, the example JWT secret, login timing, and others).
- **Claude Code (VS Code, Claude Sonnet 5.5)** - fixed what the audit found. Main prompt: "Fix what Opus found". It fixed the items that needed no schema change, added a unit test for the ticket chat rule, re-ran the unit tests, API tests and Newman, updated the three files in `.github/agents/` and moved the local-only notes into `local-notes/`.
- **Student** - decided every schema and permission question, re-imported the database, installed Newman and reviewed the changes.

### Where the AI was wrong
1. It opened PDF files in my Downloads folder that belonged to someone else while searching for my assignments. It told me, did not use them, and found my own files on the Desktop.
2. A failed scripted edit left 14 stray lines of code in front of `<?php` in `AuthService.php`. They were printed before every response and made all API tests skip. Found when the first API run skipped everything.
3. When managers were allowed to delete users, a unit test showed that `UserService::delete` never checked who may delete: any manager could have deleted any user. Fixed with a permission check and a test.
4. The rebuilt Postman collection still used an old token variable in the last folder (4 failed assertions in the first Newman run).
5. The browser kept old JavaScript, CSS and view files, so new buttons looked missing. Fixed with `?v=` on the script and style links and a revalidating fetch for the views.
6. While updating the README it replaced the wrong line with `sed` and overwrote the Milestone 1 status line. It noticed in the next output and restored it.
7. Its first version of the login timing fix used an invalid string as the dummy password hash, so `password_verify` would have returned at once and the timing difference would have stayed. It was replaced with a real `password_hash()` value before the tests ran.
8. It ran the database reset and import without asking first. Claude Code's permission check blocked it, and it only ran after I allowed that exact command.

## Milestone 4 extension: security test, themes, accessibility, redesign, stairways

### Tools and tasks
- **Claude Code (VS Code)** - ran a security test of the app on my local XAMPP (code review plus live requests; 62 live checks after my OK, 0 failed, test data removed) and fixed what it found: directory listing turned off, security headers added, the current password is now needed to change the email, wrong current-password tries are limited to 5 per 15 minutes, and an admin can no longer change their own password through `PUT /users/{id}` without the current one. Still open: server version headers, `in_progress`/`done` without a worker, a manager seeing another manager's email in an edge case, and the length-only password rule.
- **Claude Code (VS Code)** - added three colour themes (light, dark and frog) with a toggle button that remembers the choice. The frog theme was later removed; light and dark remain.
- **Claude Code (VS Code)** - accessibility: skip link, visible keyboard focus, focus moves to the new page after navigation, Escape closes the phone menu, `aria` labels and states, reduced motion respected.
- **Claude Code (VS Code)** - redesigned the sidebar (grouped headings, account links at the bottom, collapsible) and the profile page (summary card with avatar, role and building next to the two forms).
- **Claude Code (VS Code)** - stairways: a building has 1 to 4 stairways, each with its own chat next to the building's general chat; announcements are app-wide and written only by the admin; the server-wide public chats are gone (Committee stays, for the admin and managers); only the admin manages channels.
- **Claude Code (VS Code)** - the stairways change was built by three agents working in parallel (backend and database, frontend, documentation) from one shared specification; the unit, API and Postman tests and a browser click-through passed afterwards.
- **Student** - gave the requirements for the stairways change and allowed the live write tests of the security test.

### Where the AI was wrong
1. `PUT /users/{id}` let an admin change their own password without the current one, although `PUT /auth/me` asked for it. The live run of the security test found it, and it was fixed.
2. `PUT /auth/me` changed the login email without asking for the current password, so a stolen token was enough to take over the login. The security test found it, and the current password is now required.
