<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    /**
     * Run the migrations.
     *
     * One row per database restore an administrator starts from Admin → Database Backups:
     * the run restored, the safety backup taken first, each step's progress, and whether
     * maintenance mode is still on after a failure.
     */
    public function up(): void
    {
        if (Schema::hasTable('database_restores')) {
            return;
        }

        Schema::create('database_restores', function (Blueprint $table) {
            $table->uuid('uuid')->primary();
            $table->uuid('run_uuid')->index();
            $table->uuid('safety_run_uuid')->nullable()->index();
            $table->string('target', 16);
            $table->string('connection_name', 64);
            $table->string('database', 128);
            $table->string('status', 16)->index();
            $table->json('steps')->nullable();
            $table->text('error')->nullable();
            $table->json('run_snapshot')->nullable();
            $table->json('safety_run_snapshot')->nullable();
            $table->json('paused_queues')->nullable();
            $table->boolean('maintenance_active')->default(false);
            $table->uuid('admin_uuid')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('database_restores');
    }
};
