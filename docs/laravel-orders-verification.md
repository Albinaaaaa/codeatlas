# Laravel orders workflow verification

## Source oracle recorded before the first product scan

Fixture: `tests/Fixtures/Repositories/laravel-orders`. These expectations were read directly from the six source files before scanning. The fixture is static input: do not boot it, install dependencies, or execute its migrations.

| Fact | Independently expected value | Relative source and exact lines |
| --- | --- | --- |
| Route | GET `/orders`, name `orders.index`, middleware `auth` | `routes/web.php:6-8` (handler 6, middleware 7, name 8) |
| Handler | `App\Http\Controllers\OrderController::index`; eager-loads `user` when listing orders | `app/Http/Controllers/OrderController.php:11-14` (query 13) |
| Order table | Explicit `orders` | `app/Models/Order.php:10` |
| Order relation | `user(): BelongsTo`, target `App\Models\User`, foreign key `user_id` | `app/Models/Order.php:14-17` (declaration 14, call 16) |
| User table | Explicit `users` | `app/Models/User.php:10` |
| User relation | `orders(): HasMany`, target `App\Models\Order`, foreign key `user_id` | `app/Models/User.php:16-19` (declaration 16, call 18) |
| Users table | `id`, `name`, unique `email`, `password`, `created_at`, `updated_at` | `database/migrations/2026_01_01_000000_create_users_table.php:11-17` |
| Orders table | `id`, unsigned bigint `user_id`, string `status` with literal default `pending`, `created_at`, `updated_at` | `database/migrations/2026_01_01_000001_create_orders_table.php:11-17` (user_id 13, default 14) |
| Foreign key | `orders.user_id` references `users.id` | `database/migrations/2026_01_01_000001_create_orders_table.php:16` |

Expected semantic totals: one named GET route, two Eloquent models, two inverse model relations, two tables, eleven columns, one user foreign key. Expected controller/model declarations: `OrderController:9-15`, `Order:8-18`, `User:8-20`. Conventional literal constructs are used; no unsupported dynamic definition is intentional.

## Planned product questions

Use installed `qwen2.5-coder:1.5b` and the default Keyword method, leaving Advanced settings collapsed. Submit each question once, with no quality-driven regeneration:

1. Which route lists orders, which controller method handles it, and which middleware protects it?
2. Which table does Order use, and how is an order linked to a user in the model and migration?

For an unchanged rescan, compare semantic routes/models/schema independently of generated fact IDs. Symbol identities, chunk rows, preparation marker, revision identity, and saved-answer provenance should remain stable.

## Observations

### Automated code-path verification (no live inference)

`tests/Feature/Projects/RepositoryScanTest.php::test_connected_laravel_orders_workflow_and_unchanged_rescan_preserve_facts_chunks_and_saved_answer` runs the real scanner/analyzers against a temporary copy of this fixture in the isolated test database. It independently asserts the route, controller, middleware, both model/table mappings, both relations, migration table/column/default/foreign-key facts, and four known analyzer diagnostics. Replaceable Laravel facts are compared by semantic values, not row IDs.

The fixture contains eleven declared migration columns, but the current migration analyzer persists seven: `timestamps()` remains unsupported, so the four `created_at`/`updated_at` columns are reported as two migration diagnostics and are absent from the analyzed schema. The generic PHP symbol analyzer also reports each anonymous migration class as unsupported; the dedicated migration analyzer still analyzes the migration bodies. These are known capability limits, not scan failures. The supported `unsignedBigInteger('user_id')` column and its foreign key are now analyzed without error.

The integration test performs one Ask request with fake Ollama HTTP responses. It verifies Keyword default selection, completed persistence, route evidence from `routes/web.php` whose range includes lines 6–8, revision identity in the citation, source-context/citation correspondence, and reopening the saved answer without changing its stored attributes. It asserts exactly one fake generation request. The fake answer is test plumbing and says nothing about model answer quality.

It then scans the unchanged source again and verifies the same revision, `revision_created=false`, semantically identical Laravel facts, identical PHP symbol and chunk rows, unchanged preparation metadata, reusable readiness, identical built context, and unchanged saved answer/evidence. This is automated coverage; no browser was used in this continuation.

Targeted verification passed: `docker compose exec -T app php artisan test tests/Feature/RepositoryAnalysis/LaravelMigrationAnalyzerTest.php tests/Feature/Projects/RepositoryScanTest.php tests/Feature/AskCodeAtlas/RepositoryQuestionTest.php --no-ansi` — 56 tests, 482 assertions, 54.69 seconds.

The concurrency regression test initially exceeded its 10-second lock-observation window because a separate PHP process took 12.33 seconds to bootstrap Laravel in this Windows bind-mounted checkout. The test now allows 25 seconds to observe lock contention and 35 seconds for the child process; no Composer/CI timeout was changed. The isolated test passed afterward: 1 test, 12 assertions, 44.04 seconds.

Final `composer ci:check` passed when run in the existing PHP+Node container with the Compose database host supplied only to that process: ESLint, Prettier, TypeScript, Pint (267 files), PHPStan (153 files), and all 361 backend tests / 4,936 assertions passed. PHPUnit took 578.48 seconds; the whole pipeline took 788.90 seconds. An earlier attempted CI invocation in the assets container used its default `127.0.0.1` DB host and produced connection-refused errors; the test database guard prevented reaching any other database. The successful rerun used `DB_HOST=postgres` and the `codeatlas_test` guard passed.

The product demo created before this continuation is project **30**, revision **5**, named `E2E Laravel Orders 2026-12-10 - Chunk Reuse`; it was not recreated or changed here. Earlier UI inspection recorded one GET route, two models, two tables, and completed scan stages. Actual Ask answers, answer citations from a real model, post-fix UI rescan, and UI history reopening have not been verified here and must be checked manually. Do not infer real model quality from the fake automated answer.

### Analyzer defects fixed

- `unsignedBigInteger()` was missing from the migration analyzer's supported Blueprint column types. The missing column left the foreign-key insert with a null local column ID and failed the scan. It is now treated as `bigint`; incomplete foreign-key columns are diagnosed before any partial foreign-key rows are inserted.
- Synthetic AST calls used to persist implicit indexes discarded source attributes, giving those indexes no source line range. The original call attributes are now preserved, with regression assertions for primary and unique index lines.
