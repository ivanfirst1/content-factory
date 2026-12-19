# Beget API ↔ GitHub Actions integration contract

The runner receives only a job UUID as a workflow input. Project configuration and job input are fetched server-to-server from the existing PHP API, signed with the shared HMAC secret. Do not send config JSON, project options, API keys or other settings as workflow inputs.

## PHP route wiring

The integrated candidate is `deployment/beget/api-v1-index.php`. It is a full API router based on the supplied existing Beget API source. It includes both `github_actions_dispatch.php` and `worker_payload_handler.php`, preserves the existing login/session, CORS, CSRF and project/job routes, and adds dispatch and worker-payload handling.

For a controlled deployment only:
1. Back up the current `public_html/api/v1/index.php`.
2. Upload `api-v1-index.php` renamed to `index.php`.
3. Upload `github_actions_dispatch.php`, `worker_payload_handler.php` and `worker_asset_upload_handler.php` beside it in `public_html/api/v1/`.
4. Keep `private/config.php` outside the public directory and add the GitHub settings there. Do not put secrets in Git or browser code.

Expected private config shape (use real secret values only in Beget's private config; never paste them into chat or Git):

```php
'github' => [
    'actions_token' => 'GITHUB_FINE_GRAINED_TOKEN',
    'repository' => 'ivanfirst1/content-factory',
    'workflow_ref' => 'main',
],
```

The token needs Actions: write access to this repository. The workflow must first reach the repository default branch before GitHub accepts `workflow_dispatch`; `workflow_ref` selects the code revision to execute. Do not set the production ref to `main` until the reviewed PR chain has landed there.

The worker route signs exactly: timestamp + newline + `GET` + newline + request path + newline. The API rejects timestamps older than five minutes.

## GitHub Actions settings

- Repository variable `CF_API_BASE_URL`: `https://factory.ivanfirst.ru`.
- Secret `CF_WEBHOOK_SECRET`: same value as Beget `security.github_webhook_secret`.
- Secret `GOOGLE_AI_API_KEY`: Google AI key used for generation and TTS.
- Secret `PIXABAY_API_KEY`: optional.

## Job payload and generation

The worker route returns the saved job fields and the project's `config_json`. The project config must include `project.name`, `project.folder` (an existing folder under `projects/`) and `generation.prompt_files` pointing to files that exist in that folder. The runner maps content type separately from orientation: shorts + VERTICAL, long_form + HORIZONTAL, ad + VERTICAL. Unsupported combinations fail rather than being guessed. This workflow currently produces one video per job; `days` must be 1.

TTS uses `gemini-2.5-flash-tts` with an explicit AUDIO response and writes returned PCM to WAV. If Google returns no audio or only silence, the job fails; the pipeline does not substitute a silent placeholder.

## Where generated files are available

The workflow uploads `output/videos/`, `output/scripts/`, `output/audio/` and `job-result.json` as a GitHub Actions artifact for 14 days. The API callback stores the GitHub run URL in `jobs.github_run_url`; the authenticated `GET /api/v1/jobs` and `GET /api/v1/jobs/{uuid}` responses expose that URL so the user can open the run and download its artifact.

The runner now streams the finished MP4 to the HMAC-protected `POST /api/v1/worker/jobs/{uuid}/asset` route before marking the job successful. The PHP handler verifies the timestamp, request path, SHA-256 checksum and HMAC signature, accepts MP4 only (maximum 500 MB), and stores the file under `private/storage/content-factory/videos/{job_uuid}/video.mp4`, outside `public_html`. It inserts a `kind='video'`, `status='ready'` row into the existing `assets` table using the confirmed columns; no SQL migration is required. The job result includes the asset metadata. The authenticated owner-only `GET /api/v1/assets/{id}/download` route streams the private file after checking project ownership and resolving the path under the private storage root. GitHub artifacts remain available for 14 days as a secondary copy. Before deployment, confirm the Beget PHP account can create/write `private/storage/content-factory`, that the account's PHP execution timeout and proxy limits permit uploads up to 500 MB, and that private storage is included in backups. No live upload or production request has been run.

## Important existing generator constraint

The current script generator reads configured prompt files from `projects/{project.folder}/...`. A database-created project must point `project.folder` and `generation.prompt_files` at prompt files that actually exist in the checked-out repository. This integration does not fabricate missing prompts or silently reuse another project's prompts.

## Safety and validation

No SQL migration is required by this integrated candidate: webhook idempotency uses the existing unique `event_key` plus the existing `event_type` and `processed_at` columns. The callback verifies the job and updates it in one transaction.

No live dispatch or production deployment has been performed by this branch. Back up the live API and test on staging before deployment. Keep the current production API available for immediate rollback.
