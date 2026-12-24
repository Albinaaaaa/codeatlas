# Ask CodeAtlas backend

Ask CodeAtlas stores one private question per request and runs inference in the `ask` Horizon queue. Questions, answers, and selected source fragments are encrypted in the database. The authorized detail API returns selected source excerpts with relative paths, line ranges, retrieval metadata and available metrics. The full internal prompt stays on the server.

## Product catalog and generation

`config/ai.php` owns the ordered product catalog and default model. `ProductModelCatalog` supplies the projected metadata to Inertia and validates the stored model ID. The three Ollama model IDs are also the existing request and database values. The selector uses their display names and a localized Ollama description. Existing records and serialized jobs continue to use their original IDs.

The Ollama profiles inherit the effective context window, source budget, output budget, prompt, estimator, sampling and timeouts from the existing `thesis` configuration. This preserves deployment overrides such as `THESIS_CONTEXT_WINDOW_TOKENS`, `THESIS_CONTEXT_TOKEN_BUDGET`, `THESIS_MAX_OUTPUT_TOKENS` and `THESIS_OLLAMA_TIMEOUT`. Native Ollama capabilities are inspected at execution time. The Groq pilot has its own budget, allowlists and transport settings.

`GenerateRepositoryAnswer` uses `BuildContext::buildForProfile()` and resolves the persisted provider through `GenerationProviderResolver`. Each registered `GenerationProvider` accepts a prepared `GenerationRequest` and returns a `GenerationResult` with normalized completion, nullable usage and wall and native duration. A `GenerationException` carries a safe user message and whether transport was attempted. Project and revision selection, immutable snapshot verification, retrieval, answer persistence and idempotency use the same Ask pipeline. Legacy rows with a null provider are read as Ollama, and their original idempotency fingerprint is accepted for a matching local submission.

The resolver registers Ollama and Groq. Thesis commands and experiment runs continue through the existing `OllamaInference` facade. AI Judge keeps its separate grading implementation.

## Product retrieval default

Ask CodeAtlas uses `codeatlas.ask.default_retrieval_method`, which defaults to `keyword`. This product choice is independent of the ordering of `thesis.methods`; the supported methods and their existing order are unchanged. The configured default must be supported: an invalid configuration is rejected rather than silently falling back to Baseline.

The question form starts with **Advanced settings** collapsed. Revision and model selection remain available, and a question can be submitted without opening advanced settings. Expand it to override retrieval with Baseline, Keyword, or Structure-aware. A retrieval validation error automatically opens the section and is shown beside the selector.

API requests that omit `retrieval_method` resolve it to the configured default before validation and idempotency hashing. Explicit supported methods are retained; explicit null, blank, and unsupported values are rejected. Omitting the method and explicitly sending the default with the same idempotency key reuse the same question. Retry submissions retain their original payload; opening saved history does not submit another inference request or change its recorded retrieval method.

## Revision chunk preparation

Ask calls `BuildRevisionChunks::ensurePrepared()` before inference. A readiness marker in `project_revisions.metadata.chunk_preparation` binds the preparation format, project/source/revision identity, snapshot metadata, indexed PHP file manifest, and `PhpCodeChunker::VERSION`. It also records a count and SHA-256 digest of the complete persisted chunk set (including contents, ranges, symbol references, and chunk metadata). A count or the presence of some chunks is never sufficient. A successful preparation with zero chunks is also recorded; retrieval can still reject an empty revision without regenerating it on every question.

Every call acquires a PostgreSQL row lock on the revision inside a transaction **before** checking readiness. Preparation, chunk reconciliation, and publication of the marker commit atomically. Waiting callers recheck the committed marker. Exceptions or a terminated database connection roll back uncommitted rows and release the lock; there is no persistent “building” flag to clear. Inventory and PHP-analysis writes use the same revision lock. An unchanged rescan preserves identical symbols and their chunk foreign keys; changed symbols invalidate readiness. Unrelated revision metadata is preserved.

On reuse, Ask skips the chunker, per-file symbol queries, per-chunk lookup/write reconciliation, and stale-row deletion. It still reads and hashes **every indexed PHP snapshot file**, checks safe private paths and symlinks, and streams the persisted chunks to verify their full digest. This saves parsing/generation and reconciliation queries, not all file or database reads. Question-specific retrieval, context selection, prompts, and local inference run independently for every question; answers and selected context are not cached.

Legacy revisions are prepared lazily on their next Ask request. Missing markers, changed identities or chunker versions, and missing/modified/extra chunks cause a protected rebuild. A missing, unreadable, tampered, or unsafe snapshot fails before inference; retry only after restoring the correct private snapshot. A new revision prepares independently. `php artisan thesis:build-chunks <revisionId>` and Research preparation retain explicit rebuilding and their existing result contracts. After deploying, let active jobs finish and gracefully reload Horizon (`php artisan horizon:terminate`) so workers load the new code; keep its process supervisor running.

## Inference scheduling

`OllamaGenerationProvider::generate()` takes the shared `codeatlas:ollama-inference` cache lock before contacting Ollama. Research and CLI reach the same adapter through `OllamaInference`. AI Judge holds the same lock in its separate path. Product and Research each acquire it once through the adapter, across model inspection and generation. Context preparation occurs before the lock, and lock wait is removed from measured wall time. Research can wait up to the Ollama timeout plus a safety margin for an active Ask generation; the Ask queue waits 15 seconds per attempt by default (`OLLAMA_INTERACTIVE_LOCK_WAIT_SECONDS`) and retries contention at most eight times. The lock expires after the configured Ollama timeout plus a safety margin. `OLLAMA_LOCK_STORE` selects the shared cache store and defaults to `CACHE_STORE` (or Redis when unset); all web and queue workers must use the same shared store.

The Ask worker is limited to one Horizon process. It waits for an active inference for a bounded period, retries lock contention a bounded number of times, then records an incomplete state rather than submitting a duplicate generation. Research remains on its existing single-process `research` queue.

## Local operation

1. For a fresh installation, apply pending database migrations with `php artisan migrate` after checking the intended database.
2. Configure Redis and set `CACHE_STORE=redis` or `OLLAMA_LOCK_STORE=redis` so HTTP, Horizon, and CLI processes share the inference lock.
3. Start or reload Horizon with `php artisan horizon` / `php artisan horizon:terminate`; check it with `php artisan horizon:status`.
4. Ensure the `supervisor-ask` and existing `supervisor-research` supervisors are enabled in the active Horizon environment.

Stale `queued`, `preparing`, or `running` records are marked incomplete when their owner opens history or a detail URL. An interrupted generation is never replayed automatically; check the worker and submit a fresh question to retry it.

## Manual check

1. Run `php artisan thesis:preflight` to verify the expected models are installed at the configured Ollama endpoint.
2. Open Ask AI for a test project with an indexed PHP snapshot. Check that the three Qwen models are ordered by tag and the first is selected. Submit a question using the default Keyword method.
3. Wait for completion and inspect the source citations, usage and latency. Reopen the saved question. Open Ask AI from an older revision and verify that the cited source belongs to that revision.
4. On a development instance, pause Ollama temporarily and submit another question. Confirm the safe unavailable or timeout message, then restore the service.
5. For a CLI compatibility check, use `thesis:context` on the same test revision and compare its prompt hash with a successful `thesis:ask` using the same question, model and method.

## Groq Cloud development pilot

Groq is optional and disabled by default. Ollama and Keyword remain the product defaults. Groq uses the same Ask queue, snapshot verification, revision selection, retrieval, prompt hash and source citations. Research commands, experiments and AI Judge use their existing Ollama paths.

### Configure the pilot

1. In the [Groq Console](https://console.groq.com/keys), verify the organization is on the **Free Plan**, check its [account limits](https://console.groq.com/settings/limits), and review its [data controls](https://console.groq.com/docs/your-data). Create a dedicated platform API key for the pilot. Activation of a paid plan requires a separate operator decision and budget.
2. For an allowlisted pilot, pick a non-confidential test repository and add the project and owner to their respective allowlists. Lists accept comma-separated numeric IDs. To make Groq available to all signed-in project owners for their own projects, set `GROQ_ALLOW_ALL=true` and leave both lists empty. The default is restricted access. Both modes require an enabled provider, a server key, per-question consent and the same shared limits.
3. Apply the additive question migration with `php artisan migrate`. Supply the key in server-side secret configuration. Set `GROQ_ENABLED=true` only on the intended deployment.

   ```dotenv
   GROQ_ENABLED=true
   GROQ_ALLOW_ALL=false
   GROQ_API_KEY=
   GROQ_PILOT_USER_IDS=
   GROQ_PILOT_PROJECT_IDS=
   GROQ_QWEN_PREVIEW_ENABLED=false
   GROQ_CONNECT_TIMEOUT_SECONDS=5
   GROQ_TIMEOUT_SECONDS=60
   GROQ_USER_DAILY_REQUESTS=10
   GROQ_GLOBAL_DAILY_REQUESTS=20
   GROQ_GLOBAL_DAILY_RESERVED_TOKENS=140000
   ```

4. Point the app and all workers at the same Redis cache and lock connection with consistent prefixes. Use a Redis deployment with reliable persistence and no eviction of application quota or lock keys. Rebuild the Laravel config cache and gracefully reload Horizon and any long-running web workers so they read the same configuration.
5. To disable cloud inference, set `GROQ_ENABLED=false`, rebuild the config cache and reload every application and queue process. For immediate infrastructure-level revocation, revoke the pilot API key in Groq Console. Queued questions still need valid authorization, consent and an available original model when the worker processes them.

### Model and budget limits

Documentation checked on **2026-12-21**. The [Groq model catalog](https://console.groq.com/docs/models) lists both GPT-OSS models as production and Qwen 3.8 27B as preview. The [Free Plan limits](https://console.groq.com/docs/rate-limits) list 10 requests/minute, 100 requests/day, 8,000 tokens/minute and 200,000 tokens/day for each approved model. Limits apply to the Groq organization and can differ for the actual account. These figures are reference values and never displayed as live quota. Parameter counts are the approximate totals from the [GPT-OSS model announcement](https://openai.com/index/introducing-gpt-oss/) and [Groq's Qwen model page](https://console.groq.com/docs/model/qwen/qwen3.8-27b).

| Model ID | Parameters | Native context / completion | Pilot status |
| --- | ---: | ---: | --- |
| `openai/gpt-oss-20b` | 21B | 131,072 / 65,536 | Everyday code questions |
| `openai/gpt-oss-120b` | 117B | 131,072 / 65,536 | Cross-file and architecture questions |
| `qwen/qwen3.8-27b` | 27B | 131,072 / 16,384 | Preview; requires `GROQ_QWEN_PREVIEW_ENABLED=true` |

CodeAtlas selects up to 4,096 estimated source tokens. The full input, including the question, source references, system text, frame allowance and a 20% safety margin, must fit 5,500 estimated tokens. It reserves 1,500 tokens for generation, including any reasoning tokens Groq counts toward completion. The cap is 7,000 estimated reserved tokens per request. The estimator uses UTF-8 bytes as a conservative approximation; actual usage is stored separately when Groq reports it. The estimated limits and Free Plan guidance cannot guarantee a zero bill.

### Transport, consent and retries

The adapter posts to the fixed [chat completions endpoint](https://console.groq.com/docs/api-reference#chat-create) with a server-side Bearer key, system and user messages, `max_completion_tokens`, `stream: false` and `tool_choice: none`. GPT-OSS uses `reasoning_effort: low` and `include_reasoning: false`. Qwen uses `reasoning_effort: none`. The adapter reads `choices[0].message.content`, a recognized finish reason, the returned model ID and available usage counters. Empty, truncated and unknown completions stay incomplete. Raw bodies, credentials and reasoning traces are excluded from question results. See [Groq reasoning](https://console.groq.com/docs/reasoning) and [API compatibility](https://console.groq.com/docs/openai).

Each new cloud question requires explicit consent. CodeAtlas stores a server timestamp and policy version and binds the consent to the owner, project, revision, model, retrieval method and question with the request HMAC. The worker revalidates access and consent before transport. It checks the outbound prompt for recognizable private-key markers, token prefixes and suspicious credential literals. This is best-effort and cannot ensure the absence of secrets or other sensitive code. CodeAtlas sends only selected fragments and the question, but transmitted data cannot be recalled from Groq. Review the provider's retention policy and data controls for the organization.

A shared Redis lock allows one Groq generation at a time across workers. Within the lock CodeAtlas reserves a request and estimated tokens before posting. By default it allows 10 requests per owner and 20 across the deployment per UTC day, with 140,000 reserved tokens per UTC day. Reservations stay counted after a timeout or other ambiguous failure. Groq's `429` triggers shared cooldown from bounded `Retry-After`; the job does not retry transport. An HTTP retry of the same CodeAtlas submission uses its existing idempotency key and does not start another generation. To try again after a terminal failure, submit a fresh question with consent. Ollama uses its own existing lock and quota-free local path.

### Manual check for the pilot

1. With Groq disabled, open Ask AI on an indexed test repository and send an Ollama question. Check that Groq is unavailable and the response still includes local citations and usage when available.
2. Enable Groq and reload Ask AI. Check the two GPT-OSS models and the optional preview. With allowlists, verify that Groq is unavailable in a project outside the list. With `GROQ_ALLOW_ALL=true`, verify that two separate owners can each use Groq in their own project with empty allowlists.
3. Pick a GPT-OSS model. Confirm the consent box starts unchecked. Check it, then change the question or model to verify consent resets. Review the policy link, give consent for the final draft, and submit.
4. Confirm the answer shows Groq, the chosen model, reported usage and sources from the selected revision. Repeat from a historical revision. Use a synthetic fixture with fake credential markers to verify that the request is blocked before use of the external provider.
5. Lower the daily request limit in an isolated pilot configuration. Once exhausted, verify that the next request shows the local quota error. Restore the intended limits, disable the pilot and reload the processes.
