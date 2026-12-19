# Beget API ↔ GitHub Actions integration contract

The runner now receives only a job UUID as a workflow input. Project configuration and job input are fetched server-to-server from the existing PHP API, signed with the shared HMAC secret. Do not send config JSON, project options, API keys or other settings as workflow inputs.

## PHP route wiring

1. Keep the current production API file as the base; do not replace its auth, CORS, session or database code.
2. Include `worker_payload_handler.php` after `$pdo`, `$config`, `$method`, and `$route` are initialized and before the normal `requireAuth()` section. The worker route authenticates using HMAC and does not use a browser session.
3. The runner signs exactly: timestamp + newline + `GET` + newline + request path + newline. The API rejects timestamps older than five minutes.
4. The integrated API candidate at `api-v1-index.php` includes the worker route and dispatch helper. It sends only `job_id` to workflow_dispatch after the job row has been inserted. Store the GitHub token, repository and workflow ref in Beget private config only. Expected private config shape:
   ```php
   'github' => [
       'actions_token' => 'GITHUB_FINE_GRAINED_TOKEN',
       'repository' => 'ivanfirst1/content-factory',
       'workflow_ref' => 'main',
   ],
   ```
   Keep the token out of Git and browser code.
5. Configure GitHub Actions secret `CF_WEBHOOK_SECRET` to match Beget `security.github_webhook_secret`; configure `GOOGLE_AI_API_KEY` and optional `PIXABAY_API_KEY`. Set repository variable `CF_API_BASE_URL` to the API origin (normally `https://factory.ivanfirst.ru`).

## Job payload

The worker route returns the saved job fields and the project's `config_json`. The project config must include `project.name`, `project.folder` (an existing folder under `projects/`) and `generation.prompt_files` pointing to files that exist in that folder. The runner maps content type separately from orientation: shorts + VERTICAL, long_form + HORIZONTAL, ad + ad. Unsupported combinations fail rather than being guessed. This workflow currently produces one video per job; `days` must be 1. TTS uses the `gemini-2.5-flash-tts` model with an explicit AUDIO response and writes returned PCM to WAV. If Google returns no audio or only silence, the job fails; the pipeline does not substitute a silent placeholder.

## Important existing generator constraint

The current script generator reads configured prompt files from `projects/{project.folder}/...`. A database-created project must point `project.folder` and `generation.prompt_files` at prompt files that actually exist in the checked-out repository. This integration does not fabricate missing prompts or silently reuse another project's prompts.

## Safety

No SQL migration is required by this integrated candidate: webhook idempotency uses the existing unique `event_key` plus the existing `event_type` and `processed_at` columns. The callback verifies the job and updates it in one transaction. The workflow file must be present on the repository's default branch before GitHub accepts `workflow_dispatch`; the `ref` supplied by Beget then selects the code revision to run. Merge the workflow through the normal PR chain before enabling dispatch. No live dispatch or production deployment is performed by this branch.
