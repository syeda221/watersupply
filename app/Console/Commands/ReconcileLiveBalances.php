<?php

namespace App\Console\Commands;

use App\Http\Controllers\ReportingController;
use App\Models\Account;
use App\Models\Customer;
use App\Models\CustomerLedger;
use App\Models\JournalEntry;
use App\Models\Product;
use App\Models\Vendor;
use App\Models\VendorLedger;
use App\Models\VoucherMaster;
use App\Services\BalanceService;
use Illuminate\Console\Command;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ReconcileLiveBalances extends Command
{
    protected $signature = 'reconcile:live-balances
        {--apply : Commit safe fixes inside a database transaction (default is dry-run audit only)}
        {--sync-accounts : Also reset accounts.current_balance to opening_balance + SUM(journal_entries)}
        {--sync-ledgers : Also append reconciliation rows in vendor_ledgers when out of sync with journal_entries}
        {--sync-warehouse : Also sync warehouse_stocks.total_pieces to match stock_movements for clean products}';

    protected $description = 'Audit and safely reconcile Customer AR change-return JEs, party ledgers, accounts, and warehouse stocks';

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $this->info($apply ? '=== LIVE RECONCILIATION MODE (--apply) ===' : '=== DRY-RUN AUDIT MODE (no DB changes) ===');

        $runner = function () use ($apply): void {
            $this->reconcileChangeReturnedCustomerJEs($apply);
            $this->auditPartyLedgers($apply, (bool) $this->option('sync-ledgers'));
            $this->auditUnbalancedVouchers();
            $this->auditAndSyncAccounts($apply, (bool) $this->option('sync-accounts'));
            $this->auditAndSyncWarehouseStock($apply, (bool) $this->option('sync-warehouse'));
        };

        if ($apply) {
            DB::transaction($runner);
            $this->info("\nCommitted reconciliation inside database transaction.");
        } else {
            $runner();
            $this->comment("\nDry-run complete. Re-run with --apply (plus optional flags) to persist changes.");
        }

        return self::SUCCESS;
    }

    /**
     * Detach Customer party tagging from "Change returned to customer" journal lines.
     * Note: Cash/Bank credit amounts stay intact; only erroneous AR subledger credit is removed.
     */
    private function reconcileChangeReturnedCustomerJEs(bool $apply): void
    {
        $this->line("\n[1] Checking bogus 'Change returned to customer' Customer Journal Entries...");

        $bogusEntries = JournalEntry::where('party_type', Customer::class)
            ->where('description', 'like', 'Change returned to customer%')
            ->get();

        if ($bogusEntries->isEmpty()) {
            $this->info('  OK: No bogus Change Returned Customer JEs found.');
            return;
        }

        $totalCredits = (float) $bogusEntries->sum(fn ($je) => $je->credit - $je->debit);
        $beforeAR = (float) JournalEntry::where('party_type', Customer::class)
            ->selectRaw('COALESCE(SUM(debit - credit), 0) as bal')
            ->value('bal');

        $byCustomer = $bogusEntries->groupBy('party_id');
        foreach ($byCustomer as $customerId => $rows) {
            $cust = Customer::find($customerId);
            $amt = (float) $rows->sum(fn ($je) => $je->credit - $je->debit);
            $name = $cust ? $cust->customer_name : 'Unknown';
            $this->warn(sprintf('  - Customer #%s (%s): %d JEs, bogus credit = Rs. %.2f', (string) $customerId, $name, $rows->count(), $amt));
        }

        $this->line(sprintf('  Summary: %d JEs | Total AR suppressed = Rs. %.2f | AR Before = Rs. %.2f -> Projected AR After = Rs. %.2f',
            $bogusEntries->count(), $totalCredits, $beforeAR, $beforeAR + $totalCredits));

        if (! $apply) {
            return;
        }

        $affectedCustomerIds = $bogusEntries->pluck('party_id')->filter()->unique()->values();
        JournalEntry::whereIn('id', $bogusEntries->pluck('id'))
            ->update(['party_type' => null, 'party_id' => null]);

        $balanceService = app(BalanceService::class);
        foreach ($affectedCustomerIds as $customerId) {
            $cust = Customer::find($customerId);
            if ($cust) {
                $cust->previous_balance = $balanceService->getCustomerBalance((int) $customerId);
                $cust->save();
            }
        }

        $this->info("  FIXED: Cleared party tags on {$bogusEntries->count()} JEs and refreshed {$affectedCustomerIds->count()} customer balances.");
    }

    /**
     * Compare CustomerLedger and VendorLedger closing balances against Journal Entries.
     */
    private function auditPartyLedgers(bool $apply, bool $syncVendorLedgers): void
    {
        $this->line("\n[2] Auditing Customer & Vendor Ledgers vs Journal Entries...");

        $custDiffs = 0;
        foreach (Customer::all() as $cust) {
            $jeBal = (float) JournalEntry::where('party_type', Customer::class)
                ->where('party_id', $cust->id)
                ->selectRaw('COALESCE(SUM(debit - credit), 0) as b')
                ->value('b');
            $last = CustomerLedger::where('customer_id', $cust->id)->orderByDesc('id')->first();
            $clBal = $last ? (float) $last->closing_balance : (float) $cust->opening_balance;

            if (abs($jeBal - $clBal) > 0.01) {
                $custDiffs++;
                $this->warn(sprintf('  - Customer #%d (%s): JE=Rs. %.2f | CustomerLedger=Rs. %.2f | Diff=Rs. %.2f',
                    $cust->id, $cust->customer_name, $jeBal, $clBal, $clBal - $jeBal));
            }
        }
        if ($custDiffs === 0) {
            $this->info('  OK: All CustomerLedgers match Journal Entries.');
        }

        $vendDiffs = 0;
        foreach (Vendor::all() as $vend) {
            $jeBal = (float) JournalEntry::where('party_type', Vendor::class)
                ->where('party_id', $vend->id)
                ->selectRaw('COALESCE(SUM(credit - debit), 0) as b')
                ->value('b');
            $last = VendorLedger::where('vendor_id', $vend->id)->orderByDesc('id')->first();
            $vlBal = $last ? (float) $last->closing_balance : (float) $vend->opening_balance;

            if (abs($jeBal - $vlBal) > 0.01) {
                $vendDiffs++;
                $this->warn(sprintf('  - Vendor #%d (%s): JE=Rs. %.2f | VendorLedger=Rs. %.2f | Diff=Rs. %.2f',
                    $vend->id, $vend->name, $jeBal, $vlBal, $vlBal - $jeBal));

                if ($apply && $syncVendorLedgers) {
                    VendorLedger::create([
                        'vendor_id' => $vend->id,
                        'admin_or_user_id' => 1,
                        'opening_balance' => 0,
                        'previous_balance' => $vlBal,
                        'closing_balance' => $jeBal,
                    ]);
                    $this->info("    -> Appended VendorLedger sync row for Vendor #{$vend->id} -> Rs. {$jeBal}");
                }
            }
        }
        if ($vendDiffs === 0) {
            $this->info('  OK: All VendorLedgers match Journal Entries.');
        }
    }

    /**
     * Report any VoucherMaster whose Journal Entries do not balance (Dr != Cr).
     */
    private function auditUnbalancedVouchers(): void
    {
        $this->line("\n[3] Auditing VoucherMaster Journal Entries for imbalance...");

        $unbalanced = JournalEntry::where('source_type', VoucherMaster::class)
            ->groupBy('source_id')
            ->selectRaw('source_id, SUM(debit) as dr, SUM(credit) as cr, SUM(debit - credit) as diff')
            ->havingRaw('ABS(SUM(debit - credit)) > 0.01')
            ->get();

        if ($unbalanced->isEmpty()) {
            $this->info('  OK: All VoucherMaster JEs are balanced.');
            return;
        }

        foreach ($unbalanced as $row) {
            $vm = VoucherMaster::find($row->source_id);
            $vNo = $vm ? $vm->voucher_no : 'DELETED_VM';
            $this->error(sprintf('  - VM#%d (%s): Dr=%.2f, Cr=%.2f, Diff=%.2f (Requires manual review)',
                $row->source_id, $vNo, $row->dr, $row->cr, $row->diff));
        }
    }

    /**
     * Compare accounts.current_balance against opening_balance + SUM(debit - credit).
     */
    private function auditAndSyncAccounts(bool $apply, bool $syncAccounts): void
    {
        $this->line("\n[4] Auditing Accounts (current_balance vs opening + JEs)...");

        foreach (Account::all() as $acc) {
            $jeNet = (float) JournalEntry::where('account_id', $acc->id)
                ->selectRaw('COALESCE(SUM(debit - credit), 0) as net')
                ->value('net');
            $expected = round((float) $acc->opening_balance + $jeNet, 2);
            $stored = round((float) $acc->current_balance, 2);

            if (abs($stored - $expected) > 0.01) {
                $this->warn(sprintf('  - Acc#%d (%s): Stored=%.2f | Expected=%.2f | Diff=%.2f',
                    $acc->id, $acc->title, $stored, $expected, $stored - $expected));

                if ($apply && $syncAccounts) {
                    $acc->current_balance = $expected;
                    $acc->save();
                    $this->info("    -> Synced Acc#{$acc->id} current_balance to {$expected}");
                }
            }
        }

        if ($syncAccounts && ! $apply) {
            $this->comment('  Note: --sync-accounts requires --apply and should be verified against physical Cash/Bank.');
        }
    }

    /**
     * Compare warehouse_stocks.total_pieces vs stock_movements net sum and fetchItemStock().
     */
    private function auditAndSyncWarehouseStock(bool $apply, bool $syncWarehouse): void
    {
        $this->line("\n[5] Auditing Warehouse Stocks vs Stock Movements & Item Stock Report...");

        $rep = app(ReportingController::class);
        $stockRes = $rep->fetchItemStock(new Request())->getData(true);
        $reportByProduct = collect($stockRes['data'] ?? [])->groupBy('id');

        foreach (Product::with('warehouseStocks')->get() as $product) {
            $whSum = round((float) $product->warehouseStocks->sum('total_pieces'), 4);
            $mvSum = round((float) DB::table('stock_movements')
                ->where('product_id', $product->id)
                ->selectRaw("COALESCE(SUM(CASE WHEN type = 'out' THEN -ABS(qty) ELSE qty END), 0) as net_qty")
                ->value('net_qty'), 4);
            $repBal = round((float) ($reportByProduct->get($product->id)?->sum('balance') ?? 0), 4);

            $whVsMv = round($whSum - $mvSum, 4);
            $mvVsRep = round($mvSum - $repBal, 4);

            if (abs($whVsMv) > 0.01 || abs($mvVsRep) > 0.01) {
                $this->warn(sprintf('  - Prod#%d (%s): WH=%.2f | Movements=%.2f | Report=%.2f',
                    $product->id, $product->item_name, $whSum, $mvSum, $repBal));

                // Only auto-sync warehouse_stocks when Report == Movements (clean, non-orphaned variant history)
                if ($apply && $syncWarehouse && abs($mvVsRep) <= 0.01 && abs($whVsMv) > 0.01 && $product->warehouseStocks->count() === 1) {
                    $ws = $product->warehouseStocks->first();
                    $ppb = (float) ($product->pieces_per_box ?: 1);
                    $ws->total_pieces = max(0, $mvSum);
                    $ws->quantity = round($ws->total_pieces / ($ppb > 0 ? $ppb : 1), 2);
                    $ws->save();
                    $this->info("    -> Synced Prod#{$product->id} warehouse_stocks.total_pieces to {$ws->total_pieces}");
                } elseif (abs($mvVsRep) > 0.01) {
                    $this->comment("    -> SKIPPED auto-sync for Prod#{$product->id}: Report != Movements (orphaned variant history requires manual review).");
                }
            }
        }
    }
}
