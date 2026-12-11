# CodeAtlas

CodeAtlas turns Laravel codebases into living architecture documentation.

It analyzes a Laravel repository and builds structured information about its architecture, including routes, models, database schema, jobs, events, dependencies, and other framework concepts.

The platform will also provide code search, architecture diagrams, and AI-powered questions grounded in verified source-code data.

## Core Idea

CodeAtlas follows a simple principle:

> Code Intelligence First. AI Second.

Static analysis and structured project data are the source of truth.

AI is used only to retrieve, explain, summarize, and reason over verified project information.

## Planned Features

- Laravel repository analysis
- PHP AST analysis
- Laravel routes discovery
- Eloquent models and relationships
- Database schema analysis
- Jobs, events, listeners, policies, and middleware analysis
- Architecture graph
- Database diagram
- Project-wide code search
- Semantic search with pgvector
- Ask Codebase with file and line citations
- GitHub repository integration
- Automatic reindexing through GitHub webhooks

## Tech Stack

### Backend

- PHP 8.4.1+ (CI and Docker use PHP 8.4)
- Laravel 13
- PostgreSQL
- pgvector
- Redis
- Laravel queues
- nikic/PHP-Parser
- Laravel AI SDK

### Frontend

- React 19
- TypeScript
- Inertia 3
- Tailwind CSS 4
- Vite

### AI

- Ollama
- qwen3-embedding

### Quality

- PHPUnit
- PHPStan / Larastan
- Laravel Pint
- ESLint
- Prettier

## Local Development

Local Directory Sources are repositories directly available to the CodeAtlas
runtime. They are intended for development and trusted self-hosted installations,
not as a browser upload mechanism. Enable the feature explicitly and expose one
dedicated host workspace at the fixed container path `/codeatlas/sources`.

```dotenv
CODEATLAS_LOCAL_SOURCE_ENABLED=true
CODEATLAS_LOCAL_SOURCE_ROOT=/codeatlas/sources
```

Set `CODEATLAS_LOCAL_REPOS_PATH` to the host directory that contains repositories:

| Host platform | `.env` example |
| --- | --- |
| Windows | `CODEATLAS_LOCAL_REPOS_PATH=D:/projects` |
| macOS | `CODEATLAS_LOCAL_REPOS_PATH=/Users/example/projects` |
| Linux | `CODEATLAS_LOCAL_REPOS_PATH=/home/example/projects` |

Then start the development stack:

```powershell
docker compose up -d
```

Compose installs the locked PHP dependencies into a shared Docker volume before
building assets and starting the application. Keeping `vendor` inside Docker
avoids slow dependency reads through Windows bind mounts. After changing
`composer.lock`, run `docker compose run --rm dependencies`.

Compose builds the frontend assets before starting the application. The default
stack serves these files without a running Vite server. Rebuild them after frontend
changes with `docker compose run --rm assets`.

For frontend development with hot reload, use `docker compose --profile dev up -d`.
To return to built assets, stop Vite with `docker compose stop vite` and rebuild
with `docker compose run --rm assets`; a successful build removes the Vite hot file.

Repository scans run on the queue so large repositories do not hold an HTTP
request open. Docker Compose starts the `queue` service automatically. Native
self-hosted installations must keep a worker running with
`php artisan queue:work --sleep=1 --tries=1 --timeout=900`.

Compose mounts this workspace read-only into both `app` and `queue`, the
processes that may read repository files. The picker never browses outside this
workspace, and CodeAtlas stores paths relative to it (for example `project-a`)
rather than storing host or container-specific absolute paths. Docker cannot
access host directories that were not explicitly mounted when the container was
created.

Disconnecting a local directory stops new scans. The project retains its source
identity, private revisions, analysis, Ask history and Research references.
Ask can still use a captured revision. A queued scan checks the connection when
it starts, and indexing already bound to a snapshot can finish. Reconnecting
the same directory and scanning unchanged content reuses the revision and its
prepared chunks. New revisions record their original workspace-relative directory.

Do not configure `/`, `C:\`, or `D:\` as the workspace. Expose only the parent
directory containing repositories intended for CodeAtlas. The Docker bind uses
`create_host_path: false`, so the host workspace must already exist, and it is
mounted read-only. CodeAtlas does not use the Docker socket or Docker Engine API.

For a native self-hosted installation, set `CODEATLAS_LOCAL_SOURCE_ROOT` to an
absolute repository workspace that the application and queue worker can read.
Protect that workspace with operating-system or container read-only permissions.
`CODEATLAS_LOCAL_REPOS_PATH` is only used by Docker Compose interpolation.

Set `CODEATLAS_LOCAL_SOURCE_ENABLED=false` when the installation must not expose
local directories, including SaaS deployments. When disabled, the UI does not
offer Local Directory Source and its HTTP endpoints return `404`. If enabled but
the runtime root is missing, unreadable, or not mounted, the project page shows a
configuration state and local source selection is disabled.

Local Directory Source uses one globally mounted workspace. `ProjectPolicy`
isolates CodeAtlas project and source records, but it does not isolate directories
inside that shared filesystem workspace: users allowed to connect a local source
can browse the workspace exposed to the runtime. Use this feature only where the
workspace and users are mutually trusted. Complex per-user filesystem roots are
intentionally outside the MVP; SaaS should disable this source type entirely.

Set `CODEATLAS_DOCKER_APP_URL` if the Docker web application is exposed at a URL
other than `http://localhost:8080`.

## AI-assisted blind evaluation

Research → Blind evaluation → AI Evaluation is an optional, separate grading
workflow. Original manual grades, frozen datasets, saved inference responses,
selected spans, prompt hashes and original experimental metrics are never changed.
The original Results page stays based on manual grades. AI-only and separately
human-verified distributions are shown on the AI page and in its private export;
an AI-assisted human approval does not silently insert an original manual grade.
Original-protocol and recovered-inference grade distributions are separated;
recovery metadata is not sent to the judge.

The judge receives only a blind identifier, question, reference answer, required
facts, original rubric, ground-truth snapshot evidence and generated answer. It
receives no generating model or retrieval metadata. Existing rubric 1.0.0 and its
exact score descriptions are reused; question-specific rubric fields, if present,
are passed unchanged. Uncertain results are flagged for review, not assigned an
invented score. Failed/missing answers are not graded as zero. Optional diagnostic
campaigns grade truncated text separately without making it a successful answer.

Configure `AI_JUDGE_*` in `.env`, independently of `THESIS_*`:

- `AI_JUDGE_PROVIDER=ollama`: set `AI_JUDGE_MODEL` to an already-installed,
  preferably independent model family with structured JSON support and
  `AI_JUDGE_URL=http://ollama:11434` in Docker. No model is downloaded. Model digest
  and Ollama runtime version are recorded; mixing judge versions is rejected.
- `AI_JUDGE_PROVIDER=openai-compatible`: set `AI_JUDGE_URL` to an endpoint such as
  `https://api.openai.com/v1`, `AI_JUDGE_MODEL` to a chosen, preferably pinned model
  version, and `AI_JUDGE_API_KEY` to its credential. The endpoint must implement
  Chat Completions with strict `response_format=json_schema` and
  `max_completion_tokens`; not every compatible server supports these features.
  Keys are never included in prompts, database campaign configuration or exports.

Prefer a family independent of Qwen. Remote Ollama and all OpenAI-compatible
campaigns require explicit per-run consent in the UI or `--allow-external` in the
CLI before content leaves the app. Non-local endpoints require HTTPS and redirects
are disabled. Loopback, Docker's `ollama`/`host.docker.internal` and literal private
network IPs are treated as local Ollama destinations. Status/configuration checks
never contact a judge.

`AI_JUDGE_CONCURRENCY` controls the dedicated Horizon supervisor and distributed
slots. Local judging also shares the inference lock. `AI_JUDGE_REQUESTS_PER_MINUTE`
limits grading submissions; transient connection/408/429/5xx failures retry up to
`AI_JUDGE_MAX_ATTEMPTS` per explicit retry round. Jobs are bounded at 780 seconds,
Horizon at 840 seconds, and Redis `retry_after` must be greater. Oversized inputs
fail explicitly instead of dropping evidence: conservative UTF-8 byte estimates,
template allowance and output reserve must fit `AI_JUDGE_CONTEXT_WINDOW`; local
model metadata must confirm that capacity. Set limits for the selected model.

Usage includes provider-reported tokens across attempts; unknown usage is reported
separately. Optional `AI_JUDGE_INPUT_USD_PER_MILLION` and
`AI_JUDGE_OUTPUT_USD_PER_MILLION` produce estimates, not invoices. Missing usage or
prices are not interpreted as free usage. Judge uncertainty is subjective, never
a calibrated probability.

Deployment and read-only readiness checks (do not start grading):

```sh
docker compose exec -T app php artisan migrate --path=database/migrations/2026_11_21_000001_create_ai_evaluation_tables.php --force
docker compose exec -T app php artisan config:clear
docker compose up -d --no-deps --force-recreate app queue
docker compose exec -T app php artisan research:ai-evaluate 2
```

Only after reviewing configuration, privacy and expected costs, explicitly start
grading. The CLI records the experiment owner as the requesting actor:

```sh
# Choose one after configuration: local, or explicitly consented external.
docker compose exec -T app php artisan research:ai-evaluate 2 --action=start
docker compose exec -T app php artisan research:ai-evaluate 2 --action=start --allow-external
# Replace RUN_ID with the returned campaign ID.
docker compose exec -T app php artisan research:ai-evaluate 2 --action=pause --run=RUN_ID
docker compose exec -T app php artisan research:ai-evaluate 2 --action=resume --run=RUN_ID
docker compose exec -T app php artisan research:ai-evaluate 2 --action=sample --run=RUN_ID --size=24 --seed=42
docker compose exec -T app php artisan research:ai-evaluate 2 --action=export --run=RUN_ID
```

Pause prevents new submissions; in-flight requests may finish. Resume waits for
fresh in-flight work, recovers stale claims and preserves completed grades. Raw
outputs, validated results, versions, prompt hashes, timestamps and append-only
human reviews are stored in separate tables with encrypted content. Repeated start
requests reuse the same campaign configuration and case plan. A frozen sample is
not silently redrawn; finish retries before drawing it.

After grading settles, draw a seeded validation sample. The sampler covers model,
retrieval, category and score levels before balancing joint strata. Coverage is
reported; a small sample may miss strata. Generator identities stay hidden in both
the review page and export. Check references, fact decisions and evidence before
accepting/correcting a grade or marking it uncertain. Original manual grades take
precedence in the human-verified view and remain unchanged. Agreement statistics
include exact score agreement, disagreements, mean absolute error, quadratic
weighted kappa and fact agreement, for all reviewed cases and the validation
sample separately. These are descriptive sample statistics, not population
accuracy or AI/human equivalence. Acceptance is labeled AI-assisted validation,
not an independent blind rating.

## Project Source Architecture

CodeAtlas separates obtaining repository files from analyzing them. The source
types planned for the product are:

- `LocalDirectorySource` — MVP support for development, Docker development, and
  trusted self-hosted installations where repositories are directly readable by
  the CodeAtlas runtime.
- `UploadedDirectorySource` — future MVP browser-based upload of a local project,
  independent of the user's Windows, macOS, or Linux filesystem paths.
- `GitHubRepositorySource` — future MVP GitHub App integration that fetches a
  repository server-side.
- `LocalAgentSource` — optional V2+ continuous/background synchronization for
  local or private repositories.

Only `LocalDirectorySource` is implemented today. The other entries describe
product boundaries, not existing classes or tables.

Future source implementations will prepare the same readable repository
snapshot/revision boundary before scanning. The Scanner should consume that
prepared input and must not branch on `local_directory`, `uploaded_directory`, or
`github_repository`. Snapshot creation and scanning belong to the next vertical
slice and are not implemented yet.

## Architecture

CodeAtlas is built as a modular Laravel monolith.

Main capabilities:

```text
Projects
    ↓
Project Sources
    ↓
Code Intelligence
    ↓
Indexing
    ↓
Retrieval
    ↓
AI
