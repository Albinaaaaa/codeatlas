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

V2 still searches the existing PHP chunks with an in-memory lexical scan. Non-PHP chunks, structural links such as dispatch/listener traversal, and context packing are separate improvements. Search evidence coverage measures the contents available to the prompt. End-to-end answer correctness requires a separate evaluation.
