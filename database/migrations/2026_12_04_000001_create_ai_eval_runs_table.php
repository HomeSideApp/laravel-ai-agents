<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One persisted eval report: a dataset run's aggregate + per-case
     * outcomes, so pass-rate trends are queryable over time. Case
     * results serialize whole (assertions included); run rows stay the
     * authoritative execution record (ai_run_id per case).
     */
    public function up(): void
    {
        $userModel = (string) config('ai-agents.user_model', 'App\\Models\\User');

        Schema::create('ai_eval_runs', function (Blueprint $table) use ($userModel) {
            $table->uuid('id')->primary();
            $table->foreignIdFor($userModel, 'user_id')->nullable()->nullOnDelete();
            $table->string('dataset_key');
            $table->string('agent');
            $table->unsignedInteger('case_count');
            $table->unsignedInteger('passed_count');
            $table->unsignedInteger('failed_count');
            $table->decimal('pass_rate', 6, 4);
            $table->unsignedBigInteger('input_tokens')->default(0);
            $table->unsignedBigInteger('output_tokens')->default(0);
            $table->decimal('estimated_cost', 12, 6)->nullable();
            $table->unsignedBigInteger('duration_ms')->default(0);
            // Per-case outcomes (CaseResult->toArray shape).
            $table->json('cases');
            $table->timestamps();

            $table->index(['dataset_key', 'agent', 'created_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('ai_eval_runs');
    }
};
