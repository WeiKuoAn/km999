<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_roster_overrides', function (Blueprint $table) {
            $table->foreignId('fee_discount_id')
                ->nullable()
                ->after('allowance')
                ->constrained('fee_discounts')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('payment_roster_overrides', function (Blueprint $table) {
            $table->dropConstrainedForeignId('fee_discount_id');
        });
    }
};
