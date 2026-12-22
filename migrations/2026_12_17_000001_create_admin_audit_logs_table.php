<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    /**
     * Run the migrations.
     *
     * The system admin audit log: one append-only row for every change a system admin makes
     * (Fleetbase\Support\AdminAudit::record). Rows are never updated; they are purged after
     * the `audit_log` retention (system.retention.audit_log_days, 365 by default).
     */
    public function up(): void
    {
        if (Schema::hasTable('admin_audit_logs')) {
            return;
        }

        Schema::create('admin_audit_logs', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->uuid('uuid')->unique();
            $table->string('public_id', 191)->nullable()->unique();
            $table->uuid('admin_uuid')->nullable()->index();
            $table->string('admin_name')->nullable();
            $table->string('action', 120)->index();
            $table->string('group', 40);
            $table->string('subject_type', 60)->nullable();
            $table->string('subject_uuid', 191)->nullable()->index();
            $table->string('subject_name')->nullable();
            $table->uuid('company_uuid')->nullable()->index();
            $table->text('reason')->nullable();
            $table->text('note')->nullable();
            $table->json('before')->nullable();
            $table->json('after')->nullable();
            $table->json('meta')->nullable();
            $table->timestamp('created_at')->nullable()->index();

            $table->index(['group', 'created_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('admin_audit_logs');
    }
};
