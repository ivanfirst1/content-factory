# Beget API compatibility patch

This patch is for the existing PHP API on Beget. It is not a database migration and is not deployed automatically.

## Verified database contract
- MySQL 5.7.21, utf8mb4.
- projects: owner_id, mode, config_json.
- jobs: UUID char(36), project_id, created_by, input_json, result_json; statuses queued, dispatching, running, succeeded, failed, cancelled.
- job_steps: unique (job_id, step_key); statuses pending, running, succeeded, failed, skipped.
- assets: job UUID, kind/status/relative_path metadata.
- publications: job UUID, platform/account, status draft/queued/publishing/published/failed.
- webhook_events: unique event_key; the integrated callback uses only event_key, event_type and processed_at.

## Integrated API candidate
`api-v1-index.php` is a complete candidate based on the supplied current API source. It preserves auth, CORS, sessions, CSRF and existing routes, and wires in the worker payload handler and dispatch helper. It is a review artifact only; it does not replace the live Beget API automatically. For deployment, back up the current `public_html/api/v1/index.php`, upload `api-v1-index.php` renamed to `index.php`, and place `github_actions_dispatch.php` plus `worker_payload_handler.php` beside it in the same `api/v1` directory. Do not upload the candidate until the private config and GitHub Actions secrets are prepared and a rollback copy exists.

## Webhook handler
The integrated candidate replaces the current `/webhooks/github` route block. It:
1. Verifies HMAC before writing.
2. Validates event key, job UUID and allowed job status.
3. Locks and verifies the job before inserting the event.
4. Writes webhook_events and updates jobs in one transaction.
5. Makes repeated event keys idempotent.
6. Prevents late events from regressing terminal jobs.

## Job dispatch
POST /jobs validates the project config, inserts the job, then dispatches `run-platform-job.yml` with only the job UUID. Beget `private/config.php` must define `github.actions_token`, `github.repository`, and `github.workflow_ref`. The project config must include `project.folder` pointing to an existing `projects/<folder>` directory and real prompt files under it. This workflow currently creates one video per job (`days=1`). TTS now requests actual audio from `gemini-2.5-flash-tts`; missing or silent audio fails the job instead of creating a silent placeholder. The workflow file must first reach the repository default branch for GitHub to accept `workflow_dispatch`; the configured `workflow_ref` selects the code ref to execute. Set the GitHub repository variable `CF_API_BASE_URL` to `https://factory.ivanfirst.ru`, and configure Actions secrets `CF_WEBHOOK_SECRET` (same value as Beget `security.github_webhook_secret`) and `GOOGLE_AI_API_KEY`; `PIXABAY_API_KEY` is optional.

## Safety
- Never import the supplied SQL export; it contains DROP TABLE statements and some INSERT data.
- Do not overwrite the live API before staging tests and rollback preparation.
- Keep private/config.php, database credentials, GitHub tokens and webhook secrets out of Git.
- No database schema changes are required for this handler.
