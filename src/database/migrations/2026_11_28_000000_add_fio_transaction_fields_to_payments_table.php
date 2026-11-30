<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->decimal('amount', 24, 6)->change();
            $table->string('paid_at_offset', 6)->nullable();
            $table->string('currency', 3)->nullable();
            $table->string('counterparty_bank_code', 10)->nullable();
            $table->string('counterparty_bank_name')->nullable();
            $table->string('constant_symbol', 4)->nullable();
            $table->string('specific_symbol', 10)->nullable();
            $table->string('user_identification')->nullable();
            $table->string('transaction_type')->nullable();
            $table->string('executed_by', 50)->nullable();
            $table->string('details')->nullable();
            $table->string('comment')->nullable();
            $table->string('counterparty_bic', 11)->nullable();
            $table->string('instruction_id', 12)->nullable();
            $table->string('payer_reference')->nullable();
        });
    }

    public function down(): void
    {
        $incompatibleAmountExists = DB::table('payments')
            ->whereRaw('amount <> ROUND(amount, 2) OR amount > ? OR amount < ?', ['9999999999.99', '-9999999999.99'])
            ->exists();

        if ($incompatibleAmountExists) {
            throw new RuntimeException('Cannot restore the original payment amount precision without losing data.');
        }

        Schema::table('payments', function (Blueprint $table) {
            $table->decimal('amount', 12, 2)->change();
            $table->dropColumn([
                'paid_at_offset',
                'currency',
                'counterparty_bank_code',
                'counterparty_bank_name',
                'constant_symbol',
                'specific_symbol',
                'user_identification',
                'transaction_type',
                'executed_by',
                'details',
                'comment',
                'counterparty_bic',
                'instruction_id',
                'payer_reference',
            ]);
        });
    }
};
