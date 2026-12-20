# GitHub App authorization, selection and initial import

This optional GitHub.com integration lets an existing CodeAtlas project owner verify an installation, select a repository and confirm a branch head. A separate **Import and index** action downloads exactly that commit into a private snapshot and starts normal project indexing.

## Register a development app

1. In GitHub, open Settings → Developer settings → GitHub Apps → New GitHub App. For an organization, start from its settings. Use a separate app for each environment.
2. Enter a unique name and your actual homepage URL. For a local server at `http://localhost:8000`, set the callback URL to `http://localhost:8000/github/callback`. Use HTTPS in production. Leave the setup URL empty and disable authorization during installation, device flow and webhooks. Keep user token expiration enabled.
3. In Repository permissions choose **Contents → Read-only** and keep **Metadata → Read-only**. Leave other repository, organization and account permissions unset. Subscribe to no events.
4. Select **Only on this account** for private testing. To support installations on other accounts or organizations select **Any account** if appropriate. Create the app.
5. Copy the numeric App ID and Client ID from General. Use the slug from the app's public URL `https://github.com/apps/<slug>`. Generate a client secret and save it in your secret manager.
6. Open **Credentials → Key pairs → New key**. Move the downloaded RSA PEM outside the checkout and web root, or into ignored `storage/app/private/github/`. Limit access to the PHP identity (e.g. directory 0700 and file 0600 on Unix, equivalent ACLs on Windows). For containers mount it read-only and use the path inside the container. Remove extra copies. Revoke compromised keys and secrets in GitHub and replace them.

## Configure CodeAtlas

Set the following in the server environment or local untracked `.env`. Replace all angle-bracket placeholders.

```dotenv
APP_URL=http://localhost:8000
GITHUB_APP_ID=<numeric-app-id>
GITHUB_APP_SLUG=<app-slug>
GITHUB_APP_CLIENT_ID=<client-id>
GITHUB_APP_CLIENT_SECRET=<client-secret>
GITHUB_APP_PRIVATE_KEY_PATH=/absolute/private/path/github.pem
GITHUB_APP_CALLBACK_URL=http://localhost:8000/github/callback
```

Use the same scheme, hostname and port in the browser, GitHub and CodeAtlas. For Docker on port 8080 adjust both URLs. Configure trusted reverse proxies correctly. Use a stable Laravel APP_KEY, PHP OpenSSL, persistent sessions with SameSite=Lax and a trusted shared cache with atomic locks and TTLs (e.g. Redis). Use secure cookies in production. Run `php artisan config:clear` locally or rebuild the production cache with `php artisan config:cache` and restart long-running workers. Protect the cached configuration like the environment. Never use VITE_ variables for credentials. Disable debug output and HTTP body/header tracing, and omit query strings on the callback from proxy and access logs.

## Lifecycle and boundaries

- POST `/projects/{project}/github/authorize` requires an authenticated verified owner, CSRF protection and no connected source. A random state binds an encrypted project ID and PKCE verifier to the user and session through a hashed cache key for ten minutes. GitHub receives the S256 challenge.
- GET `/github/callback` consumes state under a cache lock before exchanging a code. Ownership and source status are checked again. Callback installation IDs are ignored. The server calls `GET /user` and `GET /user/installations` with the user token. Pages are constructed locally (100 entries per page, maximum 100 pages). Redirects are disabled. Only active installations of the configured app on personal and organization accounts are shown.
- The server encrypts the user access token, numeric GitHub user ID, verified installations and temporary choice with Laravel Crypt. The cache key binds the grant to the CodeAtlas user, session ID, project and configured app. Only explicitly selected display fields enter Inertia. Refresh tokens are discarded. Existing Phase 1 sessions need a fresh authorization.
- The deadline is fixed at the earlier of ten minutes from the start of token exchange or GitHub's token expiry. No search or confirmation extends it. Cancel selection (`DELETE /projects/{project}/github/selection`) and restarting OAuth remove the grant and invalidate pending authorization. A GitHub 401 invalidates the affected grant. Session logout or rotation makes the previous key unreachable, and the cache TTL removes any remaining encrypted data. Closing the dialog alone keeps the grant until expiry. Local cancellation does not revoke the app on GitHub.
- App JWTs use RS256, client ID as issuer, a 60-second clock allowance and expiry nine minutes from signing. Keep server clocks synchronized. The backend can mint a fresh read-only installation token for 1–500 explicit repository IDs, rejects expired or nearly expired tokens and does not cache them. GitHub normally expires these after one hour. This helper is not exposed through HTTP or invoked by discovery.

## Selecting a branch

All selection requests use the existing authenticated, verified owner session and CSRF protection. The three POST operations below share a limit of 30 requests per minute with cancellation. Each operation checks for a connected source, a live grant and an active installation from `GET /user/installations`. Only the GitHub **user token** is used. Installation access alone cannot authorize a user.

1. POST `/projects/{project}/github/repositories` with a numeric `installation_id`. The server reads `GET /user/installations/{id}/repositories` and returns a small allowlist of fields. Search filters the entire returned list in browser memory by case-insensitive substring of owner/name, including name-only queries. It issues no per-keystroke requests.
2. POST `/projects/{project}/github/branches` with the installation ID and numeric `repository_id`. The server looks up the stable ID again within that user's installation, then lists `GET /repos/{owner}/{repo}/branches`. The picker preselects the current default only if present. Empty repositories cannot be confirmed. The latest branch list is bound to this repository and installation in the encrypted grant.
3. POST `/projects/{project}/github/confirm` with both IDs and `branch`. The server requires a previously listed branch, looks up the repository again by ID and resolves the current head via `GET /repos/{owner}/{repo}/branches/{branch}`. Each path segment is encoded separately. A rename within the same account uses the verified new name. A deleted or transferred repository, removed branch, changed access or redirect requires refreshing the list. The server uses the head at confirmation time even if it advanced after listing. Client-supplied SHAs, names or other additional fields are rejected.

The encrypted selection includes project, GitHub user, installation and repository IDs, current owner, name, full name, visibility, branch, full SHA and validation time. The picker shows a shortened SHA. The selection expires with the grant. Concurrent tabs in the same project and session share one choice. Start again if another tab changed it.

Repository and branch discovery each support up to 20 pages of 100 entries. Over-limit lists fail explicitly instead of showing incomplete search results. Discovery never follows GitHub pagination URLs or redirects. Requests use a 3-second connection timeout and a 10-second per-request timeout. Large accounts can encounter rate limits or a web server deadline. Retry later or narrow installation access. Search reflects the last load and subsequent operations recheck access.

## Initial import

POST `/projects/{project}/github/import` accepts only the opaque `selection_id` shown with the confirmed choice. It is a version check within the authenticated session. The server reads the branch and SHA from the encrypted grant. The shared throttling rules apply, plus five imports per minute. A per-project lock prevents duplicate downloads. A second tab changing the choice, cancellation or expiry invalidates it. The server checks the grant before publication and again before commit. Successful publication consumes the grant. A recoverable failure leaves the original deadline intact.

The server rechecks installation and repository access with the **user token** before download and again after validation. The stable repository ID resolves a rename. A move during download fails safely. The server requests `GET /repos/{owner}/{repo}/zipball/{sha}` using the confirmed SHA even if the branch advances. A missing commit fails the import. Only a single 302 to the matching HTTPS `codeload.github.com` ZIP path is accepted. No custom port, user info, fragment or further redirect is allowed. The second request carries no Authorization header. Treat the temporary URL as a secret. Disable outgoing HTTP tracing and query logging. No installation token, refresh token, Git client or Git history is needed.

### Runtime and bounds

Use PHP 8.4 with ext-zip (included in Docker and enabled in CI), HTTPS streaming support, a shared cache with locks, a running scheduler and a worker on `indexing`. The app and workers must share the private snapshot volume. No schema migration or permission change is needed. After deploying, rebuild assets and configuration and restart long-running workers.

| Optional environment setting | Default per import |
| --- | --- |
| GITHUB_IMPORT_ARCHIVE_BYTES | 33,554,432 (32 MiB compressed) |
| GITHUB_IMPORT_EXPANDED_BYTES | 134,217,728 (128 MiB including skipped files) |
| GITHUB_IMPORT_TEMPORARY_BYTES | 67,108,864 (64 MiB of payload, archive plus two accepted copies, excluding filesystem overhead) |
| GITHUB_IMPORT_ENTRIES | 10,000 ZIP entries including directories and skipped files, same ceiling on distinct path prefixes |
| GITHUB_IMPORT_PATH_BYTES | 240 max for the relative ASCII path, generated root separately limited to 255 |
| GITHUB_IMPORT_SECONDS | 45 maximum, shortened by remaining grant lifetime |

Existing upload limits still apply. At most 512 accepted files, 524,288 bytes per file and 16,777,216 bytes combined. Lower scanner or project settings win. The synchronous operation checks elapsed time between reads, requests, entries and publication steps. Connection budget is 3 seconds, discovery requests 10 seconds, each archive request up to 15 seconds with a 4-second read timeout. PostgreSQL lock waits during publication are capped at 3 seconds. The 45-second budget fits the default 60-second nginx FastCGI read timeout and Docker PHP's 120 seconds. A blocking filesystem call can overrun a cooperative deadline. Check proxy limits and available space across concurrent projects. No global timeout is increased.

### Archive handling and storage

Only single-volume standard ZIP archives with a single generated root are supported. ZIP64, encrypted files, ambiguous paths, unsupported characters, duplicate or conflicting entries and special devices fail the import. The ZIP comment, if present, must match the commit. Each entry is streamed and checked for size and CRC. The reader never calls extractTo, executes scripts or follows links. It skips symlinks, binary or invalid UTF-8 content and the shared RepositoryFilePolicy exclusions, including .git, .env variants, .pem, .key, vendor, node_modules, storage and bootstrap/cache. No submodules or LFS objects are fetched separately. A text LFS pointer can remain. File filtering cannot guarantee removal of all secrets. Review the repository before granting access. A hard limit violation or an empty accepted set aborts the entire operation.

A random private directory on `repository_uploads` holds the archive and validated tree without a browser upload session. Cleanup runs on exit. The hourly scheduler runs `php artisan github-imports:prune` for abandoned GitHub staging directories older than one hour. Monitor disk usage after process crashes, including snapshot staging on the separate disk.

### Publication and indexing

The shared project row lock serializes local, browser and GitHub publication. Strict snapshot materialization verifies the sorted path, byte size and SHA-256 manifest, publishes atomically and checks existing content on reuse. The source stores the stable GitHub repository ID in external_id. Metadata records the app, installation, owner, name, visibility, selected branch, SHA, import time, active revision and run IDs and file counts. No credential enters these records or the job.

The snapshot fingerprint identifies accepted content within a project and source. The first commit stays in commit_hash. The branch column holds the first branch when it fits 255 characters. Revision metadata github_imports preserves each distinct SHA and full branch pair. The active source supplies current provenance to the overview. Identical content reuses the revision and any running or completed run. Use **Retry indexing** for a failed run with a valid snapshot. Enqueueing follows commit. Workers read only the snapshot. The existing analyzers, chunking and Ask AI use the same revision. An enqueue failure is recorded as failed. If a request loses its response, reload the project before retrying.

DELETE `/projects/{project}/github/source/{run}` deactivates the source and keeps revisions, snapshots and analysis. Revoking GitHub access does not erase existing private copies. Use **Sync repository** on the connected source to check its configured branch.

## Manual synchronization

1. Open the connected project after indexing finishes and choose **Sync repository**. If prompted, authorize GitHub. The callback resumes the check without asking for a repository or branch.
2. With an unchanged branch, verify the up-to-date message and last successful check time. This timestamp records either verified equality with the branch HEAD or successful publication. Indexing has its own status.
3. Push a change to a test repository and synchronize again. Compare the previous and current SHA, wait for indexing and verify a changed route or Ask AI citation.
4. Change only an excluded file and repeat. The new SHA shares the content revision and its completed analysis. Returning the branch to a historical commit restores its snapshot and project profile.
5. Remove installation access or delete the configured test branch. Verify the previous snapshot and check timestamp remain available. Restore access and retry. An expired grant requires authorization again.

POST `/projects/{project}/github/sync` takes no repository or branch input. Sync authorization uses the existing state, PKCE and encrypted cache, bound to the session, user, project, connected source and connection generation. Initial connection grants cannot be used for sync. Disconnect and reconnect invalidate older grants, including for the same repository. A successful check can reuse its grant until its original deadline.

The server resolves the current branch using the user token and stable repository ID. Equal SHAs skip archive download and indexing. Any different SHA, including a force push, uses the pinned archive import and the same resource limits. The project import lock serializes downloads. Changed commits wait for running indexing to finish. Publication locks the project and rechecks connection identity, prior SHA and grant. A failed download leaves the previous revision active. Indexing failure after publication is shown separately with a retry action. All checks are user-initiated.

## Retry repository indexing

On the project page, use **Retry indexing** when the active revision's latest attempt has failed. The owner can retry GitHub, uploaded and local directory revisions that have verified private snapshots. The request identifies the current revision and failed attempt. It uses the already stored files and keeps the source, revision, snapshot and prior attempts. No source credential or upload is involved. For local directories this action reads the original capture, even if the workspace has changed. Use **Scan repository** to capture new local content.

The server checks that the snapshot path belongs to the project and revision, rejects symlinks and verifies the sorted paths, file sizes and SHA-256 fingerprint. Missing or altered snapshots require restoration from trusted storage or a fresh scan/import. The worker verifies the snapshot again at the start of recovery.

Recovery creates a new run and restarts at inventory. Inventory reconciles files for the same revision and analyzers rebuild revision-scoped results. Completed runs on other revisions keep their analysis. Ask AI offers revisions with a completed run and defaults to the active one when ready. The normal polling refreshes the project after analysis completes. A retry is rejected while indexing is queued or running. The project lock protects the active attempt and coordinates with GitHub import and synchronization. Dispatch follows the commit.

To test manually in a development project:

1. Connect a test source and pick a failed indexing run with its snapshot still present. A worker failure before completion can produce this state.
2. Select **Retry indexing** and wait for the status to complete. Verify the same document paths, repository source and revision. For GitHub, check that the SHA remains the same.
3. Verify a route or model in the overview and ask a question that cites it. Check that a missing snapshot returns an error and queues no work.
4. For a local source, edit a workspace file after the failure. Retry uses the original file from the snapshot. Run a regular scan to index the edit.

A run whose worker disappears without recording a failure remains ineligible while marked running. Restore normal queue operation and inspect the failed job before retrying.

## Revision history and historical analysis

Open **Revisions** from the project page to see captures from GitHub, browser uploads and local directories. The list sorts by revision creation date, with ID as a tie breaker. It shows twelve revisions per page. Disconnecting a source keeps its revisions and analysis available to the project owner.

The **Active** badge marks the revision selected by the connected source. **View analysis** opens a stable, project-scoped link. This link selects the revision for reading. It does not change source metadata, activate a revision or queue indexing. Use **Return to current revision** to return to the project view.

GitHub commits with identical accepted files share one content revision. Expand **Associated commits** to inspect the recorded repository, branch, full SHA and first association date for each branch and SHA pair. The currently imported SHA comes from the active source metadata. Revision creation time and commit association time are separate.

Expand **Indexing attempts** to see up to ten attempts per page, their stage statuses and timing. The last completed analysis is shown separately from the latest attempt. Raw failure text and private storage metadata are excluded. Historical analysis requires a completed run and reads persisted revision-scoped models, routes, schema, and architecture facts. The profile and technology summary are only available when the stored project profile belongs to that same revision. CodeAtlas keeps one project profile. Other historical summaries are marked unavailable.

A missing snapshot does not erase saved analysis. Historical **Ask AI** requires an available snapshot and a completed latest indexing attempt. Its URL and submission are bound to the selected revision. The worker checks indexed source hashes before preparing evidence and reports an error if files are unreadable or changed. Existing Ask AI retrieval methods are unchanged. Access to this history and to saved repository content follows the project owner policy. It requires no additional GitHub permissions.

To verify in a development project:

1. Import and index a GitHub repository, then synchronize to a commit that changes an accepted file. Open **Revisions** and check that both captures appear, with the second active.
2. Expand the older revision's **Indexing attempts** and **Associated commits**. Open **View analysis**, check the expected models or routes, and refresh the URL. Check that returning to the project still shows the newer SHA.
3. From the older revision's analysis, open **Ask AI** and ask about a route unique to that capture. Verify the selected revision and cited source.
4. Synchronize a commit that changes only an excluded file. Verify the new association appears on the existing revision with its own date.
5. Disconnect the source and reopen both historical analysis links. Verify that the active badge is cleared and the saved analysis is still readable. Try the same link as a different user and verify access is denied.

## Manual verification

1. Start CodeAtlas with its usual database, cache and frontend. Sign in and create a project without a source. With configuration omitted, check that GitHub is disabled and existing source options still work.
2. Configure the app, reload and choose Connect source → Connect GitHub repository → Authorize with GitHub. Cancel once and check the localized cancellation message. Start again and approve.
3. Before installing, verify the empty list. Open Install GitHub App in the new tab, choose an account and selected test repositories, then return and choose Authorize again. Organization approval may be required.
4. Verify the login and account names. A sole installation and a sole accessible repository are selected automatically. With multiple repositories, type a mixed-case name or owner/name and choose an inline result with a click or the arrow keys and Enter. Try a nonexistent name. Change the repository or switch accounts and verify the old branch clears.
5. Choose a repository and check its visibility and default branch. Switch repositories and check that the branch resets. Try an empty repository and a branch containing a slash. Confirm and compare the short SHA with the latest GitHub commit. Reload and reopen the picker before expiry. Confirm the project remains disconnected without revisions or scans.
6. Cancel and confirm a new authorization is required. Repeat and let the ten-minute window expire. Try revoking access or deleting a test branch between listing and confirmation. Check the recovery messages in both languages and themes. Another CodeAtlas account must not see the project or its grant.
7. Authorize again and confirm a small test repository. Advance the branch after confirmation if desired. Select Import and index. Check the original full SHA, file counts, visibility, branch and indexing status. Verify models and routes, then ask about a known route and inspect the cited files.
8. Disconnect and verify history remains available. Reconnect after changing only an excluded file. Check the new SHA and reused content revision. Remove repository access before another import and verify publication fails without a connected source.
9. Run `php artisan test --filter=GitHub` against the project test database and `npm run test:github`. The tests use generated keys and fake HTTP responses. They do not validate your real GitHub credentials.

## Official GitHub references

- [Download a ZIP archive](https://docs.github.com/en/rest/repos/contents#download-a-repository-archive-zip)
- [Source code archives](https://docs.github.com/en/repositories/working-with-files/using-files/downloading-source-code-archives)
- [Registering a GitHub App](https://docs.github.com/en/apps/creating-github-apps/registering-a-github-app/registering-a-github-app)
- [User authorization and PKCE](https://docs.github.com/en/apps/creating-github-apps/authenticating-with-a-github-app/generating-a-user-access-token-for-a-github-app)
- [App JWTs](https://docs.github.com/en/apps/creating-github-apps/authenticating-with-a-github-app/generating-a-json-web-token-jwt-for-a-github-app)
- [User installations](https://docs.github.com/en/rest/apps/installations#list-app-installations-accessible-to-the-user-access-token)
- [Repositories accessible to a user token](https://docs.github.com/en/rest/apps/installations#list-repositories-accessible-to-the-user-access-token)
- [Branch listing and resolution](https://docs.github.com/en/rest/branches/branches)
- [Acting on behalf of a user](https://docs.github.com/en/apps/creating-github-apps/authenticating-with-a-github-app/authenticating-with-a-github-app-on-behalf-of-a-user)
- [Installation tokens](https://docs.github.com/en/rest/apps/apps#create-an-installation-access-token-for-an-app)
