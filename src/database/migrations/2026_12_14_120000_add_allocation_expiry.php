<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('seasons', function (Blueprint $table) {
            $table->unsignedSmallInteger('allocation_expiry_days')->nullable();
        });
        Schema::table('payments', function (Blueprint $table) {
            $table->timestamp('settlement_checked_at')->nullable();
        });
        Schema::create('payment_processing_lock', function (Blueprint $table) {
            $table->unsignedTinyInteger('id')->primary();
            $table->unsignedBigInteger('generation')->default(0);
        });
        DB::table('payment_processing_lock')->insert(['id' => 1]);
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_processing_lock');
        Schema::table('payments', function (Blueprint $table) {
            $table->dropColumn('settlement_checked_at');
        });
        Schema::table('seasons', function (Blueprint $table) {
            $table->dropColumn('allocation_expiry_days');
        });
    }
};
