<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('repository_questions', function (Blueprint $table): void {
            $table->unsignedTinyInteger('retrieval_version')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('repository_questions', function (Blueprint $table): void {
            $table->dropColumn('retrieval_version');
        });
    }
};
