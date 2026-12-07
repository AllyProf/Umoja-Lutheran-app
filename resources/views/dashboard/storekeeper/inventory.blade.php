@extends('dashboard.layouts.app')

@section('content')
@php
    $viewMode = $viewMode ?? request('view', 'grid');
@endphp

<div class="app-title">
    <div>
        <h1><i class="fa fa-cubes"></i> Main store inventory</h1>
        <p>Live stock levels in the main store — search as you type</p>
    </div>
    <ul class="app-breadcrumb breadcrumb mb-0">
        <li class="breadcrumb-item"><i class="fa fa-home fa-lg"></i></li>
        <li class="breadcrumb-item"><a href="{{ route('storekeeper.dashboard') }}">Dashboard</a></li>
        <li class="breadcrumb-item">Inventory</li>
    </ul>
</div>

{{-- Snapshot --}}
<div class="row inv-stat-row">
    <div class="col-6 col-md-4 mb-3">
        <div class="inv-stat">
            <div class="inv-stat-label">Total products</div>
            <div class="inv-stat-value">{{ number_format($totalItems ?? $products->total()) }}</div>
        </div>
    </div>
    <div class="col-6 col-md-4 mb-3">
        <div class="inv-stat {{ ($lowStockCount ?? 0) > 0 ? 'is-warn' : '' }}">
            <div class="inv-stat-label">Low stock</div>
            <div class="inv-stat-value">{{ number_format($lowStockCount ?? 0) }}</div>
        </div>
    </div>
    <div class="col-12 col-md-4 mb-3">
        <a href="{{ route('storekeeper.stock-receipts.create') }}" class="inv-stat inv-stat-link is-action">
            <div class="inv-stat-label">Receive stock</div>
            <div class="inv-stat-value inv-stat-cta">Open →</div>
        </a>
    </div>
</div>

<div class="tile border-0 shadow-sm inv-panel">
    <div class="inv-toolbar">
        <div class="inv-search-wrap">
            <i class="fa fa-search inv-search-icon"></i>
            <input
                type="search"
                id="invSearchInput"
                class="form-control inv-search-input"
                placeholder="Type to search products…"
                value="{{ request('search') }}"
                autocomplete="off"
                autofocus
            >
            <button type="button" class="inv-search-clear {{ request('search') ? '' : 'd-none' }}" id="invSearchClear" title="Clear search">
                <i class="fa fa-times"></i>
            </button>
            <span class="inv-search-spinner d-none" id="invSearchSpinner">
                <i class="fa fa-spinner fa-spin"></i>
            </span>
        </div>

        <div class="inv-toolbar-actions">
            <a href="{{ route('storekeeper.stock-receipts.create') }}" class="btn btn-success btn-sm">
                <i class="fa fa-plus"></i> Receive
            </a>
            <div class="btn-group inv-view-toggle" role="group">
                <button type="button" class="btn btn-sm btn-outline-secondary {{ $viewMode !== 'list' ? 'active' : '' }}" id="btnGridView" title="Grid view">
                    <i class="fa fa-th-large"></i>
                </button>
                <button type="button" class="btn btn-sm btn-outline-secondary {{ $viewMode === 'list' ? 'active' : '' }}" id="btnListView" title="List view">
                    <i class="fa fa-list"></i>
                </button>
            </div>
        </div>
    </div>

    <div class="inv-filters">
        <span class="inv-filters-label">Category</span>
        <div class="inv-filter-chips" id="invCategoryChips">
            <a href="{{ route('storekeeper.inventory', array_filter(['search' => request('search'), 'view' => $viewMode !== 'grid' ? $viewMode : null])) }}"
               class="inv-chip {{ !request('category') ? 'is-active' : '' }}"
               data-category="">
                All
            </a>
            @foreach($categories as $cat)
                <a href="{{ route('storekeeper.inventory', array_filter(['category' => $cat, 'search' => request('search'), 'view' => $viewMode !== 'grid' ? $viewMode : null])) }}"
                   class="inv-chip {{ request('category') == $cat ? 'is-active' : '' }}"
                   data-category="{{ $cat }}">
                    {{ $cat === 'non_alcoholic_beverage' ? 'Soft drinks' : ($cat === 'cleaning_supplies' ? 'Housekeeping' : ucwords(str_replace('_', ' ', $cat))) }}
                </a>
            @endforeach
        </div>
    </div>

    <div id="invResults" data-base-url="{{ route('storekeeper.inventory') }}">
        @include('dashboard.storekeeper.partials.inventory-results', ['products' => $products, 'viewMode' => $viewMode])
    </div>
</div>

<style>
    .inv-stat-row { margin-top: 2px; }
    .inv-stat {
        background: #fff;
        border: 1px solid #eeeeee;
        border-top: 4px solid #8B0000;
        padding: 16px 18px 18px;
        height: 100%;
    }
    .inv-stat.is-warn { border-top-color: #c47b00; }
    .inv-stat.is-action { border-top-color: #8B0000; }
    a.inv-stat-link {
        display: block;
        text-decoration: none !important;
        color: inherit;
        transition: box-shadow .15s ease, transform .15s ease;
    }
    a.inv-stat-link:hover {
        color: inherit;
        box-shadow: 0 6px 18px rgba(16, 24, 40, .08);
        transform: translateY(-1px);
    }
    .inv-stat-label {
        font-size: .72rem;
        text-transform: uppercase;
        letter-spacing: .06em;
        color: #111;
        font-weight: 700;
        margin-bottom: 8px;
    }
    .inv-stat-value {
        font-size: 1.65rem;
        font-weight: 700;
        line-height: 1;
        color: #111;
        margin: 0;
    }
    .inv-stat-cta { font-size: 1.15rem; color: #8B0000; }

    .inv-panel { border-radius: 0; padding: 18px 18px 8px; }
    .inv-toolbar {
        display: flex;
        flex-wrap: wrap;
        gap: 12px;
        align-items: center;
        justify-content: space-between;
        margin-bottom: 14px;
    }
    .inv-search-wrap {
        position: relative;
        flex: 1 1 280px;
        max-width: 480px;
    }
    .inv-search-icon {
        position: absolute;
        left: 14px;
        top: 50%;
        transform: translateY(-50%);
        color: #888;
        pointer-events: none;
    }
    .inv-search-input {
        height: 44px;
        padding-left: 40px;
        padding-right: 68px;
        border: 1px solid #ddd;
        border-radius: 0;
        font-size: .95rem;
    }
    .inv-search-input:focus {
        border-color: #8B0000;
        box-shadow: 0 0 0 2px rgba(139, 0, 0, .12);
    }
    .inv-search-clear,
    .inv-search-spinner {
        position: absolute;
        top: 50%;
        transform: translateY(-50%);
        border: 0;
        background: transparent;
        color: #777;
        width: 32px;
        height: 32px;
        line-height: 32px;
        text-align: center;
        padding: 0;
    }
    .inv-search-clear { right: 8px; cursor: pointer; }
    .inv-search-spinner { right: 36px; color: #8B0000; }
    .inv-toolbar-actions {
        display: flex;
        align-items: center;
        gap: 8px;
    }
    .inv-view-toggle .btn.active {
        background: #8B0000;
        border-color: #8B0000;
        color: #fff;
    }

    .inv-filters {
        display: flex;
        flex-wrap: wrap;
        gap: 10px;
        align-items: center;
        margin-bottom: 16px;
        padding-bottom: 14px;
        border-bottom: 1px solid #eee;
    }
    .inv-filters-label {
        font-size: .72rem;
        text-transform: uppercase;
        letter-spacing: .06em;
        font-weight: 700;
        color: #666;
        margin-right: 4px;
    }
    .inv-filter-chips {
        display: flex;
        flex-wrap: wrap;
        gap: 6px;
    }
    .inv-chip {
        display: inline-block;
        padding: 6px 12px;
        border: 1px solid #ddd;
        background: #fff;
        color: #333;
        text-decoration: none !important;
        font-size: .75rem;
        font-weight: 700;
        letter-spacing: .03em;
        text-transform: uppercase;
        transition: background .15s ease, border-color .15s ease, color .15s ease;
    }
    .inv-chip:hover { border-color: #8B0000; color: #8B0000; }
    .inv-chip.is-active {
        background: #8B0000;
        border-color: #8B0000;
        color: #fff;
    }

    .inv-results-meta {
        display: flex;
        flex-wrap: wrap;
        gap: 6px;
        font-size: .85rem;
        color: #666;
        margin-bottom: 12px;
    }
    .inv-results-query { color: #8B0000; font-weight: 600; }

    .inv-card {
        background: #fff;
        border: 1px solid #eeeeee;
        border-top: 4px solid #8B0000;
        height: 100%;
        display: flex;
        flex-direction: column;
        transition: box-shadow .15s ease, transform .15s ease;
    }
    .inv-card.is-low { border-top-color: #c47b00; background: #fffdf8; }
    .inv-card:hover {
        box-shadow: 0 6px 18px rgba(16, 24, 40, .08);
        transform: translateY(-1px);
    }
    .inv-card.is-list {
        flex-direction: row;
        align-items: stretch;
        border-top: 0;
        border-left: 4px solid #8B0000;
    }
    .inv-card.is-list.is-low { border-left-color: #c47b00; }
    .inv-card-main { padding: 16px 16px 8px; flex: 1; }
    .inv-card.is-list .inv-card-main {
        display: flex;
        flex-wrap: wrap;
        gap: 12px 24px;
        align-items: center;
        padding: 14px 16px;
    }
    .inv-card-top {
        display: flex;
        justify-content: space-between;
        align-items: flex-start;
        gap: 10px;
        margin-bottom: 12px;
    }
    .inv-card.is-list .inv-card-top {
        margin-bottom: 0;
        min-width: 220px;
        flex: 1 1 220px;
    }
    .inv-card-title {
        font-size: 1rem;
        font-weight: 700;
        color: #8B0000;
        margin: 0 0 4px;
        line-height: 1.25;
    }
    .inv-card-meta { font-size: .8rem; color: #777; }
    .inv-badge {
        display: inline-block;
        font-size: .65rem;
        font-weight: 700;
        letter-spacing: .04em;
        text-transform: uppercase;
        padding: 4px 8px;
        white-space: nowrap;
    }
    .inv-badge-danger { background: #fdecea; color: #b00020; }
    .inv-badge-muted { background: #f2f2f2; color: #555; }

    .inv-stock-row {
        display: flex;
        justify-content: space-between;
        align-items: baseline;
        gap: 10px;
        padding: 8px 0;
        border-bottom: 1px solid #f0f0f0;
    }
    .inv-stock-row.is-sub { border-bottom: 0; }
    .inv-card.is-list .inv-stock-row {
        border-bottom: 0;
        padding: 0;
        min-width: 160px;
        flex-direction: column;
        gap: 2px;
    }
    .inv-stock-label {
        font-size: .68rem;
        text-transform: uppercase;
        letter-spacing: .05em;
        font-weight: 700;
        color: #888;
    }
    .inv-stock-value { font-weight: 700; color: #111; }

    .inv-price-row {
        display: grid;
        grid-template-columns: 1fr 1fr;
        gap: 8px;
        margin-top: 10px;
        background: #fafafa;
        border: 1px solid #f0f0f0;
        padding: 8px 10px;
    }
    .inv-card.is-list .inv-price-row {
        margin-top: 0;
        min-width: 180px;
    }
    .inv-price-label {
        font-size: .65rem;
        text-transform: uppercase;
        letter-spacing: .04em;
        font-weight: 700;
        color: #888;
        margin-bottom: 2px;
    }
    .inv-price-value { font-size: .85rem; font-weight: 700; font-style: italic; }

    .inv-card-actions {
        display: flex;
        gap: 8px;
        padding: 12px 16px 16px;
        border-top: 1px solid #f3f3f3;
    }
    .inv-card.is-list .inv-card-actions {
        border-top: 0;
        border-left: 1px solid #f0f0f0;
        align-items: center;
        padding: 14px 16px;
    }

    .inv-empty {
        text-align: center;
        padding: 48px 16px;
        color: #666;
    }
    .inv-empty .fa {
        font-size: 2.2rem;
        margin-bottom: 12px;
        color: #bbb;
        display: block;
    }
    .inv-empty h3 {
        font-size: 1.15rem;
        font-weight: 700;
        color: #222;
        margin-bottom: 6px;
    }
    .inv-empty p { margin-bottom: 16px; }

    #invResults.is-loading { opacity: .55; pointer-events: none; transition: opacity .15s ease; }
</style>
@endsection

@section('scripts')
<script>
(function () {
    const resultsEl = document.getElementById('invResults');
    const searchInput = document.getElementById('invSearchInput');
    const clearBtn = document.getElementById('invSearchClear');
    const spinner = document.getElementById('invSearchSpinner');
    const btnGrid = document.getElementById('btnGridView');
    const btnList = document.getElementById('btnListView');
    const baseUrl = resultsEl?.dataset.baseUrl || window.location.pathname;

    let viewMode = @json($viewMode);
    let category = @json(request('category', ''));
    let debounceTimer = null;
    let abortController = null;
    let requestSeq = 0;

    function syncUrl(search) {
        const params = new URLSearchParams();
        if (search) params.set('search', search);
        if (category) params.set('category', category);
        if (viewMode === 'list') params.set('view', 'list');
        const qs = params.toString();
        const next = qs ? (baseUrl + '?' + qs) : baseUrl;
        window.history.replaceState({}, '', next);
    }

    function setLoading(on) {
        if (!resultsEl) return;
        resultsEl.classList.toggle('is-loading', on);
        spinner?.classList.toggle('d-none', !on);
    }

    function bindResultActions() {
        const clearFilters = document.getElementById('invClearFiltersBtn');
        if (clearFilters) {
            clearFilters.addEventListener('click', function () {
                category = '';
                if (searchInput) searchInput.value = '';
                clearBtn?.classList.add('d-none');
                document.querySelectorAll('#invCategoryChips .inv-chip').forEach(function (chip) {
                    chip.classList.toggle('is-active', chip.dataset.category === '');
                });
                fetchResults('');
            });
        }
    }

    function fetchResults(search, pageUrl) {
        if (!resultsEl) return;
        const seq = ++requestSeq;
        if (abortController) abortController.abort();
        abortController = new AbortController();

        let url;
        if (pageUrl) {
            url = new URL(pageUrl, window.location.origin);
            url.searchParams.set('partial', '1');
            if (viewMode === 'list') url.searchParams.set('view', 'list');
            else url.searchParams.delete('view');
        } else {
            url = new URL(baseUrl, window.location.origin);
            if (search) url.searchParams.set('search', search);
            if (category) url.searchParams.set('category', category);
            if (viewMode === 'list') url.searchParams.set('view', 'list');
            url.searchParams.set('partial', '1');
        }

        setLoading(true);
        fetch(url.toString(), {
            headers: {
                'X-Requested-With': 'XMLHttpRequest',
                'Accept': 'text/html',
            },
            signal: abortController.signal,
            credentials: 'same-origin',
        })
        .then(function (res) {
            if (!res.ok) throw new Error('Search failed');
            return res.text();
        })
        .then(function (html) {
            if (seq !== requestSeq) return;
            resultsEl.innerHTML = html;
            syncUrl((searchInput?.value || '').trim());
            bindResultActions();
        })
        .catch(function (err) {
            if (err.name === 'AbortError') return;
            console.error(err);
        })
        .finally(function () {
            if (seq === requestSeq) setLoading(false);
        });
    }

    function onSearchInput() {
        const value = (searchInput?.value || '').trim();
        clearBtn?.classList.toggle('d-none', !value);
        clearTimeout(debounceTimer);
        debounceTimer = setTimeout(function () {
            fetchResults(value);
        }, 280);
    }

    if (searchInput) {
        searchInput.addEventListener('input', onSearchInput);
        searchInput.addEventListener('keydown', function (e) {
            if (e.key === 'Enter') {
                e.preventDefault();
                clearTimeout(debounceTimer);
                fetchResults((searchInput.value || '').trim());
            }
        });
    }

    clearBtn?.addEventListener('click', function () {
        if (!searchInput) return;
        searchInput.value = '';
        clearBtn.classList.add('d-none');
        searchInput.focus();
        fetchResults('');
    });

    document.querySelectorAll('#invCategoryChips .inv-chip').forEach(function (chip) {
        chip.addEventListener('click', function (e) {
            e.preventDefault();
            category = chip.dataset.category || '';
            document.querySelectorAll('#invCategoryChips .inv-chip').forEach(function (c) {
                c.classList.toggle('is-active', c === chip);
            });
            fetchResults((searchInput?.value || '').trim());
        });
    });

    function setView(mode) {
        viewMode = mode;
        btnGrid?.classList.toggle('active', mode !== 'list');
        btnList?.classList.toggle('active', mode === 'list');
        fetchResults((searchInput?.value || '').trim());
    }

    btnGrid?.addEventListener('click', function () { setView('grid'); });
    btnList?.addEventListener('click', function () { setView('list'); });

    resultsEl?.addEventListener('click', function (e) {
        const link = e.target.closest('.inv-pagination a');
        if (!link) return;
        e.preventDefault();
        fetchResults((searchInput?.value || '').trim(), link.href);
    });

    bindResultActions();
})();
</script>
@endsection
