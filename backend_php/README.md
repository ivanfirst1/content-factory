# IvanFirst Content Factory — PHP API foundation

This folder contains the first PHP 8.2+ backend layer for the Beget deployment. It is intentionally separate from the existing Python pipeline and React editor.

## Current scope

- MySQL 5.7-compatible schema for users, projects, jobs, audit logs and login throttling.
- First-admin setup endpoint protected by a one-time setup key.
- Session authentication, secure/HttpOnly cookie, CSRF protection and login throttling.
- Dashboard statistics and project CRUD foundation.
- Starts the existing `generate-horoscope-video.yml` GitHub Actions workflow from the server. GitHub token stays server-side.

This is a foundation, not the finished platform. Job status synchronization, artifact browsing/download, frontend login/dashboard integration, and other workflow forms are the next implementation steps.

## Beget deployment

1. Create a MySQL database with utf8mb4 on Beget.
2. Import `database/schema.sql` using phpMyAdmin.
3. Upload the contents of `public/` into the API document root (or configure the subdomain document root to this folder).
4. Upload `src/` and `config/` outside the public web root if possible. If you must keep them under the subdomain directory, deny direct access to those folders at the web server level.
5. Copy `config/config.example.php` to `config/config.php` and fill database credentials, a random one-time setup key, and a GitHub fine-grained token.
6. The GitHub token needs Actions: Read and write, and Metadata: Read-only for this repository. Never put it in React/Vite environment variables or commit it.
7. Ensure PHP 8.2+ with PDO MySQL, cURL and mbstring extensions.
8. Call `GET https://factory.ivanfirst.ru/api/v1/health` to verify the API.

## First administrator

Send a one-time JSON request to `POST /api/v1/auth/setup`:

```json
{
  "setup_key": "THE_ONE_TIME_KEY_FROM_CONFIG",
  "email": "admin@example.com",
  "password": "A_LONG_RANDOM_PASSWORD_14_CHARS_MINIMUM",
  "display_name": "Administrator"
}
```

After successful creation, remove the setup key from config and disable/remove the setup route in the next hardening pass. Do not share credentials in chat.

## API routes implemented

- `GET /api/v1/health`
- `POST /api/v1/auth/setup` (first user only)
- `POST /api/v1/auth/login`
- `GET /api/v1/auth/me`
- `POST /api/v1/auth/logout` (CSRF required)
- `GET /api/v1/dashboard`
- `GET /api/v1/projects`
- `POST /api/v1/projects` (admin/editor)
- `GET /api/v1/jobs`
- `POST /api/v1/jobs/generate` (admin/editor)

For mutating requests after login, send the `csrf_token` returned by login/me in the `X-CSRF-Token` header.

## Important

- This API does not run Python or FFmpeg on Beget. It dispatches the existing GitHub Actions workflow, where generation executes.
- The current workflow supports the `youtube_horoscope` project configuration. Other project modes need their matching workflow/pipeline before they can be launched from the dashboard.
- Do not overwrite the currently deployed files on Beget until the new API has been reviewed and tested on a staging path.
