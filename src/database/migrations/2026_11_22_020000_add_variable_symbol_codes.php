<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('seasons', function (Blueprint $table) {
            $table->string('variable_symbol_code', 2)->nullable()->unique();
        });

        Schema::table('locations', function (Blueprint $table) {
            $table->string('variable_symbol_code', 2)->nullable()->unique();
        });

        Schema::create('variable_symbol_sequences', function (Blueprint $table) {
            $table->string('prefix', 5)->primary();
            $table->unsignedInteger('last_sequence')->default(0);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('variable_symbol_sequences');
        Schema::table('locations', function (Blueprint $table) {
            $table->dropUnique(['variable_symbol_code']);
            $table->dropColumn('variable_symbol_code');
        });
        Schema::table('seasons', function (Blueprint $table) {
            $table->dropUnique(['variable_symbol_code']);
            $table->dropColumn('variable_symbol_code');
        });
    }
};
