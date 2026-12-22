<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * An organization's accounts with the carriers that extensions bring. The keys are kept encrypted. One account
 * serves every module that books with carriers; what a module keeps about it is in `modules`.
 */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('carrier_accounts')) {
            return;
        }
        Schema::create('carrier_accounts', function (Blueprint $table) {
            $table->increments('id');
            $table->string('uuid', 191)->nullable()->unique();
            $table->string('public_id', 191)->nullable()->unique();
            $table->string('company_uuid', 191)->nullable()->index();
            $table->string('carrier', 191)->nullable()->index();
            $table->string('name', 191)->nullable();
            $table->text('credentials')->nullable();
            $table->string('credentials_source', 191)->nullable();
            $table->json('options')->nullable();
            $table->json('modules')->nullable();
            $table->boolean('is_sandbox')->default(false);
            $table->boolean('is_enabled')->default(false);
            $table->string('status', 191)->nullable();
            $table->text('status_message')->nullable();
            $table->timestamp('tested_at')->nullable();
            $table->string('created_by_uuid', 191)->nullable();
            $table->json('meta')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });
        // Pallet kept these accounts itself while its carrier framework was unreleased: they come along
        if (Schema::hasTable('pallet_carrier_accounts')) {
            foreach (DB::table('pallet_carrier_accounts')->orderBy('id')->get() as $row) {
                $old = (array) $row;
                $own = array_filter(['is_default' => !empty($old['is_default']) ?: null, 'warehouses' => json_decode((string) ($old['warehouses'] ?? ''), true) ?: null]);
                unset($old['id'], $old['is_default'], $old['warehouses']);
                DB::table('carrier_accounts')->insert($old + ['modules' => $own ? json_encode(['pallet' => $own]) : null]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('carrier_accounts');
    }
};
