<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    private const INDEX = 'personal_access_tokens_company_created_idx';

    public function up(): void
    {
        if (! Schema::hasTable('personal_access_tokens')) {
            return;
        }

        Schema::table('personal_access_tokens', function (Blueprint $table) {
            $existing = array_column(Schema::getIndexes('personal_access_tokens'), 'name');

            if (! in_array(self::INDEX, $existing, true)) {
                $table->index(['company_id', 'created_at'], self::INDEX);
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('personal_access_tokens')) {
            return;
        }

        Schema::table('personal_access_tokens', function (Blueprint $table) {
            $existing = array_column(Schema::getIndexes('personal_access_tokens'), 'name');

            if (in_array(self::INDEX, $existing, true)) {
                $table->dropIndex(self::INDEX);
            }
        });
    }
};
