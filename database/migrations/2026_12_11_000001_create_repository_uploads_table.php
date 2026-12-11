<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('repository_uploads', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('project_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->uuid('request_key');
            $table->unique(['project_id', 'request_key']);
            $table->string('folder');
            $table->json('manifest');
            $table->json('received');
            $table->string('state');
            $table->timestampTz('expires_at')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('repository_uploads');
    }
};
