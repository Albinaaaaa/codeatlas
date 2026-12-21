# Ask CodeAtlas backend

Ask CodeAtlas stores one private question per request and runs inference in the `ask` Horizon queue. Questions, answers, and selected source fragments are encrypted in the database. The authorized detail API returns selected source excerpts with relative paths, line ranges, retrieval metadata and available metrics. The full internal prompt stays on the server.

## Product catalog and generation

`config/ai.php` owns the ordered product catalog and default model. `ProductModelCatalog` supplies the projected metadata to Inertia and validates the stored model ID. The three Ollama model IDs are also the existing request and database values. The selector uses their display names and a localized Ollama description. Existing records and serialized jobs continue to use their original IDs.

The initial profiles inherit the effective context window, source budget, output budget, prompt, estimator, sampling and timeouts from the existing `thesis` configuration. This preserves deployment overrides such as `THESIS_CONTEXT_WINDOW_TOKENS`, `THESIS_CONTEXT_TOKEN_BUDGET`, `THESIS_MAX_OUTPUT_TOKENS` and `THESIS_OLLAMA_TIMEOUT`. There are no new required variables. Model eligibility comes exclusively from the product catalog. The limits shown by the catalog are configured budgets. Native context and completion capabilities come from Ollama inspection at execution time.

`GenerateRepositoryAnswer` uses `BuildContext::buildForProfile()` and resolves the catalog provider through `GenerationProviderResolver`. Each registered `GenerationProvider` accepts a prepared `GenerationRequest` and returns a `GenerationResult` with normalized completion, nullable usage and wall and native duration. A `GenerationException` carries a safe user message and whether a request was submitted. Project and revision selection, immutable snapshot verification, retrieval, answer persistence and idempotency stay in the existing Ask pipeline.

To support another provider, add a tested adapter and an explicit resolver registration. Validate its endpoint and capabilities on the server. Define the product budgets and sampling mapping before adding a catalog entry. This phase registers Ollama only. Thesis commands and experiment runs continue through the existing `OllamaInference` facade. AI Judge keeps its separate grading implementation.

## Product retrieval default

Ask CodeAtlas uses `codeatlas.ask.default_retrieval_method`, which defaults to `keyword`. This product choice is independent of the ordering of `thesis.methods`; the supported methods and their existing order are unchanged. The configured default must be supported: an invalid configuration is rejected rather than silently falling back to Baseline.

The question form starts with **Advanced settings** collapsed. Revision and model selection remain available, and a question can be submitted without opening advanced settings. Expand it to override retrieval with Baseline, Keyword, or Structure-aware. A retrieval validation error automatically opens the section and is shown beside the selector.

API requests that omit `retrieval_method` resolve it to the configured default before validation and idempotency hashing. Explicit supported methods are retained; explicit null, blank, and unsupported values are rejected. Omitting the method and explicitly sending the default with the same idempotency key reuse the same question. Retry submissions retain their original payload; opening saved history does not submit another inference request or change its recorded retrieval method.

## Revision chunk preparation

Ask calls `BuildRevisionChunks::ensurePrepared()` before inference. A readiness marker in `project_revisions.metadata.chunk_preparation` binds the preparation format, project/source/revision identity, snapshot metadata, indexed PHP file manifest, and `PhpCodeChunker::VERSION`. It also records a count and SHA-256 digest of the complete persisted chunk set (including contents, ranges, symbol references, and chunk metadata). A count or the presence of some chunks is never sufficient. A successful preparation with zero chunks is also recorded; retrieval can still reject an empty revision without regenerating it on every question.

Every call acquires a PostgreSQL row lock on the revision inside a transaction **before** checking readiness. Preparation, chunk reconciliation, and publication of the marker commit atomically. Waiting callers recheck the committed marker. Exceptions or a terminated database connection roll back uncommitted rows and release the lock; there is no persistent “building” flag to clear. Inventory and PHP-analysis writes use the same revision lock. An unchanged rescan preserves identical symbols and their chunk foreign keys; changed symbols invalidate readiness. Unrelated revision metadata is preserved.

On reuse, Ask skips the chunker, per-file symbol queries, per-chunk lookup/write reconciliation, and stale-row deletion. It still reads and hashes **every indexed PHP snapshot file**, checks safe private paths and symlinks, and streams the persisted chunks to verify their full digest. This saves parsing/generation and reconciliation queries, not all file or database reads. Question-specific retrieval, context selection, prompts, and local inference run independently for every question; answers and selected context are not cached.

Legacy revisions are prepared lazily on their next Ask request. Missing markers, changed identities or chunker versions, and missing/modified/extra chunks cause a protected rebuild. A missing, unreadable, tampered, or unsafe snapshot fails before inference; retry only after restoring the correct private snapshot. A new revision prepares independently. `php artisan thesis:build-chunks <revisionId>` and Research preparation retain explicit rebuilding and their existing result contracts. No migration or historical backfill is required. After deploying, let active jobs finish and gracefully reload Horizon (`php artisan horizon:terminate`) so workers load the new code; keep its process supervisor running.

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
