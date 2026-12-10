<?php

namespace Tests\Feature\RepositoryAnalysis;

use App\LaravelAnalysis\LaravelMigrationAnalyzer;
use App\Models\AnalysisIssue;
use App\Models\CodeFile;
use App\Models\ProjectRevision;
use App\Models\User;
use App\PhpAnalysis\PhpFileAnalyzer;
use App\PhpAnalysis\PhpFileInput;
use App\PhpAnalysis\PhpRevisionAnalyzer;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\RefreshDatabase;
use Tests\TestCase;

class LaravelMigrationAnalyzerTest extends TestCase
{
    use RefreshDatabase;

    public function test_migration_schema_is_read_from_fixture_without_executing_it(): void
    {
        $user = User::factory()->create();
        $project = $user->projects()->create(['name' => 'Migrations', 'slug' => 'migration-fixture']);
        $source = $project->sources()->create(['type' => 'local', 'name' => 'Fixtures']);
        $revision = new ProjectRevision(['identifier' => 'fixture']);
        $revision->project()->associate($project);
        $source->revisions()->save($revision);
        $path = 'database/migrations/2026_01_01_000000_create_orders.php';
        $contents = file_get_contents(base_path('tests/Fixtures/LaravelMigrations/'.$path));
        CodeFile::forceCreate(['project_id' => $project->id, 'project_revision_id' => $revision->id, 'path' => $path, 'language' => 'PHP', 'content_hash' => hash('sha256', $contents), 'size_bytes' => strlen($contents), 'line_count' => substr_count($contents, "\n")]);

        $result = app(PhpRevisionAnalyzer::class)->analyze($revision, base_path('tests/Fixtures/LaravelMigrations'));

        $table = DB::table('database_tables')->where('project_revision_id', $revision->id)->where('name', 'orders')->first();
        $this->assertNotNull($table);
        $this->assertSame(5, DB::table('database_columns')->where('database_table_id', $table->id)->count());
        $this->assertSame(4, DB::table('database_indexes')->where('database_table_id', $table->id)->count());
        foreach (['orders_primary_id' => 12, 'orders_unique_number' => 13] as $name => $line) {
            $index = DB::table('database_indexes')->where('database_table_id', $table->id)->where('name', $name)->sole();
            $metadata = json_decode($index->metadata, true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame($path, $metadata['source_path']);
            $this->assertSame($line, $metadata['start_line']);
            $this->assertSame($line, $metadata['end_line']);
        }
        $foreignKey = DB::table('database_foreign_keys')->where('database_table_id', $table->id)->first();
        $this->assertSame('tenants', $foreignKey->referenced_table_name);
        $this->assertSame(2, DB::table('database_foreign_key_columns')->where('database_foreign_key_id', $foreignKey->id)->count());
        $this->assertSame(1, $result->databaseTablesPersisted);
        $this->assertSame($path, json_decode($table->metadata, true)['source_path']);
    }

    public function test_only_direct_forward_operations_are_persisted_once(): void
    {
        $revision = $this->regressionRevision();
        $analyzer = app(PhpRevisionAnalyzer::class);
        $first = $analyzer->analyze($revision, base_path('tests/Fixtures/LaravelMigrationRegression'));
        $second = $analyzer->analyze($revision, base_path('tests/Fixtures/LaravelMigrationRegression'));

        $this->assertEquals($first, $second);
        $this->assertSame(['entries'], DB::table('database_tables')->pluck('name')->all());
        $this->assertDatabaseCount('database_columns', 10);
        $this->assertDatabaseCount('database_indexes', 2);
        $this->assertDatabaseMissing('database_columns', ['name' => 'rollback_only']);
        $this->assertDatabaseHas('database_columns', ['name' => 'title', 'is_nullable' => true]);
        $this->assertSame(4, $second->migrationIssuesPersisted);
        $this->assertSame(4, DB::table('analysis_issues')->where('category', 'laravel_migration')->count());
    }

    public function test_constrained_uses_laravel_names_and_explicit_arguments_without_guessing_dynamic_values(): void
    {
        $revision = $this->regressionRevision();
        app(PhpRevisionAnalyzer::class)->analyze($revision, base_path('tests/Fixtures/LaravelMigrationRegression'));

        $this->assertSame([
            'entries_grid_id_foreign' => 'grids',
            'entries_category_id_foreign' => 'categories',
            'entries_person_id_foreign' => 'people',
            'entries_owner_id_foreign' => 'accounts',
            'entries_editor_id_foreign' => 'users',
            'entry_account_fk' => 'accounts',
        ], DB::table('database_foreign_keys')->orderBy('id')->pluck('referenced_table_name', 'name')->all());
        $key = DB::table('database_foreign_keys')->where('name', 'entry_account_fk')->sole();
        $this->assertDatabaseHas('database_foreign_key_columns', [
            'database_foreign_key_id' => $key->id,
            'referenced_column_name' => 'key',
        ]);
        $this->assertDatabaseMissing('database_foreign_keys', ['referenced_table_name' => 'grs']);
    }

    #[DataProvider('timestampArguments')]
    public function test_timestamps_expands_only_resolved_forward_calls(string $arguments, ?int $precision, bool $supported): void
    {
        $revision = $this->regressionRevision();
        $file = $revision->codeFiles()->sole();
        $source = str_replace('ARGUMENTS', $arguments, <<<'PHP'
<?php
use Illuminate\Support\Facades\Schema;
return new class extends \Illuminate\Database\Migrations\Migration {
    public function up() {
        Schema::create('entries', function ($blueprint) {
            $other->timestamps();
            $blueprint->timestamps(
                ARGUMENTS
            );
        });
    }
    public function down() {
        Schema::table('entries', function ($blueprint) { $blueprint->timestamps(); });
    }
};
PHP);
        $analysis = app(PhpFileAnalyzer::class)->analyze(new PhpFileInput($file->id, $file->path, $source));
        $result = app(LaravelMigrationAnalyzer::class)->persist($revision, [$analysis], null);
        $columns = DB::table('database_columns')->orderBy('ordinal_position')->get();
        $this->assertSame($supported ? 1 : 2, $result['issues']);
        $this->assertSame($supported ? ['created_at', 'updated_at'] : [], $columns->pluck('name')->all());
        $this->assertDatabaseCount('database_indexes', 0);
        $this->assertDatabaseCount('database_foreign_keys', 0);
        foreach ($columns as $column) {
            $this->assertSame('timestamp', $column->data_type);
            $this->assertSame('timestamp', $column->native_type);
            $this->assertTrue($column->is_nullable);
            $this->assertNull($column->default_value);
            $metadata = json_decode($column->metadata, true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame($file->path, $metadata['source_path']);
            $this->assertSame([7, 9], [$metadata['start_line'], $metadata['end_line']]);
            $this->assertSame($precision, $metadata['precision'] ?? null);
        }
    }

    public static function timestampArguments(): array
    {
        return [
            'omitted' => ['', null, true],
            'positional' => ['3', 3, true],
            'named' => ['precision: 6', 6, true],
            'default precision' => ['precision: null', null, true],
            'dynamic' => ['$precision', null, false],
            'unknown parameter' => ['other: 4', null, false],
        ];
    }

    private function regressionRevision(): ProjectRevision
    {
        $project = User::factory()->create()->projects()->create(['name' => 'Migration regression', 'slug' => 'migration-regression']);
        $source = $project->sources()->create(['type' => 'local', 'name' => 'Fixtures']);
        $revision = new ProjectRevision(['identifier' => 'fixture']);
        $revision->project()->associate($project);
        $source->revisions()->save($revision);
        $path = 'database/migrations/2026_01_01_000000_create_entries.php';
        $contents = file_get_contents(base_path('tests/Fixtures/LaravelMigrationRegression/'.$path));
        CodeFile::forceCreate(['project_id' => $project->id, 'project_revision_id' => $revision->id, 'path' => $path, 'language' => 'PHP', 'content_hash' => hash('sha256', $contents), 'size_bytes' => strlen($contents), 'line_count' => substr_count($contents, "\n")]);

        return $revision;
    }

    public function test_dynamic_migration_constructs_create_diagnostics(): void
    {
        $user = User::factory()->create();
        $project = $user->projects()->create(['name' => 'Dynamic migrations', 'slug' => 'dynamic-migration-fixture']);
        $source = $project->sources()->create(['type' => 'local', 'name' => 'Fixtures']);
        $revision = new ProjectRevision(['identifier' => 'fixture']);
        $revision->project()->associate($project);
        $source->revisions()->save($revision);
        $contents = file_get_contents(base_path('tests/Fixtures/LaravelDynamicMigration/database/migrations/dynamic.php'));
        CodeFile::forceCreate(['project_id' => $project->id, 'project_revision_id' => $revision->id, 'path' => 'database/migrations/dynamic.php', 'language' => 'PHP', 'content_hash' => hash('sha256', $contents), 'size_bytes' => strlen($contents), 'line_count' => 1]);
        $unrelated = AnalysisIssue::forceCreate([
            'project_id' => $project->id, 'project_revision_id' => $revision->id,
            'severity' => 'info', 'category' => 'repository_scan', 'code' => 'scan.preserved', 'title' => 'Preserve scan diagnostic',
        ]);
        $otherRevision = new ProjectRevision(['identifier' => 'other']);
        $otherRevision->project()->associate($project);
        $source->revisions()->save($otherRevision);
        $otherIssue = AnalysisIssue::forceCreate([
            'project_id' => $project->id, 'project_revision_id' => $otherRevision->id,
            'severity' => 'info', 'category' => 'laravel_migration', 'code' => 'laravel_migration.unsupported', 'title' => 'Other revision',
        ]);
        $analyzer = app(PhpRevisionAnalyzer::class);
        $first = $analyzer->analyze($revision, base_path('tests/Fixtures/LaravelDynamicMigration'));
        $second = $analyzer->analyze($revision, base_path('tests/Fixtures/LaravelDynamicMigration'));
        $this->assertEquals($first, $second);
        $this->assertSame(1, $second->migrationIssuesPersisted);
        $this->assertSame(1, $second->issuesPersisted);
        $this->assertSame(1, DB::table('analysis_issues')->where('project_revision_id', $revision->id)->where('category', 'laravel_migration')->count());
        $this->assertDatabaseHas('analysis_issues', ['id' => $unrelated->id, 'category' => 'repository_scan']);
        $this->assertDatabaseHas('analysis_issues', ['id' => $otherIssue->id, 'project_revision_id' => $otherRevision->id]);
        $this->assertDatabaseHas('analysis_issues', ['project_revision_id' => $revision->id, 'category' => 'laravel_migration', 'code' => 'laravel_migration.unsupported']);
        $this->assertDatabaseCount('database_tables', 0);
    }

    public function test_foreign_key_with_an_unsupported_local_column_is_reported_without_partial_persistence(): void
    {
        $revision = $this->regressionRevision();
        $file = $revision->codeFiles()->sole();
        $source = <<<'PHP'
<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        Schema::create('entries', function (Blueprint $table): void {
            $table->id();
            $table->json('owner_id');
            $table->foreign('owner_id')->references('id')->on('users');
        });
    }
};
PHP;
        $analysis = app(PhpFileAnalyzer::class)->analyze(new PhpFileInput($file->id, $file->path, $source));

        $result = app(LaravelMigrationAnalyzer::class)->persist($revision, [$analysis], null);

        $this->assertSame(2, $result['issues']);
        $this->assertSame(0, $result['foreign_keys']);
        $this->assertDatabaseCount('database_columns', 1);
        $this->assertDatabaseCount('database_foreign_keys', 0);
        $this->assertDatabaseCount('database_foreign_key_columns', 0);
    }
}
