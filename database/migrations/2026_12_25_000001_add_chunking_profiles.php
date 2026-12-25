<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('code_chunks', function (Blueprint $table): void {
            $table->string('chunking_profile', 32)->default('php-lines-v1');
            $table->unique(['project_id', 'project_revision_id', 'chunking_profile', 'code_file_id', 'chunk_index'],
                'code_chunks_profile_file_chunk_index_unique');
            $table->dropUnique('code_chunks_file_chunk_index_unique');
        });

        Schema::table('repository_questions', function (Blueprint $table): void {
            $table->string('chunking_profile', 32)->nullable();
        });
    }

    public function down(): void
    {
        DB::table('code_chunks')->where('chunking_profile', '<>', 'php-lines-v1')->delete();
        Schema::table('code_chunks', function (Blueprint $table): void {
            $table->unique(['project_id', 'project_revision_id', 'code_file_id', 'chunk_index'],
                'code_chunks_file_chunk_index_unique');
            $table->dropUnique('code_chunks_profile_file_chunk_index_unique');
            $table->dropColumn('chunking_profile');
        });

        Schema::table('repository_questions', function (Blueprint $table): void {
            $table->dropColumn('chunking_profile');
        });
    }
};
