# Product retrieval benchmark and Keyword V2

## Running the benchmark

Use an isolated, migrated PostgreSQL database named `codeatlas_test` with pgvector. The command checks the environment and database, creates fixture revisions inside a transaction, rolls back the rows, and removes its temporary snapshot directory. It calls retrieval and context construction directly.

```sh
APP_ENV=testing DB_DATABASE=codeatlas_test php artisan retrieval:benchmark --verify-audit --revision="$(git rev-parse --short HEAD)"
```

Set `DB_HOST` to the isolated database host as appropriate. Use `--subset=diagnostic` or `--subset=evaluation` to run one set. `--verify-audit` requires the diagnostic subset. Add `--json` to include per-question candidate paths, ranges, scores, selection and rejection reasons, estimates, and prompt hashes. The default output contains aggregate results for each subset, language, exact lookup, cross-file, and no-evidence group.

The runner uses the existing `laravel-orders` fixture and the static input in `tests/Fixtures/ProductRetrieval/synthetic.php`. The 18 diagnostic questions and their 40 required ranges come from the audit at `20b27af`. The additional evaluation set was labeled before Keyword V2 implementation. It contains 15 questions, including two without relevant evidence. These are small fixture sets for product iteration. Frozen profiles include the original prompt template and limits for both Ollama and Groq.

Precision@5 is the share of returned top-five chunks overlapping any labeled range; an empty result scores zero. Recall@5 is the share of required ranges fully covered by the union of top-five chunks. MRR uses the first overlapping candidate in the full ranking. Candidate and context coverage use full-range coverage before and after prompt construction. A complete question covers every required range. Questions without evidence are excluded from recall, MRR and coverage denominators and counted separately for no-match handling. Candidate counts outside the labels are useful for spotting distractors; these chunks may still contain incidental supporting detail.

Source and full-window utilization use the estimates from each context profile. Each latency value starts with the median of three warmed calls for its question. The report aggregates those samples as median and nearest-rank p95; the context measurement includes retrieval. Timing depends on the machine and test load. Audit verification compares candidate order, scores and reasons plus prompt hashes and rejection signatures from the original trace. It does not compare timings.

| Original diagnostic method | Precision@5 | Recall@5 | MRR | Candidate coverage | Ollama context | Groq context |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| Baseline | 4.4% | 12.2% | 0.127 | 88.9% | 55.2% | 34.6% |
| Keyword V1 | 20.3% | 49.3% | 0.634 | 69.6% | 66.9% | 61.3% |
| Structure-aware V1 | 20.3% | 49.3% | 0.630 | 53.9% | 51.1% | 45.6% |

The product comparison on the same fixtures produced the following evidence metrics. The additional set has 13 evidence-bearing questions and two no-evidence controls.

| Subset and strategy | Precision@5 | Recall@5 | MRR | Candidate coverage | Ollama context | Groq context |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| Diagnostic V1 | 20.3% | 49.3% | 0.634 | 69.6% | 66.9% | 61.3% |
| Diagnostic V2 | 33.0% | 73.3% | 0.861 | 80.7% | 78.0% | 72.4% |
| Additional V1 | 22.7% | 65.4% | 0.614 | 84.6% | 84.6% | 84.6% |
| Additional V2 | 29.8% | 83.3% | 0.821 | 92.3% | 92.3% | 92.3% |

V2 ranked the required middleware route for O4, found both signup sources for S1, and moved the exact configuration key in S10 from rank 12 to rank 1. O2 and E03 still lost one relevant range within the first five positions while keeping full prompt coverage. S4, S7, S8, S9 and E13 illustrate the remaining structural, file coverage and budget constraints.

## Keyword V2

`ProductKeywordQuery` retains case-folded complete identifiers, namespaces, member references, paths and configuration keys. It also splits CamelCase and punctuation into Unicode terms, removing common question words from the secondary term score. Controlled terminology groups cover Laravel and software concepts in English and Ukrainian. A query can activate four groups at most, with up to eight alternatives per group. Literal terms remain available after expansion.

`ProductKeywordRetrieval` uses the existing revision-scoped chunks. The strongest weights are for a full file path (160), fully qualified symbol (150), class and member (130), literal route (95 or 120 if the request verb matches the declaration), and literal configuration key (100). A short symbol receives 85. A file whose name matches an explicit class in a member lookup receives a smaller weight (12) so related imports and declarations remain findable. Literal term weights are 6 for symbol, 4 for path and 2 for content, using only the strongest field per term and capping their total at 30. Each expanded group contributes at most 3. Chunks consisting only of punctuation or whitespace are skipped. Equal scores use the existing path, line and stable ID ordering. The candidate list is capped at 40.

## Enable and verify in Ask AI

1. Apply the additive migration with `php artisan migrate`. Set `CODEATLAS_ASK_KEYWORD_V2=true` in the application's environment and reload the web and queue processes with the updated Laravel configuration.
2. In an indexed test project open **Ask AI**, select **Keyword** in **Advanced settings**, and verify that the version is 2. Ask for an exact class and method, a configuration key, and try a Ukrainian paraphrase. Check the source paths and line ranges in the answer.
3. Open Ask AI from a historical revision and verify that the cited lines belong to that revision. Repeat with Groq if configured, using a non-confidential test repository and per-question consent.
4. Set `CODEATLAS_ASK_KEYWORD_V2=false` and reload the processes to select V1 for subsequent questions. Already queued questions use their stored version. Historical rows without a version resolve to V1. Idempotency keys retain the existing request fingerprint and replay the original record.

The provider and context profile are chosen separately from retrieval. The `keyword` product method is preserved in the interface and history, and the effective version is available in the question details. Research commands and legacy Structure-aware continue to call the original Keyword implementation. No research configuration, stored experiments, chunk boundaries or token budgets are altered.

Keyword V2 uses an in-memory lexical scan of the selected chunking profile. Structural links such as dispatch and listener traversal and context packing are separate improvements. Search evidence coverage measures the contents available to the prompt. End-to-end answer correctness requires a separate evaluation.

## Product source chunking V2

`php-lines-v1` is the default profile and continues to serve Research. The opt-in `product-source-v2` profile uses the same revision, private snapshot, file inventory, and persisted PHP symbols. PHP uses the existing AST-derived symbol spans and subdivides long spans into smaller chunks while retaining their symbol associations. JavaScript (`.js`, `.jsx`, `.mjs`, `.cjs`), TypeScript (`.ts`, `.tsx`, `.mts`, `.cts`), Blade (`.blade.php`), and SQL (`.sql`) use deterministic line windows. These languages provide searchable source with line citations. Their chunks do not add AST symbols, SQL execution, or cross-language dependency discovery. JSON, YAML, and Markdown are outside the allowlist.

The product profile applies the existing file exclusion policy before reading. It verifies that each selected file stays within the private snapshot and matches the SHA-256 in the inventory. It skips files larger than 1 MiB, invalid UTF-8, binary control bytes, whitespace-only windows, and individual lines longer than 1,400 bytes. Each chunk contains up to 40 actual source lines and 1,400 bytes, including line endings. An omitted line stays absent from the citation range. The chunk ID includes the profile, path, range, file and chunk hashes, and symbol metadata. Existing snapshot upload limits and provider context budgets still apply.

The two profiles share `code_chunks`. Profile-aware uniqueness permits both to use the same file and chunk index. Preparation takes the revision row lock, reconciles only rows for the selected profile, and commits its readiness marker and digest together with its rows. Retrieval and prompt hydration both scope by project, revision, and profile. The first Ask AI request for an eligible revision prepares V2 on demand. Later requests reuse it and verify the indexed file hashes. The extra profile uses more database space and may increase retrieval time on large revisions. It uses the same snapshot and leaves Research prompt rendering and token estimation intact.

1. Run `php artisan migrate`. Deploy the updated code to the web process and all queue workers before enabling V2. Older workers rebuild PHP chunks without a profile predicate.
2. Set `CODEATLAS_ASK_PRODUCT_CHUNKING_V2=true`, run `php artisan config:clear`, and restart the web and queue processes. Set `CODEATLAS_ASK_KEYWORD_V2=true` separately to pair product chunking with Keyword V2.
3. Open **Ask AI** on a completed test revision and check for `product-source-v2` under **Advanced settings**. Ask about a known TypeScript or Blade file using its repository-relative path. Open a cited range in the corresponding commit to verify it. Ask about a distinctive statement near the end of a long PHP method and repeat on a historical revision with a different version of the file.
4. Disable the flag and reload both processes to use `php-lines-v1` on subsequent questions. Every question keeps the profile pinned at submission. Earlier rows without a stored profile resolve to `php-lines-v1`, and an idempotent submission returns its original question.

Compare chunking on the frozen benchmark using the same ranking strategy and context budgets for both profiles. This uses a migrated, isolated test database and requires no provider credentials.

```sh
APP_ENV=testing DB_DATABASE=codeatlas_test php artisan retrieval:benchmark --verify-audit --compare-chunking --json
```

Compare `keyword_v2` with `keyword_v2_product_chunks` in the report. Smaller chunks can improve final prompt coverage while requiring several adjacent chunks to cover a labeled range. Review Recall@5 and final prompt coverage together.

The comparison on the frozen fixtures preserved the original audit signatures. Both rows per subset use Keyword V2 and the same prompt budgets.

| Subset and chunking profile | Precision@5 | Recall@5 | Candidate coverage | Ollama context | Groq context |
| --- | ---: | ---: | ---: | ---: | ---: |
| Diagnostic `php-lines-v1` | 33.0% | 73.3% | 80.7% | 78.0% | 72.4% |
| Diagnostic `product-source-v2` | 37.8% | 79.8% | 91.9% | 91.9% | 91.9% |
| Additional `php-lines-v1` | 29.8% | 83.3% | 92.3% | 92.3% | 92.3% |
| Additional `product-source-v2` | 28.4% | 85.9% | 100% | 100% | 100% |

The product chunks restored checkout source in S7 and E13, SQL evidence in S12, and the required PHP ranges in S8 and S9. Precision@5 dropped on the additional set, even though more labeled ranges reached the prompt. These numbers describe this fixture benchmark.

## Smart Retrieval v1

Set `CODEATLAS_ASK_SMART_RETRIEVAL=true` after applying migrations and updating the application and workers. It adds **Smart Retrieval** to Ask AI under **Advanced settings**. The default stays Keyword. Keyword, Smart Retrieval, source chunking, context budgets, and provider selection are independent. For example, `keyword` version 2 can run on `php-lines-v1`. Existing saved and queued questions keep their recorded method, version and chunking profile. Disabling the Smart flag hides the option and blocks new Smart submissions. A queued or idempotently replayed Smart question retains its method.

The deterministic analyzer reads normalized English or Ukrainian terms, class and path expressions, workflow intent and operation scope. Smart Retrieval uses the selected revision's indexed models, route targets, model relationships and symbol edges. A business workflow with a named entity needs a matching route and action. Workflow scoring uses those anchors and follows verified dispatch edges to a job or event, then indexed handlers. Evidence of a model write can come from the matched action or from a direct model reference in an eligible persistence question. The strategy checks explicit sorting separately. Comments and quoted text cannot establish a sorting call or persistence action. Exact lookups reuse Keyword V2's exact anchors.

The original context builder packs ranked evidence within the existing provider budget. Smart Retrieval checks the selected chunks against the requested categories before transmission. If evidence is absent, ambiguous or partial, the question completes with a localized evidence result and any available source for inspection. Local and cloud inference are both withheld in these states. Suggested alternatives come from indexed routes with a resolved action and a model write. Topics in the question are never silently replaced. Only a short evidence summary is stored, encrypted at rest. The existing owner-only question detail endpoint exposes it. Per-candidate traces remain in the synthetic benchmark.

Use a migrated isolated PostgreSQL database named `codeatlas_test` with pgvector. Run these commands inside the Linux validation environment.

```sh
APP_ENV=testing DB_DATABASE=codeatlas_test php artisan retrieval:benchmark --verify-audit
APP_ENV=testing DB_DATABASE=codeatlas_test php artisan retrieval:benchmark --workflow --json
```

Workflow v1 has 10 development and 30 held-out cases across independent commerce and application fixtures. Both methods use `php-lines-v1` in this comparison. The report records the fixture and algorithm hashes, Precision@5, Recall@5, MRR, candidate coverage, packed context coverage, outbound coverage, complete workflows, false positives, clarifications, sorting distractors, query counts and timings. Withheld answers count as zero outbound coverage on answerable questions. An empty answer on a question requiring clarification contributes to the separate clarification metric. Sorting distractors are defined by the fixture's record-sorting controller and media migration. Timing includes retrieval in context construction, and database query counts are measured over one warmed context build. The command sends no requests to models.

### Measured workflow-v1 results

The tested Ollama and Groq budgets gave the same evidence coverage on these fixtures. The held-out split has 26 answerable questions. The other four cover three absent features and one ambiguous request.

| Split | Method | Precision@5 | Recall@5 | MRR | Candidate coverage | Outbound coverage | Complete answerable cases |
| --- | --- | ---: | ---: | ---: | ---: | ---: | ---: |
| Development | Keyword V2 | 12.0% | 28.1% | .260 | 50.0% | 50.0% | 4/8 |
| Development | Smart v1 | 78.0% | 100% | 1.000 | 100% | 100% | 8/8 |
| Held-out | Keyword V2 | 23.1% | 61.5% | .510 | 78.8% | 78.8% | 20/26 |
| Held-out | Smart v1 | 54.3% | 100% | .974 | 100% | 100% | 26/26 |

Held-out Recall@5 moved from 52.4% to 100% on natural-language cases and from 40.0% to 100% on cross-file cases. Both methods scored 100% on the five exact lookups. Complete cross-file coverage rose from 8/10 to 10/10. Smart produced the expected clarification for both ambiguous cases across the two splits. In the grant-order development case, Keyword V2 would send sorting code and Smart withheld inference. Both methods produced empty contexts for the three absent features in the held-out split. Sorting distractors reached 44.8% of eligible held-out prompts with Keyword V2 and 0% with Smart.

Held-out median and p95 retrieval times were 12.9 and 25.0 ms for Keyword V2 and 16.0 and 33.0 ms for Smart. Groq context build times were 18.4 and 30.4 ms and 21.3 and 43.0 ms, respectively. Mean queries per context build rose from 6.47 to 8.63. Timings reflect one isolated Docker run and can vary. These two fixture repositories are small, and the evaluation split was inspected during verification. The results measure retrieval coverage, not answer quality or generalization to unseen repositories.

For a local smoke test, use one indexed commerce repository and one indexed grant repository. Ask `Tell the flow of processing order` in each. The commerce project should cite its order route and action. In the grant project, inspect the evidence result and any suggested process before asking `Як обробляються заявки на грант?`. Ask how records are sorted and confirm a real ordering call is cited. Repeat on a historical revision from its own Ask AI page.

Current boundaries include literal Laravel routes, directly recognizable model writes and statically resolved async relationships. Dynamic routing, injected services and interface bindings, Form Request rule resolution, indirect calls, chains of jobs and cross-language relationships need additional indexed edges. A route chunk may contain adjacent declarations. Expansion uses only the matching route's indexed action. Repository-specific naming gaps can still produce incomplete evidence. Small fixture scores measure source coverage and should be supplemented by manual evaluation on diverse repositories.
