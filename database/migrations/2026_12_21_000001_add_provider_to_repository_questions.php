<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('repository_questions', function (Blueprint $table): void {
            $table->string('requested_provider', 16)->nullable();
            $table->string('returned_model', 100)->nullable();
            $table->string('model_profile_version', 40)->nullable();
            $table->string('error_code', 40)->nullable();
            $table->string('consent_version', 40)->nullable();
            $table->timestamp('consented_at')->nullable();
            $table->unsignedInteger('actual_total_tokens')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('repository_questions', function (Blueprint $table): void {
            $table->dropColumn(['requested_provider', 'returned_model', 'model_profile_version',
                'error_code', 'consent_version', 'consented_at', 'actual_total_tokens']);
        });
    }
};
