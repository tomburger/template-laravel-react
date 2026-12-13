<?php

namespace App\Http\Controllers;

use App\Models\Allocation;
use App\Services\ExamplePaymentCsvService;
use App\Services\FioCsvImportService;
use App\Services\PaymentSettlementService;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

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
     * @queryParam page integer Page number, starting at 1.
     * @queryParam per_page integer Page size from 10 to 100, in increments of 10.
     * @queryParam search string Search transaction fields or linked members and units.
     * @queryParam allocation_status string Filter by linked allocation status, or unlinked.
     * @responseField payments object[] Payments, newest transaction first.
     * @responseField pagination object Filtered result count and current page.
     */
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', Rule::in(range(10, 100, 10))],
            'search' => ['sometimes', 'nullable', 'string', 'max:255'],
            'allocation_status' => ['sometimes', Rule::in([...Allocation::STATUSES, 'unlinked'])],
        ]);
        $query = DB::table('payments');
        $search = trim($data['search'] ?? '');
        $status = $data['allocation_status'] ?? null;
        if ($status === 'unlinked') {
            $query->whereNotExists(fn (Builder $linked) => $linked->selectRaw('1')->from('settlements')
                ->whereColumn('settlements.payment_id', 'payments.id'));
        } elseif ($status !== null) {
            $query->whereExists(fn (Builder $linked) => $linked->selectRaw('1')->from('settlements')
                ->join('allocations', 'allocations.id', '=', 'settlements.allocation_id')
                ->whereColumn('settlements.payment_id', 'payments.id')
                ->where('allocations.status', $status));
        }

        $perPage = (int) ($data['per_page'] ?? 10);
        $requestedPage = (int) ($data['page'] ?? 1);
        $query->select(self::COLUMNS)
            ->orderByDesc('paid_at')
            ->orderByDesc('id');

        if ($search === '') {
            $total = (clone $query)->count();
            $lastPage = max(1, (int) ceil($total / $perPage));
            $page = min($requestedPage, $lastPage);
            $payments = $this->present($query->offset(($page - 1) * $perPage)->limit($perPage)->get());
        } else {
            [$payments, $total, $page, $lastPage] = $this->searchPayments($query, $search, $requestedPage, $perPage);
        }

        return response()->json([
            'payments' => $payments,
            'pagination' => ['page' => $page, 'per_page' => $perPage, 'total' => $total, 'last_page' => $lastPage],
        ]);
    }

    private function searchPayments(Builder $query, string $search, int $requestedPage, int $perPage): array
    {
        $total = 0;
        $pageItems = [];
        $lastItems = [];
        $start = ($requestedPage - 1) * $perPage;

        $query->chunk(200, function (Collection $chunk) use ($search, $start, $perPage, &$total, &$pageItems, &$lastItems) {
            foreach ($this->present($chunk) as $payment) {
                if (! $this->matchesSearch($payment, $search)) {
                    continue;
                }
                if ($total >= $start && $total - $start < $perPage) {
                    $pageItems[] = $payment;
                }
                $lastItems[] = $payment;
                if (count($lastItems) > $perPage) {
                    array_shift($lastItems);
                }
                $total++;
            }
        });

        $lastPage = max(1, (int) ceil($total / $perPage));
        $page = min($requestedPage, $lastPage);
        if ($requestedPage > $lastPage) {
            $pageItems = array_slice($lastItems, -($total % $perPage ?: $perPage));
        }

        return [collect($pageItems), $total, $page, $lastPage];
    }

    private function matchesSearch(\stdClass $payment, string $search): bool
    {
        $values = [
            $payment->external_id, $payment->variable_symbol, $payment->counterparty_account,
            $payment->counterparty_name, $payment->user_identification, $payment->message,
        ];
        foreach ($payment->settlements as $settlement) {
            array_push($values, $settlement->first_name, $settlement->last_name, $settlement->unit_code,
                $settlement->location_name, $settlement->season_name);
        }

        foreach ($values as $value) {
            if ($value !== null && mb_stripos($value, $search) !== false) {
                return true;
            }
        }

        return false;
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

        return response()->json(['payment' => $this->present(collect([$record]))->first()]);
    }

    /**
     * Settle payments against allocations
     *
     * Applies available positive CZK payments to matching allocations by numeric variable symbol.
     * Confirm pending allocations only when fully covered; leave any excess payment available.
     *
     * @endpoint
     * @authenticated
     * @responseField settled integer Payments with an amount applied.
     * @responseField confirmed integer Allocations newly confirmed.
     * @responseField unmatched integer Payments without a matching allocation.
     * @responseField ambiguous integer Payments with multiple numeric symbol matches.
     * @responseField cancelled integer Payments matching a cancelled allocation.
     * @responseField ineligible integer Payments that are not positive CZK transactions.
     * @responseField fully_used integer Payments with no available amount.
     * @responseField fully_covered integer Payments matching an already covered allocation.
     * @responseField remaining integer Applied payments with unused funds or amounts below one cent.
     */
    public function settle(PaymentSettlementService $settlements): JsonResponse
    {
        return response()->json($settlements->settle());
    }

    /**
     * Import Fio CSV payments
     *
     * Imports valid bank transactions without settling them. Identical existing transactions
     * are skipped; invalid and conflicting rows are reported without changing those payments.
     *
     * @endpoint
     * @authenticated
     * @bodyParam file file required Fio bank transactions CSV, UTF-8, up to 5 MB.
     * @responseField imported integer Number of payments imported.
     * @responseField duplicates integer Number of identical existing payments.
     * @responseField errors object[] Invalid or conflicting rows with line and message.
     */
    public function import(Request $request, FioCsvImportService $importer): JsonResponse
    {
        $request->validate(['file' => ['required', 'file', 'max:5120']]);

        return response()->json($importer->import($request->file('file')));
    }

    /**
     * Download example payment CSV
     *
     * Local environment only. Generates fictional transactions without changing the database.
     *
     * @endpoint
     * @authenticated
     * @response 422 {"message":"No allocations have a numeric variable symbol and an amount of at least 0.02."}
     */
    public function exampleCsv(ExamplePaymentCsvService $generator): Response
    {
        abort_unless(app()->environment('local'), 404);

        return response($generator->generate(), 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="example-payments.csv"',
            'Cache-Control' => 'no-store',
        ]);
    }

    private function settlementQuery(Builder $query): Builder
    {
        return $query->selectRaw('1')->from('settlements')
            ->join('allocations', 'allocations.id', '=', 'settlements.allocation_id')
            ->join('member_season', 'member_season.id', '=', 'allocations.member_season_id')
            ->join('members', 'members.id', '=', 'member_season.member_id')
            ->join('seasons', 'seasons.id', '=', 'member_season.season_id')
            ->join('unit_season', 'unit_season.id', '=', 'allocations.unit_season_id')
            ->join('units', 'units.id', '=', 'unit_season.unit_id')
            ->join('locations', 'locations.id', '=', 'units.location_id');
    }

    private function present(Collection $payments): Collection
    {
        $settlements = $this->settlementQuery(DB::query())
            ->select([
                'settlements.payment_id', 'settlements.allocation_id', 'settlements.amount',
                'allocations.status', 'members.first_name', 'members.last_name',
                'seasons.name as season_name', 'locations.name as location_name', 'units.code as unit_code',
            ])
            ->whereIn('settlements.payment_id', $payments->pluck('id'))
            ->orderBy('settlements.id')
            ->get()
            ->groupBy('payment_id');

        return $payments->map(function (\stdClass $payment) use ($settlements) {
            $payment->amount = (string) $payment->amount;
            $payment->settlements = ($settlements->get($payment->id) ?? collect())->map(function (\stdClass $settlement) {
                unset($settlement->payment_id);
                $settlement->amount = (string) $settlement->amount;

                return $settlement;
            })->values();

            return $payment;
        });
    }
}
