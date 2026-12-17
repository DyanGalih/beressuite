<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    /**
     * Tenant tables whose company_id foreign key must cascade on company deletion.
     *
     * @var array<int, string>
     */
    private array $companyTables = [
        'company_settings',
        'tax_types',
        'custom_field_values',
        'transactions',
        'customers',
        'taxes',
        'recurring_invoices',
        'exchange_rate_logs',
        'custom_fields',
        'exchange_rate_providers',
    ];

    public function up(): void
    {
        foreach ($this->companyTables as $tableName) {
            if (! Schema::hasTable($tableName) || ! Schema::hasColumn($tableName, 'company_id')) {
                continue;
            }

            Schema::table($tableName, function (Blueprint $table): void {
                $table->dropForeign(['company_id']);
                $table->foreign('company_id')->references('id')->on('companies')->cascadeOnDelete();
            });
        }

        if (Schema::hasTable('expenses') && Schema::hasColumn('expenses', 'customer_id')) {
            Schema::table('expenses', function (Blueprint $table): void {
                $table->foreign('customer_id')->references('id')->on('customers')->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        foreach ($this->companyTables as $tableName) {
            if (! Schema::hasTable($tableName) || ! Schema::hasColumn($tableName, 'company_id')) {
                continue;
            }

            Schema::table($tableName, function (Blueprint $table): void {
                $table->dropForeign(['company_id']);
                $table->foreign('company_id')->references('id')->on('companies');
            });
        }

        if (Schema::hasTable('expenses') && Schema::hasColumn('expenses', 'customer_id')) {
            Schema::table('expenses', function (Blueprint $table): void {
                $table->dropForeign(['customer_id']);
            });
        }
    }
};
