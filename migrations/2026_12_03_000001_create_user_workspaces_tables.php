<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    /**
     * Run the migrations.
     *
     * The console's workspace tabs (canvas shell, phase 4): a user's named sets of tabs, in one
     * organization. The server copy is the source of truth so tabs survive a reload and follow
     * the user to another device; the browser keeps only a cache. Tabs are replaced as a whole
     * list on every sync, so they have no soft deletes. A tab's `client_id` is the id the console
     * gave it, kept as sent.
     */
    public function up(): void
    {
        if (!Schema::hasTable('user_workspaces')) {
            Schema::create('user_workspaces', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->uuid('uuid')->unique();
                $table->string('public_id', 191)->nullable()->unique();
                $table->uuid('company_uuid')->index();
                $table->uuid('user_uuid')->index();
                $table->string('name');
                $table->boolean('is_default')->default(false);
                $table->boolean('is_active')->default(false);
                $table->string('active_tab_id', 64)->nullable();
                $table->unsignedInteger('sort')->default(0);
                $table->json('meta')->nullable();
                $table->timestamp('last_active_at')->nullable();
                $table->timestamps();
                $table->softDeletes();

                $table->index(['user_uuid', 'company_uuid']);
            });
        }

        if (!Schema::hasTable('user_workspace_tabs')) {
            Schema::create('user_workspace_tabs', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->uuid('uuid')->unique();
                $table->uuid('workspace_uuid')->index();
                $table->string('client_id', 64);
                $table->text('url');
                $table->string('route')->nullable();
                $table->json('models')->nullable();
                $table->json('query')->nullable();
                $table->string('title')->nullable();
                $table->string('module', 64)->nullable();
                $table->string('color', 32)->nullable();
                $table->json('badge')->nullable();
                $table->json('status')->nullable();
                $table->boolean('pinned')->default(false);
                $table->json('parked')->nullable();
                $table->json('scroll')->nullable();
                $table->unsignedInteger('sort')->default(0);
                $table->timestamp('last_active_at')->nullable();
                $table->timestamps();

                $table->unique(['workspace_uuid', 'client_id']);
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('user_workspace_tabs');
        Schema::dropIfExists('user_workspaces');
    }
};
