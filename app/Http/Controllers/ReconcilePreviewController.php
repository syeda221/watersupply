<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Models\Customer;
use App\Models\CustomerLedger;
use App\Models\JournalEntry;
use App\Models\Vendor;
use App\Models\VoucherMaster;
use App\Services\BalanceService;
use App\Services\VoucherService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ReconcilePreviewController extends Controller
{
    private const DEFAULT_TARGETS = [
        4  => 17365.00, // ahmed
        5  => 7000.00,  // KARACHI BAKEREY 2
        7  => 3800.00,  // TASTY BAKEREY
        8  => 1310.00,  // TALHA MILK SHOP
        15 => 9900.00,  // IMRAN BHAI TIPU SULTAN
    ];

    public function index()
    {
        $bal = app(BalanceService::class);

        $currentAR = (float) JournalEntry::where('party_type', Customer::class)
            ->selectRaw('COALESCE(SUM(debit - credit), 0) as b')
            ->value('b');
        $currentAP = (float) JournalEntry::where('party_type', Vendor::class)
            ->selectRaw('COALESCE(SUM(credit - debit), 0) as b')
            ->value('b');
        $currentCashBank = (float) Account::where('status', 1)
            ->whereIn('head_id', [1, 2])
            ->sum('current_balance');

        $rep = app(ReportingController::class);
        $stockRes = $rep->fetchItemStock(new Request())->getData(true);
        $stockValue = (float) collect($stockRes['data'] ?? [])->sum('stock_value');

        $customers = Customer::orderBy('id')->get()->map(function ($c) use ($bal) {
            $jeBal = (float) $bal->getCustomerBalance((int) $c->id);
            $lastCl = CustomerLedger::where('customer_id', $c->id)->orderByDesc('id')->first();
            $clBal = $lastCl ? (float) $lastCl->closing_balance : (float) $c->opening_balance;
            $hasTarget = array_key_exists((int) $c->id, self::DEFAULT_TARGETS);
            $target = $hasTarget ? self::DEFAULT_TARGETS[(int) $c->id] : $jeBal;

            return [
                'id' => $c->id,
                'name' => $c->customer_name,
                'je_balance' => round($jeBal, 2),
                'ledger_balance' => round($clBal, 2),
                'target_balance' => round($target, 2),
                'is_suggested' => $hasTarget,
            ];
        })->filter(fn ($row) => abs($row['je_balance']) > 0.01 || abs($row['ledger_balance']) > 0.01 || $row['is_suggested'])
          ->values();

        return view('admin_panel.reconcile_preview', [
            'customers' => $customers,
            'currentAR' => round($currentAR, 2),
            'currentAP' => round($currentAP, 2),
            'currentCashBank' => round($currentCashBank, 2),
            'stockValue' => round($stockValue, 2),
            'currentBizVal' => round($currentAR + $currentCashBank - $currentAP + $stockValue, 2),
        ]);
    }

    public function apply(Request $request)
    {
        $rows = $request->input('rows', []);
        if (empty($rows) || ! is_array($rows)) {
            return back()->with('error', 'No customer rows submitted.');
        }

        $bal = app(BalanceService::class);
        $vs = app(VoucherService::class);
        $arId = $bal->getAccountsReceivableId();
        $revId = $bal->getSalesRevenueId();
        $cashId = $bal->getCashAccountId();
        $userId = auth()->id() ?? 1;

        $applied = [];

        DB::transaction(function () use ($rows, $bal, $vs, $arId, $revId, $cashId, $userId, &$applied) {
            foreach ($rows as $row) {
                if (empty($row['apply'])) {
                    continue;
                }

                $custId = (int) ($row['customer_id'] ?? 0);
                $target = round((float) ($row['target_balance'] ?? 0), 2);
                $mode = ($row['mode'] ?? 'adjust') === 'receipt' ? 'receipt' : 'adjust';

                $cust = Customer::find($custId);
                if (! $cust) {
                    continue;
                }

                $current = round((float) $bal->getCustomerBalance($custId), 2);
                $diff = round($current - $target, 2);

                if (abs($diff) > 0.01) {
                    if ($mode === 'receipt' && $diff > 0) {
                        $vs->createVoucher([
                            'voucher_type' => VoucherMaster::TYPE_RECEIPT,
                            'date' => now()->format('Y-m-d'),
                            'status' => VoucherMaster::STATUS_POSTED,
                            'party_type' => Customer::class,
                            'party_id' => $custId,
                            'remarks' => "Reconciliation Receipt for {$cust->customer_name}",
                        ], [
                            ['account_id' => $cashId, 'debit' => $diff, 'credit' => 0, 'narration' => 'Cash received (Reconciliation)', 'party_type' => null, 'party_id' => null],
                            ['account_id' => $arId,   'debit' => 0, 'credit' => $diff, 'narration' => 'Receipt from customer (Reconciliation)', 'party_type' => Customer::class, 'party_id' => $custId],
                        ], $userId);
                    } elseif ($diff > 0) {
                        $vs->createVoucher([
                            'voucher_type' => VoucherMaster::TYPE_JOURNAL,
                            'date' => now()->format('Y-m-d'),
                            'status' => VoucherMaster::STATUS_POSTED,
                            'party_type' => Customer::class,
                            'party_id' => $custId,
                            'remarks' => "Reconciliation Adjustment for {$cust->customer_name}",
                        ], [
                            ['account_id' => $revId, 'debit' => $diff, 'credit' => 0, 'narration' => 'Reconciliation adjustment'],
                            ['account_id' => $arId,  'debit' => 0, 'credit' => $diff, 'narration' => 'Reconciliation adjustment'],
                        ], $userId);
                    } else {
                        $inc = abs($diff);
                        $vs->createVoucher([
                            'voucher_type' => VoucherMaster::TYPE_JOURNAL,
                            'date' => now()->format('Y-m-d'),
                            'status' => VoucherMaster::STATUS_POSTED,
                            'party_type' => Customer::class,
                            'party_id' => $custId,
                            'remarks' => "Reconciliation Adjustment for {$cust->customer_name}",
                        ], [
                            ['account_id' => $arId,  'debit' => $inc, 'credit' => 0, 'narration' => 'Reconciliation adjustment'],
                            ['account_id' => $revId, 'debit' => 0, 'credit' => $inc, 'narration' => 'Reconciliation adjustment'],
                        ], $userId);
                    }
                }

                $newBal = round((float) $bal->getCustomerBalance($custId), 2);
                $lastCl = CustomerLedger::where('customer_id', $custId)->orderByDesc('id')->first();
                $prevLedger = $lastCl ? (float) $lastCl->closing_balance : (float) $cust->opening_balance;

                if (abs($prevLedger - $newBal) > 0.01 || abs($diff) > 0.01) {
                    CustomerLedger::create([
                        'customer_id' => $custId,
                        'admin_or_user_id' => $userId,
                        'previous_balance' => $prevLedger,
                        'opening_balance' => 0,
                        'closing_balance' => $newBal,
                        'description' => $mode === 'receipt' ? 'Reconciliation Receipt' : 'Reconciliation Adjustment (Verified Balance)',
                    ]);
                }

                $cust->previous_balance = $newBal;
                $cust->save();

                $applied[] = "{$cust->customer_name}: Rs. {$current} -> Rs. {$newBal}";
            }
        });

        if (empty($applied)) {
            return back()->with('error', 'No customers were selected.');
        }

        return back()->with('success', 'Applied successfully: ' . implode(' | ', $applied));
    }
}
