# IvanFirst Content Factory — Admin UI

A dependency-free, same-origin admin interface for the existing PHP API. No FastAPI, MongoDB, Node.js runtime or browser-side AI secrets are used.

## Install location
Upload the contents of this directory to:
`public_html/admin/`

Then open:
`https://factory.ivanfirst.ru/admin/`

The UI calls the existing API at the same origin:
`/api/v1`

## Current API integration
- POST /auth/login and GET /auth/me use the existing PHP session cookie.
- POST /auth/logout sends the CSRF token returned by the login/me response.
- GET /projects and POST /projects.
- GET /jobs?limit=100 and POST /jobs.
- GET /jobs/{uuid}.
- Dashboard statistics are derived from actual project/job API responses.

## Deliberate limitations
- The current API candidate has no GET /assets listing route, so the Media Library displays an explicit integration note rather than fabricated demo assets.
- User management and editing existing projects are not exposed by the current API; no fake controls are presented.
- Creating a job calls the existing PHP API and can dispatch GitHub Actions if the server's private config has been deployed. Do not use this on production until the API integration and workflow are reviewed and deployed.
- The API's session cookie is Secure and same-origin. Serve the admin over HTTPS.

## Safety
This is a static frontend. It contains no passwords, database credentials, GitHub tokens or Google AI keys. Keep private config outside public_html. Back up existing files before deployment. This repository change does not deploy anything to Beget.