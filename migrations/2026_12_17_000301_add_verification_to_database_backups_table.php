<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    /**
     * Run the migrations.
     *
     * What a backup run needs for Admin → Database Backups to verify and restore it: the
     * SHA-256 of the stored file and the Fleetbase version that wrote it (both recorded when
     * the backup runs), and the outcome of the last verification.
     */
    public function up(): void
    {
        Schema::table('database_backups', function (Blueprint $table) {
            if (!Schema::hasColumn('database_backups', 'checksum')) {
                $table->string('checksum', 64)->nullable()->after('size_bytes');
            }
            if (!Schema::hasColumn('database_backups', 'app_version')) {
                $table->string('app_version', 40)->nullable()->after('checksum');
            }
            if (!Schema::hasColumn('database_backups', 'verified_at')) {
                $table->timestamp('verified_at')->nullable()->after('pruned_at');
            }
            if (!Schema::hasColumn('database_backups', 'verification')) {
                $table->json('verification')->nullable()->after('verified_at');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('database_backups', function (Blueprint $table) {
            foreach (['checksum', 'app_version', 'verified_at', 'verification'] as $column) {
                if (Schema::hasColumn('database_backups', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
