<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_evaluation_runs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('research_experiment_id')->constrained()->restrictOnDelete();
            $table->foreignId('requested_by')->constrained('users')->restrictOnDelete();
            $table->string('scope', 24);
            $table->string('status', 32);
            $table->uuid('execution_identity');
            $table->char('configuration_hash', 64);
            $table->longText('configuration');
            $table->json('provider_identity')->nullable();
            $table->timestampTz('external_opt_in_at')->nullable();
            $table->json('sample')->nullable();
            $table->timestampTz('finished_at')->nullable();
            $table->timestampsTz();
            $table->index(['research_experiment_id', 'id']);
            $table->unique(['research_experiment_id', 'configuration_hash'], 'ai_runs_configuration_unique');
        });
        Schema::create('ai_evaluations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('ai_evaluation_run_id')->constrained()->restrictOnDelete();
            $table->foreignId('thesis_experiment_attempt_id')->constrained()->restrictOnDelete();
            $table->char('blind_id', 64);
            $table->string('status', 16)->default('pending');
            $table->unsignedInteger('judge_attempts')->default(0);
            $table->unsignedInteger('round_attempts')->default(0);
            $table->uuid('claim_token')->nullable();
            $table->timestampTz('claimed_at')->nullable();
            $table->timestampTz('evaluated_at')->nullable();
            $table->char('prompt_hash', 64)->nullable();
            $table->string('rubric_version', 32);
            $table->unsignedTinyInteger('score')->nullable();
            $table->boolean('needs_human_review')->default(true);
            $table->string('safe_error', 128)->nullable();
            $table->longText('payload')->nullable();
            $table->timestampsTz();
            $table->unique(['ai_evaluation_run_id', 'thesis_experiment_attempt_id'], 'ai_evaluations_case_unique');
            $table->index(['ai_evaluation_run_id', 'status']);
        });
        Schema::create('ai_evaluation_reviews', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('ai_evaluation_id')->constrained()->restrictOnDelete();
            $table->foreignId('reviewer_id')->constrained('users')->restrictOnDelete();
            $table->string('decision', 16);
            $table->unsignedTinyInteger('score')->nullable();
            $table->longText('payload');
            $table->timestampsTz();
            $table->index(['ai_evaluation_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_evaluation_reviews');
        Schema::dropIfExists('ai_evaluations');
        Schema::dropIfExists('ai_evaluation_runs');
    }
};
