<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fee_plans', function (Blueprint $table) {
            // 國三期別方案：5 月學費折半（教材／年繳總額不套用）
            $table->boolean('may_half_tuition')->default(false)->after('is_active');
        });
    }

    public function down(): void
    {
        Schema::table('fee_plans', function (Blueprint $table) {
            $table->dropColumn('may_half_tuition');
        });
    }
};
