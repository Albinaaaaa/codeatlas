<?php

namespace Tests\Feature\RepositoryAnalysis;

use App\CodeChunking\BuildRevisionChunks;
use App\CodeChunking\ChunkingProfile;
use App\Models\CodeChunk;
use App\Models\ProjectRevision;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\Concerns\ResearchFixture;
use Tests\TestCase;

class ChunkPreparationConcurrencyTest extends TestCase
{
    use ResearchFixture;

    #[DataProvider('profiles')]
    public function test_waiting_process_rechecks_committed_readiness_and_does_not_rebuild(ChunkingProfile $profile): void
    {
        // This test needs committed fixtures visible to another process. Clean up only their owner below.
        $this->artisan('migrate')->assertSuccessful();
        $this->fakeResearchStorage();
        $fixture = $this->researchFixture();
        $revision = $fixture['revision']->fresh();
        $owner = $revision->project->owner;
        $metadata = $revision->metadata;
        unset($metadata[$profile === ChunkingProfile::PhpLines ? 'chunk_preparation' : 'product_chunk_preparation']);
        $revision->update(['metadata' => $metadata]);
        $chunks = CodeChunk::query()->where('project_revision_id', $revision->id);
        $selected = (clone $chunks)->where('chunking_profile', $profile->value);
        $selected->delete();
        $other = $chunks->where('chunking_profile', '<>', $profile->value)->orderBy('id');
        $before = $other->get()->toArray();
        $name = 'chunk-preparation-'.Str::uuid();
        $script = <<<'PHP'
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
Illuminate\Support\Facades\Http::preventStrayRequests();
$db = Illuminate\Support\Facades\DB::connection();
if (! $app->environment('testing') || $db->getDatabaseName() !== 'codeatlas_test'
    || $db->selectOne('select current_database() as name')->name !== 'codeatlas_test') {
    throw new RuntimeException('Concurrency test requires codeatlas_test.');
}
config(['filesystems.disks.repository_snapshots.root' => $argv[2]]);
$db->select("select set_config('application_name', ?, false)", [$argv[3]]);
$db->enableQueryLog();
$result = app(App\CodeChunking\BuildRevisionChunks::class)->ensurePrepared((int) $argv[1], App\CodeChunking\ChunkingProfile::from($argv[4]));
$queries = array_column($db->getQueryLog(), 'query');
echo json_encode(['result' => $result,
    'generation_queries' => count(array_filter($queries, fn ($sql) => str_contains($sql, '"code_symbols"'))),
    'chunk_writes' => count(array_filter($queries, fn ($sql) => preg_match('/^(insert into|update|delete from) "code_chunks"/', $sql) === 1)),
], JSON_THROW_ON_ERROR);
PHP;
        $process = new Process([PHP_BINARY, '-r', $script, (string) $revision->id,
            Storage::disk('repository_snapshots')->path(''), $name, $profile->value], base_path(), [
                'APP_ENV' => 'testing', 'DB_CONNECTION' => 'pgsql', 'DB_DATABASE' => 'codeatlas_test', 'DB_URL' => '',
                'DB_HOST' => config('database.connections.pgsql.host'), 'DB_PORT' => (string) config('database.connections.pgsql.port'),
                'DB_USERNAME' => config('database.connections.pgsql.username'), 'DB_PASSWORD' => config('database.connections.pgsql.password'),
            ]);
        $process->setTimeout(35);
        try {
            DB::beginTransaction();
            ProjectRevision::query()->lockForUpdate()->findOrFail($revision->id);
            $process->start();
            $waiting = false;
            $deadline = microtime(true) + 25;
            while ($process->isRunning() && microtime(true) < $deadline) {
                DB::select('select pg_stat_clear_snapshot()');
                $waiting = DB::table('pg_stat_activity')->where('application_name', $name)->where('wait_event_type', 'Lock')->exists();
                if ($waiting) {
                    break;
                }
                usleep(50_000);
            }
            $this->assertTrue($waiting, 'The second process must contend on the revision lock. '.$process->getErrorOutput());
            $first = app(BuildRevisionChunks::class)->ensurePrepared($revision->id, $profile);
            $this->assertFalse($first['reused']);
            DB::commit();
            $process->wait();
            $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());
            $repeat = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
            $this->assertTrue($repeat['result']['reused']);
            $this->assertSame($first['chunks'], $repeat['result']['chunks']);
            $this->assertSame(0, $repeat['generation_queries']);
            $this->assertSame(0, $repeat['chunk_writes']);
            $this->assertSame($first['chunks'], $selected->count());
            $this->assertSame($before, $other->get()->toArray());
            $this->assertTrue(app(BuildRevisionChunks::class)->ensurePrepared($revision->id, $profile)['reused']);
            Http::assertNothingSent();
        } finally {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
            $process->stop(1);
            $owner->delete();
        }
    }

    /** @return array<string, array{ChunkingProfile}> */
    public static function profiles(): array
    {
        return ['research' => [ChunkingProfile::PhpLines], 'product' => [ChunkingProfile::ProductSource]];
    }
}
