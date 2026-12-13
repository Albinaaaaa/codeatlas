# GitHub App authorization and repository selection

This optional GitHub.com integration lets an existing CodeAtlas project owner verify an installation, select a repository and confirm a branch head. Confirmation does not attach a source, download code, create a revision or run scans.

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

Repository and branch discovery each support up to 20 pages of 100 entries. Over-limit lists fail explicitly instead of showing incomplete search results. GitHub pagination URLs and redirects are never followed. Requests use a 3-second connection timeout and a 10-second per-request timeout. Large accounts can encounter rate limits or a web server deadline. Retry later or narrow installation access. Search reflects the last load and subsequent operations recheck access.

**Phase 3** must revalidate the owner, absence of an active source, live user grant, installation, repository membership and intended commit before importing anything. Use a repository-scoped installation token only after these checks. A cached selection is not a permanent grant.

## Manual verification

1. Start CodeAtlas with its usual database, cache and frontend. Sign in and create a project without a source. With configuration omitted, check that GitHub is disabled and existing source options still work.
2. Configure the app, reload and choose Connect source → Connect GitHub repository → Authorize with GitHub. Cancel once and check the localized cancellation message. Start again and approve.
3. Before installing, verify the empty list. Open Install GitHub App in the new tab, choose an account and selected test repositories, then return and choose Authorize again. Organization approval may be required.
4. Verify the login and account names. A sole installation and a sole accessible repository are selected automatically. With multiple repositories, type a mixed-case name or owner/name and choose an inline result with a click or the arrow keys and Enter. Try a nonexistent name. Change the repository or switch accounts and verify the old branch clears.
5. Choose a repository and check its visibility and default branch. Switch repositories and check that the branch resets. Try an empty repository and a branch containing a slash. Confirm and compare the short SHA with the latest GitHub commit. Reload and reopen the picker before expiry. Confirm the project remains disconnected without revisions or scans.
6. Cancel and confirm a new authorization is required. Repeat and let the ten-minute window expire. Try revoking access or deleting a test branch between listing and confirmation. Check the recovery messages in both languages and themes. Another CodeAtlas account must not see the project or its grant.
7. Run `php artisan test --filter=GitHub` against the project test database and `npm run test:github`. The tests use generated keys and fake HTTP responses. They do not validate your real GitHub credentials.

## Official GitHub references

- [Registering a GitHub App](https://docs.github.com/en/apps/creating-github-apps/registering-a-github-app/registering-a-github-app)
- [User authorization and PKCE](https://docs.github.com/en/apps/creating-github-apps/authenticating-with-a-github-app/generating-a-user-access-token-for-a-github-app)
- [App JWTs](https://docs.github.com/en/apps/creating-github-apps/authenticating-with-a-github-app/generating-a-json-web-token-jwt-for-a-github-app)
- [User installations](https://docs.github.com/en/rest/apps/installations#list-app-installations-accessible-to-the-user-access-token)
- [Repositories accessible to a user token](https://docs.github.com/en/rest/apps/installations#list-repositories-accessible-to-the-user-access-token)
- [Branch listing and resolution](https://docs.github.com/en/rest/branches/branches)
- [Acting on behalf of a user](https://docs.github.com/en/apps/creating-github-apps/authenticating-with-a-github-app/authenticating-with-a-github-app-on-behalf-of-a-user)
- [Installation tokens](https://docs.github.com/en/rest/apps/apps#create-an-installation-access-token-for-an-app)
