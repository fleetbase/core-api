<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    /**
     * Run the migrations.
     *
     * A workspace tab can show a second page beside its own (the canvas split view): its URL,
     * title, the share of the width the tab's own page keeps, and which side has focus.
     */
    public function up(): void
    {
        if (Schema::hasTable('user_workspace_tabs') && !Schema::hasColumn('user_workspace_tabs', 'split')) {
            Schema::table('user_workspace_tabs', function (Blueprint $table) {
                $table->json('split')->nullable()->after('scroll');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasTable('user_workspace_tabs') && Schema::hasColumn('user_workspace_tabs', 'split')) {
            Schema::table('user_workspace_tabs', function (Blueprint $table) {
                $table->dropColumn('split');
            });
        }
    }
};
