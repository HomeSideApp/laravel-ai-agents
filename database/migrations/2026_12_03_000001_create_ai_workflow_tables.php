<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Create the workflow runs table: one execution attempt of a host
     * definition, holding its persisted state envelope, step pointer and
     * status. Definitions are code; the run stores definition_key plus a
     * content hash so drift is detectable. State text follows the
     * content-mode discipline (WorkflowStatePolicy).
     */
    public function up(): void
    {
        $userModel = (string) config('ai-agents.user_model', 'App\\Models\\User');

        Schema::create('ai_workflow_runs', function (Blueprint $table) use ($userModel) {
            $table->uuid('id')->primary();
            $table->foreignIdFor($userModel, 'user_id')->nullable()->nullOnDelete();
            $table->string('definition_key');
            // Content hash of the node plan the run started with; resume()
            // refuses a mismatch (definition drift is a hard stop).
            $table->string('definition_hash', 64);
            $table->string('status', 24)->default('running'); // running|paused|ok|error|cancelled
            $table->string('node_key', 255)->nullable();      // checkpoint pointer
            $table->unsignedSmallInteger('step_index')->default(0);
            // Serialized WorkflowEnvelope; content-mode policy may store
            // ciphertext (default), a digest, or nothing.
            $table->text('state')->nullable();
            $table->string('content_mode')->default('encrypted');
            // Closed descriptive record of the pause (LeaveModel/WFR pairs).
            $table->string('wait_key')->nullable();
            $table->text('wait_prompt')->nullable();
            $table->text('error_message')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status']);
            $table->index(['definition_key', 'status']);
            $table->index('status');
        });

        Schema::create('ai_workflow_events', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('ai_workflow_run_id');
            $table->string('type', 32); // started|step_completed|paused|resumed|error|cancelled|completed
            $table->string('node_key', 255)->nullable();
            // Hash of the envelope before/after the transition: the log is
            // the audit trail; readers never reconstruct state from it.
            $table->string('state_hash', 64)->nullable();
            $table->string('message', 500)->nullable();
            $table->timestamp('created_at');

            $table->index(['ai_workflow_run_id', 'created_at']);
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
        Schema::dropIfExists('ai_workflow_events');
        Schema::dropIfExists('ai_workflow_runs');
    }
};
