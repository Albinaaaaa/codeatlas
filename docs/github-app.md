# GitHub App authorization

This optional GitHub.com integration lets an existing CodeAtlas project owner check which accounts have installed the app. It does not sign anyone into CodeAtlas, attach a source, read repository files or run scans.

## Register a development app

1. In GitHub, open Settings → Developer settings → GitHub Apps → New GitHub App. For an organization, start from its settings. Use a separate app for each environment.
2. Enter a unique name and your actual homepage URL. For a local server at `http://localhost:8000`, set the callback URL to `http://localhost:8000/github/callback`. Use HTTPS in production. Leave the setup URL empty and disable authorization during installation, device flow and webhooks. Keep user token expiration enabled.
3. In Repository permissions choose **Contents → Read-only** and keep **Metadata → Read-only**. Leave other repository, organization and account permissions unset. Subscribe to no events.
4. Select **Only on this account** for private testing. To support installations on other accounts or organizations select **Any account** if appropriate. Create the app.
5. Copy the numeric App ID and Client ID from General. Use the slug from the app's public URL `https://github.com/apps/<slug>`. Generate a client secret and save it in your secret manager.
6. Under Private keys select **Generate a private key**. Move the downloaded RSA PEM outside the checkout and web root, or into ignored `storage/app/private/github/`. Limit access to the PHP identity (e.g. directory 0700 and file 0600 on Unix, equivalent ACLs on Windows). For containers mount it read-only and use the path inside the container. Remove extra copies. Revoke compromised keys and secrets in GitHub and replace them.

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
- User and refresh tokens are discarded after discovery. Only display data or a safe error code is cached for ten minutes per project, user and session. A rendered page can outlive this cache. Refresh authorization to see changes. No permanent link or automatic revocation is performed. GitHub users can revoke authorization in Settings → Applications → Authorized GitHub Apps.
- App JWTs use RS256, client ID as issuer, a 60-second clock allowance and expiry nine minutes from signing. Keep server clocks synchronized. The backend can mint a fresh read-only installation token for 1–500 explicit repository IDs, rejects expired or nearly expired tokens and does not cache them. GitHub normally expires these after one hour. This helper is not exposed through HTTP or invoked by discovery.
- In the selection phase, authorize again to obtain a fresh user token, verify membership and repository access via `/user/installations/{installation_id}/repositories` and recheck before requesting a narrowly scoped installation token. The cached list is informational. Never grant access based on a browser ID or stale display data.

## Manual verification

1. Start CodeAtlas with its usual database, cache and frontend. Sign in and create a project without a source. With configuration omitted, check that GitHub is disabled and existing source options still work.
2. Configure the app, reload and choose Connect source → Connect GitHub repository → Authorize with GitHub. Cancel once and check the localized cancellation message. Start again and approve.
3. Before installing, verify the empty list. Open Install GitHub App in the new tab, choose an account and selected test repositories, then return and choose Authorize again. Organization approval may be required.
4. Verify the expected GitHub login and active account names. Confirm the project remains disconnected without revisions or scans. Check both languages and themes.
5. Revisit a consumed callback or wait over ten minutes before approval. Expect a restart notice. Try the project with another CodeAtlas account and verify access is denied. Avoid sharing callback URLs.
6. Run `php artisan test --filter=GitHub` against the project test database. The tests use generated keys and fake HTTP responses. They do not validate your real GitHub credentials.

## Official GitHub references

- [Registering a GitHub App](https://docs.github.com/en/apps/creating-github-apps/registering-a-github-app/registering-a-github-app)
- [User authorization and PKCE](https://docs.github.com/en/apps/creating-github-apps/authenticating-with-a-github-app/generating-a-user-access-token-for-a-github-app)
- [App JWTs](https://docs.github.com/en/apps/creating-github-apps/authenticating-with-a-github-app/generating-a-json-web-token-jwt-for-a-github-app)
- [User installations](https://docs.github.com/en/rest/apps/installations#list-app-installations-accessible-to-the-user-access-token)
- [Installation tokens](https://docs.github.com/en/rest/apps/apps#create-an-installation-access-token-for-an-app)
