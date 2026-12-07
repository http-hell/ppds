<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stock_movements', function (Blueprint $table) {
            $table->text('remarks')->nullable()->after('reason');
            $table->uuid('request_key')->nullable()->unique()->after('remarks');
        });

        Schema::table('dispense_records', function (Blueprint $table) {
            $table->uuid('submission_key')->nullable()->unique()->after('dispense_date');
        });
    }

    public function down(): void
    {
        Schema::table('dispense_records', function (Blueprint $table) {
            $table->dropUnique('dispense_records_submission_key_unique');
            $table->dropColumn('submission_key');
        });

        Schema::table('stock_movements', function (Blueprint $table) {
            $table->dropUnique('stock_movements_request_key_unique');
            $table->dropColumn(['remarks', 'request_key']);
        });
    }
};
