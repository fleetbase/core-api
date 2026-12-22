<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    /**
     * Run the migrations.
     *
     * The console dock's defaults per role (canvas shell, decision 8): the order an
     * organization's admins set for a role and the items they lock in place. One row per role
     * in each organization; a role Fleetbase manages can have different defaults in every
     * organization.
     */
    public function up(): void
    {
        if (Schema::hasTable('dock_role_defaults')) {
            return;
        }

        Schema::create('dock_role_defaults', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->uuid('uuid')->unique();
            $table->uuid('company_uuid');
            $table->uuid('role_uuid');
            $table->json('order')->nullable();
            $table->json('locked')->nullable();
            $table->uuid('updated_by_uuid')->nullable();
            $table->timestamps();

            $table->unique(['company_uuid', 'role_uuid']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('dock_role_defaults');
    }
};
