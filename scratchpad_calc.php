<?php
require __DIR__.'/vendor/autoload.php';
$app = require_once __DIR__.'/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

use Illuminate\Support\Facades\DB;
use App\Models\Account;
use App\Models\Product;

$cashBank = Account::whereHas('head', fn($q)=>$q->whereIn('name',['Cash','Bank']))->where('status',1)->get();
$totalCashBank = $cashBank->sum('current_balance');

$recv = DB::table('journal_entries')
  ->where('party_type','App\\Models\\Customer')
  ->selectRaw('COALESCE(SUM(debit)-SUM(credit),0) total')->value('total') ?? 0;

$apId = app(\App\Services\BalanceService::class)->getAccountsPayableId();
$pay = DB::table('journal_entries')
  ->where('party_type','App\\Models\\Vendor')
  ->where('account_id',$apId)
  ->selectRaw('COALESCE(SUM(credit)-SUM(debit),0) total')->value('total') ?? 0;

$recvAR = DB::table('journal_entries')
  ->where('party_type','App\\Models\\Customer')
  ->where('account_id', 2)
  ->selectRaw('COALESCE(SUM(debit)-SUM(credit),0) total')->value('total') ?? 0;

echo "totalCashAndBankBalance = ".number_format($totalCashBank,2)."\n";
echo "totalReceivables (all customer JE) = ".number_format($recv,2)."\n";
echo "totalReceivables (AR account only) = ".number_format($recvAR,2)."\n";
echo "totalPayables = ".number_format($pay,2)."\n";
echo "liquid (current) = ".number_format($recv+$totalCashBank-$pay,2)."\n";
echo "liquid (AR-only) = ".number_format($recvAR+$totalCashBank-$pay,2)."\n";

// stock
$reportingCtrl = app(\App\Http\Controllers\ReportingController::class);
$allProducts = Product::with(['warehouseStocks'])->get();
$totalStockValue = 0;
$neg = 0; $zeroPrice=0;
foreach ($allProducts as $p) {
    $decoded = is_string($p->color) ? json_decode($p->color,true) : $p->color;
    $hasVariants = (is_array($decoded) && count($decoded)>0 && isset($decoded[0]['name']));
    if ($hasVariants) {
        $variants = $reportingCtrl->getVariantStockBalances($p,'all');
        foreach ($variants as $idx => $v) {
            $vPieces = (float)($v['stock'] ?? 0);
            if ($vPieces <= 0) continue;
            $rawV = $decoded[$idx] ?? [];
            $vPrice = (float)($rawV['purch_price'] ?? $p->purchase_price_per_piece);
            if ($vPrice <= 0) $vPrice = (float)$p->purchase_price_per_piece;
            if ($vPrice <= 0) $zeroPrice++;
            $totalStockValue += ($vPieces * $vPrice);
        }
    } else {
        $dashPrice = ($p->size_mode === 'by_size')
            ? ((float)($p->pieces_per_m2 ?? 0)*(float)($p->purchase_price_per_m2 ?? 0))
            : (float)($p->purchase_price_per_piece ?? 0);
        $whTotalPieces = (float)$p->warehouseStocks->sum('total_pieces');
        if ($dashPrice <=0 && $whTotalPieces>0) $zeroPrice++;
        $totalStockValue += ($whTotalPieces * $dashPrice);
    }
}
echo "totalStockValue = ".number_format($totalStockValue,2)."\n";
echo "products with zero price but stock = ".$zeroPrice."\n";
echo "products count = ".$allProducts->count()."\n";

// stock negative check
$negStock = DB::table('warehouse_stocks')->where('total_pieces','<',0)->count();
echo "negative stock rows = ".$negStock."\n";

// cash/bank accounts detail
echo "\nCash/Bank accounts:\n";
foreach ($cashBank as $a) echo "  {$a->id} {$a->title} balance={$a->current_balance} status={$a->status}\n";
echo "sum current_balance = ".$cashBank->sum('current_balance')."\n";
echo "sum of account balances (cash/bank) via JE? \n";

// journal sums by account for cash/bank
$jeCash = DB::table('journal_entries')->whereIn('account_id',$cashBank->pluck('id'))->selectRaw('COALESCE(SUM(debit)-SUM(credit),0) bal')->value('bal');
echo "JE net for cash/bank accounts = ".number_format($jeCash,2)."\n";
