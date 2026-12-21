<?php

namespace App\Services;

use App\Models\VoucherMaster;
use App\Models\VoucherDetail;
use Illuminate\Support\Facades\DB;
use App\Services\JournalEntryService;

class VoucherService
{
    protected $journalService;

    public function __construct(JournalEntryService $journalService)
    {
        $this->journalService = $journalService;
    }

    /**
     * Create a new Voucher with details and optionally post it immediately.
     */
    public function createVoucher(array $data, array $lines, $user_id = null)
    {
        return DB::transaction(function () use ($data, $lines, $user_id) {
            
            // 1. Create Header
            $voucher = VoucherMaster::create([
                'voucher_type' => $data['voucher_type'],
                'voucher_no' => $this->generateVoucherNo($data['voucher_type']),
                'date' => $data['date'],
                'status' => $data['status'] ?? VoucherMaster::STATUS_DRAFT,
                'party_type' => $data['party_type'] ?? null,
                'party_id' => $data['party_id'] ?? null,
                'remarks' => $data['remarks'] ?? null,
                'created_by' => $user_id,
                'fiscal_year' => $this->getCurrentFiscalYear()
            ]);

            $totalDebit = 0;
            $totalCredit = 0;

            // 2. Create Lines
            foreach ($lines as $line) {
                // Determine if this line is Debit or Credit based on type/amount
                // Expected Input format: ['account_id' => 1, 'debit' => 100, 'credit' => 0, 'narration' => '...']
                
                $debit = (float) ($line['debit'] ?? 0);
                $credit = (float) ($line['credit'] ?? 0);
                
                $totalDebit += $debit;
                $totalCredit += $credit;

                VoucherDetail::create([
                    'voucher_master_id' => $voucher->id,
                    'account_id' => $line['account_id'],
                    'debit' => $debit,
                    'credit' => $credit,
                    'narration' => $line['narration'] ?? null,
                ]);
            }

            // 3. Update Voucher Totals
            $voucher->total_amount = max($totalDebit, $totalCredit); // Usually they are equal
            $voucher->save();

            // 4. Validate Balance (if posting)
            if ($voucher->status === VoucherMaster::STATUS_POSTED) {
                if (abs($totalDebit - $totalCredit) > 0.05) { // Allow tiny floating point diff
                    throw new \Exception("Voucher is not balanced! Debit: $totalDebit, Credit: $totalCredit");
                }
                
                // 5. Post to Journal
                $this->postToJournal($voucher, $lines);
            }

            return $voucher;
        });
    }

    /**
     * Post an existing draft voucher to the General Ledger.
     */
    public function postVoucher(VoucherMaster $voucher)
    {
        if ($voucher->status === VoucherMaster::STATUS_POSTED) return;

        DB::transaction(function () use ($voucher) {
            // Re-validate balance
            $debits = $voucher->details()->sum('debit');
            $credits = $voucher->details()->sum('credit');
            
            if (abs($debits - $credits) > 0.05) {
                throw new \Exception("Cannot post unbalanced voucher.");
            }

            $voucher->status = VoucherMaster::STATUS_POSTED;
            $voucher->posted_at = now();
            $voucher->save();

            $this->postToJournal($voucher);
        });
    }

    /**
     * Convert Voucher Details into Journal Entries
     */
    private function postToJournal(VoucherMaster $voucher, array $rawLines = [])
    {
        $balanceService = app(\App\Services\BalanceService::class);
        $arId = (int) $balanceService->getAccountsReceivableId();
        $apId = (int) $balanceService->getAccountsPayableId();

        foreach ($voucher->details as $idx => $detail) {
            $rawLine = $rawLines[$idx] ?? null;

            // If caller specified explicit per-line party metadata (for multi-row vouchers), resolve that party
            if (is_array($rawLine) && array_key_exists('party_type', $rawLine)) {
                $lineParty = null;
                if (!empty($rawLine['party_type']) && !empty($rawLine['party_id'])) {
                    $partyClass = $rawLine['party_type'];
                    if (class_exists($partyClass)) {
                        $lineParty = $partyClass::find($rawLine['party_id']);
                    }
                }

                $this->journalService->recordEntry(
                    $voucher,
                    $detail->account_id,
                    $detail->debit,
                    $detail->credit,
                    $detail->narration ?? $voucher->remarks,
                    $voucher->date->format('Y-m-d'),
                    $lineParty
                );
                continue;
            }
            
            $includeParty = true;

            // Logic to prevent linking Customer/Vendor to Cash/Bank, Change Returned, or non-control accounts
            // Receipt: Dr Cash/Bank (No Party), Cr Change Returned Cash/Bank (No Party), Cr Receivable/Payable (Party)
            if ($voucher->voucher_type === VoucherMaster::TYPE_RECEIPT && $detail->debit > 0) {
                $includeParty = false;
            }
            
            // Payment: Dr Payable/Receivable (Party), Cr Cash/Bank (No Party)
            if ($voucher->voucher_type === VoucherMaster::TYPE_PAYMENT && $detail->credit > 0) {
                $includeParty = false;
            }

            // Enforce Control Account rule across ALL voucher types (Receipt, Payment, Journal):
            // Customers only attach to Accounts Receivable; Vendors only attach to Accounts Payable.
            if ($voucher->party_type) {
                if ($voucher->party_type === \App\Models\Customer::class && (int) $detail->account_id !== $arId) {
                    $includeParty = false;
                }
                
                if ($voucher->party_type === \App\Models\Vendor::class && (int) $detail->account_id !== $apId) {
                    $includeParty = false;
                }
            }

            $this->journalService->recordEntry(
                $voucher,
                $detail->account_id,
                $detail->debit,
                $detail->credit,
                $detail->narration ?? $voucher->remarks,
                $voucher->date->format('Y-m-d'),
                $includeParty ? $voucher->party : null
            );
        }
    }

    private function generateVoucherNo($type)
    {
        // Simple generation: Type-Year-Index
        // e.g. RV-2026-0005
        $prefix = strtoupper(substr($type, 0, 2)); // RV, PV, EX, JO
        if ($type == 'contra') $prefix = 'CT';
        if ($type == 'journal') $prefix = 'JV';
        
        $year = date('Y');
        
        // Find last voucher of this type in this year
        $lastVoucher = VoucherMaster::where('voucher_type', $type)
            ->where('voucher_no', 'like', "{$prefix}-{$year}-%")
            ->orderBy('id', 'desc')
            ->first();
            
        if ($lastVoucher) {
            // Extract number part (Last 4 digits)
            $parts = explode('-', $lastVoucher->voucher_no);
            $nextNum = (int)end($parts) + 1;
        } else {
            $nextNum = 1;
        }
        
        return sprintf('%s-%s-%04d', $prefix, $year, $nextNum);
    }
    
    private function getCurrentFiscalYear()
    {
        // TODO: helper
        return '2025-2026'; 
    }
}
