<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('refund_operations', function (Blueprint $table) {
            $table->timestamp('submission_started_at')->nullable()->after('attempt_count');
        });
    }

    public function down(): void
    {
        Schema::table('refund_operations', function (Blueprint $table) {
            $table->dropColumn('submission_started_at');
        });
    }
};
