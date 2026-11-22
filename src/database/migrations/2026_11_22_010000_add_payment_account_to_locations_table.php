<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('locations', function (Blueprint $table) {
            $table->string('payment_account', 17)->nullable();
            $table->string('payment_bank_code', 4)->nullable();
        });

        DB::table('locations')->whereNotNull('payment_iban')->orderBy('id')->chunkById(100, function ($locations) {
            foreach ($locations as $location) {
                if (!preg_match('/^CZ[0-9]{22}$/D', $location->payment_iban)) {
                    continue;
                }

                $prefix = ltrim(substr($location->payment_iban, 8, 6), '0');
                $number = ltrim(substr($location->payment_iban, 14, 10), '0') ?: '0';
                DB::table('locations')->where('id', $location->id)->update([
                    'payment_account' => $prefix === '' ? $number : $prefix.'-'.$number,
                    'payment_bank_code' => substr($location->payment_iban, 4, 4),
                ]);
            }
        });
    }

    public function down(): void
    {
        Schema::table('locations', function (Blueprint $table) {
            $table->dropColumn(['payment_account', 'payment_bank_code']);
        });
    }
};
