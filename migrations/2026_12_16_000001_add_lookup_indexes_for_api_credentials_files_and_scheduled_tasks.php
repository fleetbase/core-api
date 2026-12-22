<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    /**
     * Indexes for lookups that scanned their table (audit C-6, C-7, C-10).
     *
     * - api_credentials(key), (secret): public API authentication finds the
     *   credential by key or secret on every request.
     * - files(type, company_uuid): avatar options list a type's custom files,
     *   once per serialized driver, vehicle or place before they were skipped.
     * - monitored_scheduled_tasks(name): the schedule monitor finds its task by
     *   name on every run of every scheduled command.
     *
     * Each index is added only when missing, so a run against a database that
     * already has it (added by hand) is a no-op.
     *
     * @var array<string, array<string, string[]>>
     */
    protected array $indexes = [
        'api_credentials' => [
            'api_credentials_key_index'    => ['key'],
            'api_credentials_secret_index' => ['secret'],
        ],
        'files' => [
            'files_type_company_uuid_index' => ['type', 'company_uuid'],
        ],
        'monitored_scheduled_tasks' => [
            'monitored_scheduled_tasks_name_index' => ['name'],
        ],
    ];

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        foreach ($this->indexes as $table => $indexes) {
            if (!Schema::hasTable($table)) {
                continue;
            }

            foreach ($indexes as $name => $columns) {
                if (Schema::hasIndex($table, $name) || Schema::hasIndex($table, $columns)) {
                    continue;
                }

                Schema::table($table, function (Blueprint $blueprint) use ($columns, $name) {
                    $blueprint->index($columns, $name);
                });
            }
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        foreach ($this->indexes as $table => $indexes) {
            if (!Schema::hasTable($table)) {
                continue;
            }

            foreach (array_keys($indexes) as $name) {
                if (Schema::hasIndex($table, $name)) {
                    Schema::table($table, function (Blueprint $blueprint) use ($name) {
                        $blueprint->dropIndex($name);
                    });
                }
            }
        }
    }
};
