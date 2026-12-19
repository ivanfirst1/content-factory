# Beget API compatibility patch

This patch is for the existing PHP API on Beget. It is not a database migration and is not deployed automatically.

## Verified database contract
- MySQL 5.7.21, utf8mb4.
- projects: owner_id, mode, config_json.
- jobs: UUID char(36), project_id, created_by, input_json, result_json; statuses queued, dispatching, running, succeeded, failed, cancelled.
- job_steps: unique (job_id, step_key); statuses pending, running, succeeded, failed, skipped.
- assets: job UUID, kind/status/relative_path metadata.
- publications: job UUID, platform/account, status draft/queued/publishing/published/failed.
- webhook_events: unique event_key; statuses pending/processing/processed/failed; payload_json and processing timestamps.

## Webhook handler
github_webhook_handler.php is a replacement for the current /webhooks/github route block. It:
1. Verifies HMAC before writing.
2. Validates event key, job UUID and allowed job status.
3. Locks and verifies the job before inserting the event.
4. Writes webhook_events and updates jobs in one transaction.
5. Makes repeated event keys idempotent.
6. Prevents late running events from regressing terminal jobs.

## Not yet connected
POST /jobs still only creates a queued job. Existing workflows do not yet share a generic input contract: generate-batch.yml expects start_date/num_days/format/project; generate-horoscope-video.yml expects a horoscope project and a limited format. Do not dispatch production jobs until a dedicated workflow and callback contract are implemented and tested against the actual Python pipeline.

## Safety
- Never import the supplied SQL export; it contains DROP TABLE statements and some INSERT data.
- Do not overwrite the live API before staging tests and rollback preparation.
- Keep private/config.php, database credentials, GitHub tokens and webhook secrets out of Git.
- No database schema changes are required for this handler.
