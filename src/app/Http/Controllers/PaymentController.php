<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class PaymentController extends Controller
{
    private const COLUMNS = [
        'id', 'external_id', 'paid_at', 'paid_at_offset', 'amount', 'currency',
        'counterparty_account', 'counterparty_name', 'counterparty_bank_code',
        'counterparty_bank_name', 'constant_symbol', 'variable_symbol', 'specific_symbol',
        'user_identification', 'message', 'transaction_type', 'executed_by', 'details',
        'comment', 'counterparty_bic', 'instruction_id', 'payer_reference', 'source',
        'created_at', 'updated_at',
    ];

    /**
     * List payments
     *
     * @endpoint
     * @authenticated
     * @responseField payments object[] Payments, newest transaction first.
     */
    public function index(): JsonResponse
    {
        $payments = DB::table('payments')
            ->select(self::COLUMNS)
            ->orderByDesc('paid_at')
            ->orderByDesc('id')
            ->get()
            ->map(fn (\stdClass $payment) => $this->present($payment));

        return response()->json(['payments' => $payments]);
    }

    /**
     * Show payment details
     *
     * @endpoint
     * @authenticated
     * @urlParam payment integer required The payment ID.
     * @responseField payment object The payment's transaction fields.
     */
    public function show(string $payment): JsonResponse
    {
        $record = DB::table('payments')->select(self::COLUMNS)->where('id', $payment)->firstOrFail();

        return response()->json(['payment' => $this->present($record)]);
    }

    private function present(\stdClass $payment): \stdClass
    {
        $payment->amount = (string) $payment->amount;

        return $payment;
    }
}
