# PHP dispatch adapter

The file github_actions_dispatch.php dispatches an existing queued job to the workflow. It does not replace the API router or alter the database schema.

Store these values only in Beget private/config.php: GitHub fine-grained token with Actions: write, repository ivanfirst1/content-factory, and the reviewed production ref (normally main). Never expose the token to the browser.

Call cfDispatchPlatformJob after the jobs row has been inserted and committed. Pass the saved UUID, project slug, format/date and server-side config values. Never accept repository, ref, token, workflow filename or callback URL from request data.

GitHub returns HTTP 204 on successful dispatch. The helper changes queued to dispatching, and changes dispatching to failed if GitHub rejects the request. The workflow callback later updates running/succeeded/failed.

This adapter is not yet wired into public_html/api/v1/index.php. Merge reviewed code, configure Actions secrets, back up Beget files and test on staging before deployment.