<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    /**
     * Run the migrations.
     *
     * System admin moderation (Admin → Organizations): why an organization is suspended or
     * archived, when, and when an archived organization's data is purged. `status` itself
     * already exists (null/active, suspended, archived).
     */
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            if (!Schema::hasColumn('companies', 'status_reason')) {
                $table->text('status_reason')->nullable();
            }
            if (!Schema::hasColumn('companies', 'suspended_at')) {
                $table->timestamp('suspended_at')->nullable();
            }
            if (!Schema::hasColumn('companies', 'archived_at')) {
                $table->timestamp('archived_at')->nullable();
            }
            if (!Schema::hasColumn('companies', 'purge_at')) {
                $table->timestamp('purge_at')->nullable()->index();
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasColumn('companies', 'purge_at')) {
            Schema::table('companies', function (Blueprint $table) {
                $table->dropIndex(['purge_at']);
            });
        }

        $columns = array_values(array_filter(['status_reason', 'suspended_at', 'archived_at', 'purge_at'], fn ($column) => Schema::hasColumn('companies', $column)));
        if ($columns) {
            Schema::table('companies', function (Blueprint $table) use ($columns) {
                $table->dropColumn($columns);
            });
        }
    }
};
