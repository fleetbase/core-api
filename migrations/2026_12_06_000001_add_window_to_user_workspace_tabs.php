<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    /**
     * Run the migrations.
     *
     * A workspace tab is a window on the canvas: where it is snapped (its zone) and whether it
     * is minimized to the taskbar.
     */
    public function up(): void
    {
        if (Schema::hasTable('user_workspace_tabs') && !Schema::hasColumn('user_workspace_tabs', 'window')) {
            Schema::table('user_workspace_tabs', function (Blueprint $table) {
                $table->json('window')->nullable()->after('split');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasTable('user_workspace_tabs') && Schema::hasColumn('user_workspace_tabs', 'window')) {
            Schema::table('user_workspace_tabs', function (Blueprint $table) {
                $table->dropColumn('window');
            });
        }
    }
};
