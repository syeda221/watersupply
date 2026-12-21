@extends('admin_panel.layout.app')

@section('content')
<div class="container-fluid py-4">
    <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
        <div>
            <h4 class="fw-bold mb-0">Customer Dues &amp; Business Value — Reconciliation Preview</h4>
            <small class="text-muted">Apply karne se pehle har customer ka settlement amount aur projected Business Value yahan dekhein.</small>
        </div>
        <a href="{{ route('home') }}" class="btn btn-outline-secondary btn-sm">Back to Dashboard</a>
    </div>

    @if(session('success'))
        <div class="alert alert-success">{{ session('success') }}</div>
    @endif
    @if(session('error'))
        <div class="alert alert-danger">{{ session('error') }}</div>
    @endif

    <div class="row g-3 mb-4">
        <div class="col-md-3">
            <div class="card border-0 shadow-sm p-3">
                <div class="small text-muted fw-bold">CURRENT BUSINESS VALUE</div>
                <div class="fs-4 fw-bold text-secondary">Rs. {{ number_format($currentBizVal, 0) }}</div>
                <div class="small text-muted">AR: {{ number_format($currentAR, 0) }} | Cash: {{ number_format($currentCashBank, 0) }}</div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="card border-0 shadow-sm p-3 border-start border-4 border-primary">
                <div class="small text-muted fw-bold">PROJECTED BUSINESS VALUE</div>
                <div class="fs-4 fw-bold text-primary" id="projBizVal">Rs. {{ number_format($currentBizVal, 0) }}</div>
                <div class="small text-muted" id="projBizDiff">Change: Rs. 0</div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="card border-0 shadow-sm p-3 border-start border-4 border-success">
                <div class="small text-muted fw-bold">PROJECTED CUSTOMER DUES (AR)</div>
                <div class="fs-4 fw-bold text-success" id="projAR">Rs. {{ number_format($currentAR, 0) }}</div>
                <div class="small text-muted" id="projARSettle">Total Settlement: Rs. 0</div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="card border-0 shadow-sm p-3 border-start border-4 border-info">
                <div class="small text-muted fw-bold">PROJECTED CASH &amp; BANK</div>
                <div class="fs-4 fw-bold text-info" id="projCash">Rs. {{ number_format($currentCashBank, 0) }}</div>
                <div class="small text-muted">Vendor Dues: {{ number_format($currentAP, 0) }} | Stock: {{ number_format($stockValue, 0) }}</div>
            </div>
        </div>
    </div>

    <form method="POST" action="{{ route('reconcile.preview.apply') }}" onsubmit="return confirm('Selected customer balances ko apply karna chahte hain?');">
        @csrf
        <div class="card border-0 shadow-sm">
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead class="table-light">
                        <tr>
                            <th style="width:50px;">Apply</th>
                            <th>Customer</th>
                            <th class="text-end">System (JE) Balance</th>
                            <th class="text-end">Khata (Ledger)</th>
                            <th style="width:170px;" class="text-end">New Target Balance</th>
                            <th class="text-end">Settlement / Diff</th>
                            <th style="width:200px;">Action Type</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($customers as $i => $c)
                            <tr class="{{ $c['is_suggested'] ? 'table-warning' : '' }}" data-row="{{ $i }}" data-current="{{ $c['je_balance'] }}">
                                <td>
                                    <input type="checkbox"
                                           class="form-check-input row-apply"
                                           name="rows[{{ $i }}][apply]"
                                           value="1"
                                           {{ $c['is_suggested'] && abs($c['je_balance'] - $c['target_balance']) > 0.01 ? 'checked' : '' }}>
                                    <input type="hidden" name="rows[{{ $i }}][customer_id]" value="{{ $c['id'] }}">
                                </td>
                                <td>
                                    <strong>{{ $c['name'] }}</strong>
                                    <span class="text-muted small">#{{ $c['id'] }}</span>
                                </td>
                                <td class="text-end">Rs. {{ number_format($c['je_balance'], 2) }}</td>
                                <td class="text-end text-muted">Rs. {{ number_format($c['ledger_balance'], 2) }}</td>
                                <td>
                                    <input type="number"
                                           step="0.01"
                                           class="form-control form-control-sm text-end row-target"
                                           name="rows[{{ $i }}][target_balance]"
                                           value="{{ number_format($c['target_balance'], 2, '.', '') }}">
                                </td>
                                <td class="text-end fw-bold row-diff">Rs. 0.00</td>
                                <td>
                                    <select class="form-select form-select-sm row-mode" name="rows[{{ $i }}][mode]">
                                        <option value="adjust">Adjustment Only (No Cash Change)</option>
                                        <option value="receipt">Cash Received (Add to Cash in Hand)</option>
                                    </select>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <div class="card-footer bg-white d-flex justify-content-between align-items-center py-3">
                <span class="text-muted small">Tip: Agar kisi customer ne payment cash de di hai, to uske dropdown mein <strong>Cash Received</strong> select karein.</span>
                <button type="submit" class="btn btn-primary fw-bold px-4">Apply Selected Adjustments</button>
            </div>
        </div>
    </form>
</div>

<script>
(function () {
    const baseAR = {{ $currentAR }};
    const baseCash = {{ $currentCashBank }};
    const baseAP = {{ $currentAP }};
    const baseStock = {{ $stockValue }};
    const baseBiz = {{ $currentBizVal }};

    function fmt(n) {
        return 'Rs. ' + Math.round(n).toLocaleString('en-US');
    }

    function recalc() {
        let arDelta = 0;
        let cashDelta = 0;
        let totalSettle = 0;

        document.querySelectorAll('tbody tr[data-row]').forEach(tr => {
            const cur = parseFloat(tr.dataset.current) || 0;
            const target = parseFloat(tr.querySelector('.row-target').value) || 0;
            const apply = tr.querySelector('.row-apply').checked;
            const mode = tr.querySelector('.row-mode').value;
            const diff = cur - target; // positive = AR decreases

            const diffCell = tr.querySelector('.row-diff');
            diffCell.textContent = (diff >= 0 ? '−' : '+') + 'Rs. ' + Math.abs(diff).toFixed(2);
            diffCell.className = 'text-end fw-bold row-diff ' + (diff > 0.01 ? 'text-danger' : (diff < -0.01 ? 'text-success' : 'text-muted'));

            if (apply && Math.abs(diff) > 0.01) {
                arDelta -= diff;
                totalSettle += diff;
                if (mode === 'receipt' && diff > 0) {
                    cashDelta += diff;
                }
            }
        });

        const newAR = baseAR + arDelta;
        const newCash = baseCash + cashDelta;
        const newBiz = newAR + newCash - baseAP + baseStock;
        const bizDiff = newBiz - baseBiz;

        document.getElementById('projAR').textContent = fmt(newAR);
        document.getElementById('projARSettle').textContent = 'Total Settlement: ' + fmt(totalSettle);
        document.getElementById('projCash').textContent = fmt(newCash);
        document.getElementById('projBizVal').textContent = fmt(newBiz);
        document.getElementById('projBizDiff').textContent = 'Change: ' + (bizDiff >= 0 ? '+' : '−') + fmt(Math.abs(bizDiff));
    }

    document.querySelectorAll('.row-apply, .row-target, .row-mode').forEach(el => {
        el.addEventListener('change', recalc);
        el.addEventListener('input', recalc);
    });
    recalc();
})();
</script>
@endsection
