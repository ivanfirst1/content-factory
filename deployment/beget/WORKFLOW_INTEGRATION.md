# Platform job workflow

This workflow runs one existing Python generator job and posts signed status callbacks to the live PHP API.

Inputs: `job_id` (UUID), `project` (projects/<slug>/config.yaml), `format` (shorts/long_form/ad), optional `date` (YYYY-MM-DD).

Required GitHub Actions secrets:
- `GOOGLE_AI_API_KEY` — generation API key.
- `CF_WEBHOOK_SECRET` — must exactly match `security.github_webhook_secret` in Beget `private/config.php`.
- `PIXABAY_API_KEY` — optional.

Never commit secrets or paste them into chat.

Callback: POST to `https://factory.ivanfirst.ru/api/v1/webhooks/github`; `X-CF-SIGNATURE` is lowercase hex HMAC-SHA256 of the exact raw JSON body. Payload includes event_id, job_id, status (running/succeeded/failed), result/error, github_run_id and github_run_url.

The MP4 is currently retained as a GitHub Actions artifact for 14 days. The callback stores result metadata in jobs.result_json; durable media storage and an assets row are a later step.

The workflow is manual-dispatch capable but does not run until the PHP API calls GitHub's workflow_dispatch endpoint. The API must dispatch the ref containing this workflow. For production, merge reviewed code first, then dispatch main.

GitHub token needs Actions: write for this repository and must be stored only in Beget private/config.php. workflow_dispatch returns HTTP 204; it does not return the run ID.

No database migration is included. Do not import the SQL export.