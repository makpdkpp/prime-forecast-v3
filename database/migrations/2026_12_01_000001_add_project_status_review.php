<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('transactional', function (Blueprint $table) {
            $table->unsignedInteger('current_step_id')->nullable();
            $table->unsignedInteger('current_step_order')->nullable();
            $table->date('current_step_date')->nullable();
            $table->string('status_source', 20)->nullable();
            $table->boolean('needs_review')->default(false);
            $table->string('review_reason')->nullable();
            $table->string('review_state', 20)->default('pending');
            $table->char('review_fingerprint', 64)->nullable();
            $table->index(['fiscalyear', 'current_step_date'], 'project_status_period');
            $table->index(['user_id', 'needs_review'], 'project_owner_review');
        });
        Schema::table('transactional_step', function (Blueprint $table) {
            $table->boolean('is_estimated')->default(false);
            $table->index(['transac_id', 'level_id', 'date'], 'project_step_rank');
        });
        Schema::create('project_status_audits', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('transac_id')->index();
            $table->uuid('run_id')->nullable()->index();
            $table->string('action', 24);
            $table->unsignedInteger('actor_id')->nullable();
            $table->json('before_state');
            $table->json('after_state');
            $table->unsignedInteger('estimated_step_id')->nullable();
            $table->timestamp('reverted_at')->nullable();
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('project_status_audits');
        Schema::table('transactional_step', function (Blueprint $table) {
            $table->dropIndex('project_step_rank');
            $table->dropColumn('is_estimated');
        });
        Schema::table('transactional', function (Blueprint $table) {
            $table->dropIndex('project_status_period');
            $table->dropIndex('project_owner_review');
            $table->dropColumn(['current_step_id', 'current_step_order', 'current_step_date', 'status_source', 'needs_review', 'review_reason', 'review_state', 'review_fingerprint']);
        });
    }
};
