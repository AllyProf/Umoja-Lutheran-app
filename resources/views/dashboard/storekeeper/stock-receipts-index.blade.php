@extends('dashboard.layouts.app')

@section('content')
@php
    $stats = $stats ?? ['today' => 0, 'month' => 0, 'total' => 0];
@endphp

<div class="app-title">
    <div>
        <h1><i class="fa fa-inbox"></i> Stock received</h1>
        <p>Goods that entered the main store from purchase list or LPO</p>
    </div>
    <ul class="app-breadcrumb breadcrumb mb-0">
        <li class="breadcrumb-item"><i class="fa fa-home fa-lg"></i></li>
        <li class="breadcrumb-item"><a href="{{ route('storekeeper.dashboard') }}">Dashboard</a></li>
        <li class="breadcrumb-item active">Stock receipts</li>
    </ul>
</div>

<div class="row sr-stat-row">
    <div class="col-6 col-md-3 mb-3">
        <div class="sr-stat">
            <div class="sr-stat-label">Today</div>
            <div class="sr-stat-value">{{ number_format($stats['today']) }}</div>
        </div>
    </div>
    <div class="col-6 col-md-3 mb-3">
        <div class="sr-stat">
            <div class="sr-stat-label">This month</div>
            <div class="sr-stat-value">{{ number_format($stats['month']) }}</div>
        </div>
    </div>
    <div class="col-6 col-md-3 mb-3">
        <div class="sr-stat">
            <div class="sr-stat-label">All receipts</div>
            <div class="sr-stat-value">{{ number_format($stats['total']) }}</div>
        </div>
    </div>
    <div class="col-6 col-md-3 mb-3">
        <a href="{{ route('storekeeper.stock-receipts.create') }}" class="sr-stat sr-stat-link is-action">
            <div class="sr-stat-label">Receive stock</div>
            <div class="sr-stat-value sr-stat-cta">Open →</div>
        </a>
    </div>
</div>

<div class="tile border-0 shadow-sm sr-panel">
    <div class="sr-toolbar">
        <form method="GET" action="{{ route('storekeeper.stock-receipts.index') }}" class="sr-search-wrap" id="srSearchForm">
            <i class="fa fa-search sr-search-icon"></i>
            <input
                type="search"
                name="search"
                id="srSearchInput"
                class="form-control sr-search-input"
                placeholder="Search product or supplier…"
                value="{{ request('search') }}"
                autocomplete="off"
            >
            @if(request('search'))
                <a href="{{ route('storekeeper.stock-receipts.index') }}" class="sr-search-clear" title="Clear">
                    <i class="fa fa-times"></i>
                </a>
            @endif
        </form>
        <a href="{{ route('storekeeper.stock-receipts.create') }}" class="btn btn-success btn-sm">
            <i class="fa fa-plus"></i> Receive stock
        </a>
    </div>

    @if($stockReceipts->count() > 0)
        <div class="sr-results-meta">
            Showing <strong>{{ $stockReceipts->count() }}</strong> of <strong>{{ $stockReceipts->total() }}</strong> receipts
            @if(request('search'))
                <span class="sr-results-query">for “{{ request('search') }}”</span>
            @endif
        </div>

        <div class="sr-list">
            @foreach($stockReceipts as $receipt)
                @php
                    $productName = $receipt->product->name ?? 'Item';
                    $variantName = trim((string) ($receipt->productVariant->variant_name ?? ''));
                    $skip = ['', 'standard', 'std', 'default', 'n/a', 'na', '-'];
                    $title = ($variantName !== '' && !in_array(strtolower($variantName), $skip, true))
                        ? $variantName
                        : $productName;
                    $unit = $receipt->productVariant->receiving_unit
                        ?? $receipt->productVariant->purchasing_unit
                        ?? 'pcs';
                    $qty = (float) ($receipt->quantity_received_packages ?? 0);
                    $buy = (float) ($receipt->buying_price_per_bottle ?? 0);
                    $lineCost = $qty * $buy;
                    $notes = (string) ($receipt->notes ?? '');
                    if (stripos($notes, 'purchase list') !== false) {
                        $source = 'Purchase list';
                        $sourceClass = 'is-list';
                    } elseif (stripos($notes, 'LPO') !== false) {
                        $source = 'LPO';
                        $sourceClass = 'is-lpo';
                    } else {
                        $source = 'Manual';
                        $sourceClass = 'is-manual';
                    }
                @endphp
                <div class="sr-row">
                    <div class="sr-row-main">
                        <div class="sr-row-top">
                            <h5 class="sr-row-title">{{ $title }}</h5>
                            <span class="sr-source {{ $sourceClass }}">{{ $source }}</span>
                        </div>
                        <div class="sr-row-meta">
                            <span><i class="fa fa-calendar"></i> {{ optional($receipt->received_date)->format('d M Y') }}</span>
                            <span><i class="fa fa-truck"></i> {{ $receipt->supplier->name ?? '—' }}</span>
                            <span><i class="fa fa-user"></i> {{ $receipt->receivedBy->name ?? '—' }}</span>
                        </div>
                    </div>
                    <div class="sr-row-qty">
                        <div class="sr-label">Received</div>
                        <div class="sr-value">{{ rtrim(rtrim(number_format($qty, 2, '.', ''), '0'), '.') }} {{ $unit }}</div>
                    </div>
                    <div class="sr-row-cost">
                        <div class="sr-label">Unit cost</div>
                        <div class="sr-value">{{ number_format($buy, 0) }} TZS</div>
                        <div class="sr-sub">Total {{ number_format($lineCost, 0) }} TZS</div>
                    </div>
                    <div class="sr-row-action">
                        <a href="{{ route('storekeeper.stock-receipts.download', $receipt->id) }}"
                           target="_blank"
                           class="btn btn-sm btn-outline-secondary"
                           title="Download">
                            <i class="fa fa-download"></i>
                        </a>
                    </div>
                </div>
            @endforeach
        </div>

        <div class="d-flex justify-content-center mt-3">
            @include('dashboard.partials.bootstrap-pagination', ['paginator' => $stockReceipts])
        </div>
    @else
        <div class="sr-empty">
            <i class="fa fa-inbox"></i>
            <h3>No stock received yet</h3>
            <p>Receive items from an approved purchase list or LPO.</p>
            <a href="{{ route('storekeeper.stock-receipts.create') }}" class="btn btn-success rounded-pill px-4">
                <i class="fa fa-plus"></i> Receive stock
            </a>
        </div>
    @endif
</div>

<style>
    .sr-stat-row { margin-top: 2px; }
    .sr-stat {
        background: #fff;
        border: 1px solid #eeeeee;
        border-top: 4px solid #8B0000;
        padding: 16px 18px 18px;
        height: 100%;
    }
    .sr-stat.is-action { border-top-color: #8B0000; }
    a.sr-stat-link {
        display: block;
        text-decoration: none !important;
        color: inherit;
        transition: box-shadow .15s ease, transform .15s ease;
    }
    a.sr-stat-link:hover {
        color: inherit;
        box-shadow: 0 6px 18px rgba(16, 24, 40, .08);
        transform: translateY(-1px);
    }
    .sr-stat-label {
        font-size: .72rem;
        text-transform: uppercase;
        letter-spacing: .06em;
        color: #111;
        font-weight: 700;
        margin-bottom: 8px;
    }
    .sr-stat-value {
        font-size: 1.65rem;
        font-weight: 700;
        line-height: 1;
        color: #111;
        margin: 0;
    }
    .sr-stat-cta { font-size: 1.15rem; color: #8B0000; }

    .sr-panel { border-radius: 0; padding: 18px; }
    .sr-toolbar {
        display: flex;
        flex-wrap: wrap;
        gap: 12px;
        align-items: center;
        justify-content: space-between;
        margin-bottom: 16px;
        padding-bottom: 14px;
        border-bottom: 1px solid #eee;
    }
    .sr-search-wrap {
        position: relative;
        flex: 1 1 260px;
        max-width: 420px;
        margin: 0;
    }
    .sr-search-icon {
        position: absolute;
        left: 14px;
        top: 50%;
        transform: translateY(-50%);
        color: #888;
        pointer-events: none;
    }
    .sr-search-input {
        height: 42px;
        padding-left: 40px;
        padding-right: 40px;
        border: 1px solid #ddd;
        border-radius: 0;
    }
    .sr-search-input:focus {
        border-color: #8B0000;
        box-shadow: 0 0 0 2px rgba(139, 0, 0, .12);
    }
    .sr-search-clear {
        position: absolute;
        right: 10px;
        top: 50%;
        transform: translateY(-50%);
        color: #777;
        width: 28px;
        text-align: center;
    }
    .sr-results-meta {
        font-size: .85rem;
        color: #666;
        margin-bottom: 12px;
    }
    .sr-results-query { color: #8B0000; font-weight: 600; }

    .sr-list { display: flex; flex-direction: column; gap: 10px; }
    .sr-row {
        display: grid;
        grid-template-columns: minmax(0, 1.6fr) 140px 150px 56px;
        gap: 12px;
        align-items: center;
        background: #fff;
        border: 1px solid #eeeeee;
        border-left: 4px solid #8B0000;
        padding: 14px 16px;
    }
    .sr-row-title {
        font-size: 1rem;
        font-weight: 700;
        color: #8B0000;
        margin: 0 0 6px;
        line-height: 1.25;
    }
    .sr-row-top {
        display: flex;
        flex-wrap: wrap;
        gap: 8px;
        align-items: center;
    }
    .sr-source {
        font-size: .65rem;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: .04em;
        padding: 3px 8px;
    }
    .sr-source.is-list { background: #e8f7ee; color: #1b7a3d; }
    .sr-source.is-lpo { background: #fff4e0; color: #9a6700; }
    .sr-source.is-manual { background: #f0f0f0; color: #555; }
    .sr-row-meta {
        display: flex;
        flex-wrap: wrap;
        gap: 12px;
        color: #777;
        font-size: .8rem;
    }
    .sr-row-meta .fa { margin-right: 4px; }
    .sr-label {
        font-size: .65rem;
        text-transform: uppercase;
        letter-spacing: .04em;
        font-weight: 700;
        color: #888;
        margin-bottom: 2px;
    }
    .sr-value { font-weight: 700; color: #111; }
    .sr-sub { font-size: .75rem; color: #777; margin-top: 2px; }
    .sr-row-action { text-align: right; }

    .sr-empty {
        text-align: center;
        padding: 48px 16px;
        color: #666;
    }
    .sr-empty .fa {
        font-size: 2.2rem;
        margin-bottom: 12px;
        color: #bbb;
        display: block;
    }
    .sr-empty h3 {
        font-size: 1.15rem;
        font-weight: 700;
        color: #222;
        margin-bottom: 6px;
    }

    @media (max-width: 900px) {
        .sr-row {
            grid-template-columns: 1fr 1fr;
        }
        .sr-row-main { grid-column: 1 / -1; }
        .sr-row-action { grid-column: 1 / -1; text-align: left; }
    }
</style>
@endsection

@section('scripts')
<script>
(function () {
    const input = document.getElementById('srSearchInput');
    const form = document.getElementById('srSearchForm');
    if (!input || !form) return;

    let timer = null;
    input.addEventListener('input', function () {
        clearTimeout(timer);
        timer = setTimeout(function () {
            form.submit();
        }, 400);
    });
    input.addEventListener('keydown', function (e) {
        if (e.key === 'Enter') {
            e.preventDefault();
            clearTimeout(timer);
            form.submit();
        }
    });
})();
</script>
@endsection
