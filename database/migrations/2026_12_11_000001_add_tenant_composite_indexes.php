<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    /**
     * @var array<string, array<int, array<int, string>>>
     */
    private array $composites = [
        'company_settings' => [['company_id', 'option']],
        'invoices' => [['company_id', 'customer_id'], ['company_id', 'status', 'due_date']],
        'invoice_exports' => [['company_id', 'user_id'], ['company_id', 'status'], ['company_id', 'file_disk_id']],
        'payments' => [['company_id', 'customer_id']],
        'expenses' => [['company_id', 'expense_date']],
        'taxes' => [['company_id', 'currency_id']],
    ];

    public function up(): void
    {
        foreach ($this->composites as $tableName => $indexes) {
            if (! Schema::hasTable($tableName)) {
                continue;
            }

            foreach ($indexes as $columns) {
                $name = $tableName.'_'.implode('_', $columns).'_index';

                if (in_array($name, array_column(Schema::getIndexes($tableName), 'name'), true)) {
                    continue;
                }

                Schema::table($tableName, function (Blueprint $table) use ($columns, $name): void {
                    $table->index($columns, $name);
                });
            }
        }

        // user_id and file_disk_id support InnoDB foreign keys; keep those indexes.
        $this->dropIndexIfExists('invoice_exports', 'invoice_exports_status_index');
    }

    public function down(): void
    {
        foreach ($this->composites as $tableName => $indexes) {
            if (! Schema::hasTable($tableName)) {
                continue;
            }

            $existing = Schema::getIndexes($tableName);
            $existingNames = array_column($existing, 'name');
            $dropNames = array_map(
                static fn (array $columns): string => $tableName.'_'.implode('_', $columns).'_index',
                $indexes
            );

            $hasRemainingCompanyIndex = false;
            foreach ($existing as $index) {
                if (in_array($index['name'], $dropNames, true)) {
                    continue;
                }

                if (($index['columns'][0] ?? null) === 'company_id') {
                    $hasRemainingCompanyIndex = true;

                    break;
                }
            }

            // InnoDB may treat a company_id-leading composite as the FK index; restore a standalone one before dropping.
            if (! $hasRemainingCompanyIndex) {
                $fallbackIndex = "{$tableName}_company_id_index";

                if (! in_array($fallbackIndex, $existingNames, true)) {
                    Schema::table($tableName, function (Blueprint $table) use ($fallbackIndex): void {
                        $table->index('company_id', $fallbackIndex);
                    });
                }
            }

            foreach ($dropNames as $indexName) {
                $this->dropIndexIfExists($tableName, $indexName);
            }
        }

        if (Schema::hasTable('invoice_exports')) {
            Schema::table('invoice_exports', function (Blueprint $table): void {
                $table->index('status');
            });
        }
    }

    private function dropIndexIfExists(string $tableName, string $indexName): void
    {
        if (! Schema::hasTable($tableName)) {
            return;
        }

        if (! in_array($indexName, array_column(Schema::getIndexes($tableName), 'name'), true)) {
            return;
        }

        Schema::table($tableName, function (Blueprint $table) use ($indexName): void {
            $table->dropIndex($indexName);
        });
    }
};
