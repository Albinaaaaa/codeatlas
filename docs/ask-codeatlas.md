# Ask CodeAtlas backend

Ask CodeAtlas stores one private question per request and runs inference in the `ask` Horizon queue. Questions, answers, and selected source fragments are encrypted in the database. The API returns only relative source paths, line ranges, retrieval metadata, and actual metrics; it never returns the internal prompt.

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

`OllamaInference::ask` takes the shared `codeatlas:ollama-inference` cache lock before contacting Ollama. Research runs and the existing CLI command call the same service, so they cannot generate in parallel with Ask CodeAtlas. Context preparation occurs before the lock, and lock wait is removed from measured wall time. Research can wait up to the Ollama timeout plus a safety margin for an active Ask generation; the Ask queue waits 15 seconds per attempt by default (`OLLAMA_INTERACTIVE_LOCK_WAIT_SECONDS`) and retries contention at most eight times. The lock expires after the configured Ollama timeout plus a safety margin. `OLLAMA_LOCK_STORE` selects the shared cache store and defaults to `CACHE_STORE` (or Redis when unset); all web and queue workers must use the same shared store.

The Ask worker is limited to one Horizon process. It waits for an active inference for a bounded period, retries lock contention a bounded number of times, then records an incomplete state rather than submitting a duplicate generation. Research remains on its existing single-process `research` queue.

## Local operation

1. Apply the new database migration with `php artisan migrate` after checking the intended database.
2. Configure Redis and set `CACHE_STORE=redis` or `OLLAMA_LOCK_STORE=redis` so HTTP, Horizon, and CLI processes share the inference lock.
3. Start or reload Horizon with `php artisan horizon` / `php artisan horizon:terminate`; check it with `php artisan horizon:status`.
4. Ensure the `supervisor-ask` and existing `supervisor-research` supervisors are enabled in the active Horizon environment.

Stale `queued`, `preparing`, or `running` records are marked incomplete when their owner opens history or a detail URL. An interrupted generation is never replayed automatically; check the worker and submit a fresh question to retry it.
