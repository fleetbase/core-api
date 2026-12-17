<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    /**
     * Run the migrations.
     *
     * One row per impersonation a system admin starts (POST int/v1/admin/impersonations):
     * who, whom, why, for how long, and the personal access token it issued. The token is
     * deleted when the impersonation ends or expires; the row stays as the record.
     */
    public function up(): void
    {
        if (Schema::hasTable('admin_impersonations')) {
            return;
        }

        Schema::create('admin_impersonations', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->uuid('uuid')->unique();
            $table->string('public_id', 191)->nullable()->unique();
            $table->uuid('admin_uuid')->index();
            $table->uuid('user_uuid')->index();
            $table->uuid('company_uuid')->nullable()->index();
            $table->text('reason')->nullable();
            $table->unsignedInteger('minutes');
            $table->boolean('notify_user')->default(false);
            $table->boolean('read_only')->default(true);
            $table->unsignedBigInteger('token_id')->nullable()->index();
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent', 500)->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('expires_at')->nullable()->index();
            $table->timestamp('ended_at')->nullable();
            $table->string('end_reason', 40)->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('admin_impersonations');
    }
};
