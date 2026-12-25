<?php

namespace App\Console\Commands;

use App\CodeRetrieval\ProductRetrievalBenchmark;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ProductRetrievalBenchmarkCommand extends Command
{
    protected $signature = 'retrieval:benchmark {--subset=all : all, diagnostic or evaluation} {--verify-audit : Verify the original audit signatures} {--compare-chunking : Include Keyword V2 with the product chunking profile} {--workflow : Compare Smart Retrieval on workflow-v1} {--json : Include the complete candidate and context trace} {--revision= : Application revision label for this run}';

    protected $description = 'Benchmark product retrieval on static fixtures using an isolated CodeAtlas test database';

    public function handle(ProductRetrievalBenchmark $benchmark): int
    {
        if (! app()->environment('testing') || DB::connection()->getDriverName() !== 'pgsql'
            || DB::connection()->getDatabaseName() !== 'codeatlas_test'
            || DB::selectOne('select current_database() as name')?->name !== 'codeatlas_test') {
            $this->error('Use an isolated PostgreSQL codeatlas_test database with APP_ENV=testing.');

            return self::FAILURE;
        }
        $subset = $this->option('subset');
        $workflow = (bool) $this->option('workflow');
        if ($workflow && ($subset !== 'all' || $this->option('verify-audit') || $this->option('compare-chunking'))) {
            $this->error('Run the workflow benchmark independently of audit and chunking comparisons.');

            return self::INVALID;
        }
        if (! in_array($subset, ['all', 'diagnostic', 'evaluation'], true) || ($subset === 'evaluation' && $this->option('verify-audit'))) {
            $this->error('Choose all, diagnostic or evaluation. Audit verification requires the diagnostic subset.');

            return self::INVALID;
        }
        $result = $benchmark->run($subset, (string) $this->option('revision'), (bool) $this->option('json'), (bool) $this->option('compare-chunking'), $workflow);
        $this->line(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        return $this->option('verify-audit') && $result['audit_mismatches'] !== [] ? self::FAILURE : self::SUCCESS;
    }
}
