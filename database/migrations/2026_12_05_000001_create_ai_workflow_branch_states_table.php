<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Create the branch-state store table backing DatabaseStateStore.
     *
     * The `state` column holds the serialized envelope branch state under
     * the package's content-mode discipline (the ENGINE encrypts with the
     * owner's DEK before put; the store is transport, never policy). The
     * state_hash pins integrity for forensics.
     */
    public function up(): void
    {
        $userModel = (string) config('ai-agents.user_model', 'App\\Models\\User');

        Schema::create('ai_workflow_branch_states', function (Blueprint $table) use ($userModel) {
            $table->uuid('id')->primary();
            $table->uuid('ai_workflow_run_id');
            $table->string('branch_key');
            $table->foreignIdFor($userModel, 'user_id')->nullable()->nullOnDelete();
            $table->text('state'); // content-mode applied by the engine
            $table->string('state_hash', 64);
            $table->timestamps();

            $table->unique(['ai_workflow_run_id', 'branch_key']);
            $table->foreign('ai_workflow_run_id')
                ->references('id')->on('ai_workflow_runs')
                ->cascadeOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('ai_workflow_branch_states');
    }
};
