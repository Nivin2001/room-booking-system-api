<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('refund_operations', function (Blueprint $table) {
            $table->timestamp('recovery_eligible_at')->nullable()->after('requested_at');
        });
    }

    public function down(): void
    {
        Schema::table('refund_operations', function (Blueprint $table) {
            $table->dropColumn('recovery_eligible_at');
        });
    }
};
