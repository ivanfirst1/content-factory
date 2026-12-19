# Beget API ↔ GitHub Actions integration contract

The runner now receives only a job UUID as a workflow input. Project configuration and job input are fetched server-to-server from the existing PHP API, signed with the shared HMAC secret. Do not send config JSON, project options, API keys or other settings as workflow inputs.

## PHP route wiring

1. Keep the current production API file as the base; do not replace its auth, CORS, session or database code.
2. Include `worker_payload_handler.php` after `$pdo`, `$config`, `$method`, and `$route` are initialized and before the normal `requireAuth()` section. The worker route authenticates using HMAC and does not use a browser session.
3. The runner signs exactly: timestamp + newline + `GET` + newline + request path + newline. The API rejects timestamps older than five minutes.
4. The dispatch helper now sends only `job_id` to workflow_dispatch. Call it after the job row has been committed. Store the GitHub token, repository and ref in Beget private config only.
5. Configure GitHub Actions secret `CF_WEBHOOK_SECRET` to match Beget `security.github_webhook_secret`; configure `GOOGLE_AI_API_KEY` and optional `PIXABAY_API_KEY`. Set repository variable `CF_API_BASE_URL` to the API origin (normally `https://factory.ivanfirst.ru`).

## Job payload

The worker route returns the saved job fields and the project's `config_json`. The runner maps content type separately from orientation: shorts + VERTICAL, long_form + HORIZONTAL, ad + ad. Unsupported combinations fail rather than being guessed.

## Important existing generator constraint

The current script generator reads configured prompt files from `projects/{project.folder}/...`. A database-created project must point `project.folder` and `generation.prompt_files` at prompt files that actually exist in the checked-out repository. This integration does not fabricate missing prompts or silently reuse another project's prompts.

## Safety

No SQL migration is required for the worker payload route. The webhook handler's event bookkeeping does require the already-planned `webhook_events` extension migration; verify that migration has been applied before enabling callbacks. No live dispatch or production deployment is performed by this branch.
