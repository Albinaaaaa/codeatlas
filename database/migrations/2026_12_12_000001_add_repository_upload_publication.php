<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('repository_uploads', function (Blueprint $table): void {
            $table->foreignId('project_source_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('project_revision_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('index_run_id')->nullable()->constrained()->cascadeOnDelete();
            $table->boolean('active')->default(false);
            $table->boolean('enqueued')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('repository_uploads', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('index_run_id');
            $table->dropConstrainedForeignId('project_revision_id');
            $table->dropConstrainedForeignId('project_source_id');
            $table->dropColumn(['active', 'enqueued']);
        });
    }
};
