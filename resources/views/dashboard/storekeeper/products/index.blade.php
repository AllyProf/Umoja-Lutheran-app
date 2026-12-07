@extends('dashboard.layouts.app')

@section('content')
@php
    $stats = $summaryStats ?? ['brands' => $products->total(), 'variants' => 0, 'categories' => 0, 'active' => 0];
    $viewMode = $viewMode ?? request('view', 'grid');
@endphp

<div class="app-title">
    <div>
        <h1><i class="fa fa-cubes"></i> Store products</h1>
        <p>Registered for Restaurant, Housekeeping, and Shared — search as you type</p>
    </div>
    <ul class="app-breadcrumb breadcrumb mb-0">
        <li class="breadcrumb-item"><i class="fa fa-home fa-lg"></i></li>
        <li class="breadcrumb-item"><a href="{{ route('storekeeper.dashboard') }}">Dashboard</a></li>
        <li class="breadcrumb-item active">Products</li>
    </ul>
</div>

@if(session('success'))
    <div class="alert alert-success alert-dismissible fade show">
        <i class="fa fa-check-circle mr-1"></i> {{ session('success') }}
        <button type="button" class="close" data-dismiss="alert"><span>&times;</span></button>
    </div>
@endif
@if(session('error'))
    <div class="alert alert-danger alert-dismissible fade show">
        <i class="fa fa-exclamation-circle mr-1"></i> {{ session('error') }}
        <button type="button" class="close" data-dismiss="alert"><span>&times;</span></button>
    </div>
@endif

<div class="row prd-stat-row">
    <div class="col-6 col-md-3 mb-3">
        <div class="prd-stat">
            <div class="prd-stat-label">Products</div>
            <div class="prd-stat-value">{{ number_format($stats['brands'] ?? $products->total()) }}</div>
        </div>
    </div>
    <div class="col-6 col-md-3 mb-3">
        <div class="prd-stat">
            <div class="prd-stat-label">Sizes / packages</div>
            <div class="prd-stat-value">{{ number_format($stats['variants'] ?? 0) }}</div>
        </div>
    </div>
    <div class="col-6 col-md-3 mb-3">
        <div class="prd-stat">
            <div class="prd-stat-label">Groups</div>
            <div class="prd-stat-value">{{ number_format($stats['categories'] ?? 0) }}</div>
        </div>
    </div>
    <div class="col-6 col-md-3 mb-3">
        <a href="{{ route('storekeeper.products.create') }}" class="prd-stat prd-stat-link is-action">
            <div class="prd-stat-label">Register product</div>
            <div class="prd-stat-value prd-stat-cta">New →</div>
        </a>
    </div>
</div>

<div class="tile border-0 shadow-sm prd-panel">
    <div class="prd-toolbar">
        <div class="prd-search-wrap">
            <i class="fa fa-search prd-search-icon"></i>
            <input
                type="search"
                id="prdSearchInput"
                class="form-control prd-search-input"
                placeholder="Type to search products…"
                value="{{ request('search') }}"
                autocomplete="off"
                autofocus
            >
            <button type="button" class="prd-search-clear {{ request('search') ? '' : 'd-none' }}" id="prdSearchClear" title="Clear search">
                <i class="fa fa-times"></i>
            </button>
            <span class="prd-search-spinner d-none" id="prdSearchSpinner">
                <i class="fa fa-spinner fa-spin"></i>
            </span>
        </div>

        <div class="prd-toolbar-actions">
            <div class="btn-group btn-group-sm prd-dept-filters" id="deptFilters" role="group">
                <button type="button" class="btn btn-outline-secondary active" data-filter="all">All</button>
                <button type="button" class="btn btn-outline-secondary" data-filter="restaurant">Restaurant</button>
                <button type="button" class="btn btn-outline-secondary" data-filter="housekeeping">Housekeeping</button>
                <button type="button" class="btn btn-outline-secondary" data-filter="shared">Shared</button>
            </div>
            <div class="btn-group btn-group-sm prd-view-toggle" id="viewToggle" role="group">
                <button type="button" class="btn btn-outline-secondary {{ $viewMode !== 'list' ? 'active' : '' }}" data-view="grid" title="Grid view">
                    <i class="fa fa-th-large"></i>
                </button>
                <button type="button" class="btn btn-outline-secondary {{ $viewMode === 'list' ? 'active' : '' }}" data-view="list" title="List view">
                    <i class="fa fa-list"></i>
                </button>
            </div>
            <a href="{{ route('storekeeper.products.create') }}" class="btn btn-success btn-sm">
                <i class="fa fa-plus"></i> Register
            </a>
        </div>
    </div>

    <div id="prdResults" data-base-url="{{ route('storekeeper.products.index') }}">
        @include('dashboard.storekeeper.products.partials.results', ['products' => $products, 'viewMode' => $viewMode])
    </div>
</div>

<style>
    .prd-stat-row { margin-top: 2px; }
    .prd-stat {
        background: #fff;
        border: 1px solid #eeeeee;
        border-top: 4px solid #8B0000;
        padding: 16px 18px 18px;
        height: 100%;
    }
    .prd-stat.is-action { border-top-color: #8B0000; }
    a.prd-stat-link {
        display: block;
        text-decoration: none !important;
        color: inherit;
        transition: box-shadow .15s ease, transform .15s ease;
    }
    a.prd-stat-link:hover {
        color: inherit;
        box-shadow: 0 6px 18px rgba(16, 24, 40, .08);
        transform: translateY(-1px);
    }
    .prd-stat-label {
        font-size: .72rem;
        text-transform: uppercase;
        letter-spacing: .06em;
        color: #111;
        font-weight: 700;
        margin-bottom: 8px;
    }
    .prd-stat-value {
        font-size: 1.65rem;
        font-weight: 700;
        line-height: 1;
        color: #111;
        margin: 0;
    }
    .prd-stat-cta { font-size: 1.15rem; color: #8B0000; }

    .prd-panel { border-radius: 0; padding: 18px 18px 8px; }
    .prd-toolbar {
        display: flex;
        flex-wrap: wrap;
        gap: 12px;
        align-items: center;
        justify-content: space-between;
        margin-bottom: 16px;
        padding-bottom: 14px;
        border-bottom: 1px solid #eee;
    }
    .prd-search-wrap {
        position: relative;
        flex: 1 1 280px;
        max-width: 440px;
    }
    .prd-search-icon {
        position: absolute;
        left: 14px;
        top: 50%;
        transform: translateY(-50%);
        color: #888;
        pointer-events: none;
    }
    .prd-search-input {
        height: 44px;
        padding-left: 40px;
        padding-right: 68px;
        border: 1px solid #ddd;
        border-radius: 0;
        font-size: .95rem;
    }
    .prd-search-input:focus {
        border-color: #8B0000;
        box-shadow: 0 0 0 2px rgba(139, 0, 0, .12);
    }
    .prd-search-clear,
    .prd-search-spinner {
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
    .prd-search-clear { right: 8px; cursor: pointer; }
    .prd-search-spinner { right: 36px; color: #8B0000; }
    .prd-toolbar-actions {
        display: flex;
        flex-wrap: wrap;
        align-items: center;
        gap: 8px;
    }
    .prd-dept-filters .btn.active,
    .prd-view-toggle .btn.active {
        background: #8B0000;
        border-color: #8B0000;
        color: #fff;
    }

    .prd-results-meta {
        display: flex;
        flex-wrap: wrap;
        gap: 6px;
        font-size: .85rem;
        color: #666;
        margin-bottom: 12px;
    }
    .prd-results-query { color: #8B0000; font-weight: 600; }

    .prd-grid {
        display: grid;
        grid-template-columns: repeat(auto-fill, minmax(260px, 1fr));
        gap: 14px;
    }
    .prd-card {
        background: #fff;
        border: 1px solid #eeeeee;
        border-top: 4px solid #8B0000;
        display: flex;
        flex-direction: column;
        transition: box-shadow .15s ease, transform .15s ease;
    }
    .prd-card.is-low { border-top-color: #c47b00; background: #fffdf8; }
    .prd-card:hover {
        box-shadow: 0 6px 18px rgba(16, 24, 40, .08);
        transform: translateY(-1px);
    }
    .prd-card-main { padding: 16px 16px 8px; flex: 1; }
    .prd-card-top { margin-bottom: 12px; }
    .prd-card-title {
        font-size: 1rem;
        font-weight: 700;
        color: #8B0000;
        margin: 0 0 8px;
        line-height: 1.25;
    }
    .prd-card-badges { display: flex; flex-wrap: wrap; gap: 4px; }
    .prd-badge {
        display: inline-block;
        font-size: .65rem;
        font-weight: 700;
        letter-spacing: .04em;
        text-transform: uppercase;
        padding: 4px 8px;
        white-space: nowrap;
    }
    .prd-badge-info { background: #e8f4fc; color: #0b6e99; }
    .prd-badge-secondary { background: #f0f0f0; color: #555; }
    .prd-badge-warning { background: #fff4e0; color: #9a6700; }
    .prd-badge-success { background: #e8f7ee; color: #1b7a3d; }
    .prd-badge-muted { background: #f5f5f5; color: #666; border: 1px solid #e5e5e5; }

    .prd-meta-grid {
        display: grid;
        grid-template-columns: 1fr 1fr;
        gap: 8px;
        background: #fafafa;
        border: 1px solid #f0f0f0;
        padding: 10px;
    }
    .prd-meta-label {
        display: block;
        font-size: .65rem;
        text-transform: uppercase;
        letter-spacing: .04em;
        font-weight: 700;
        color: #888;
        margin-bottom: 2px;
    }
    .prd-meta-grid strong { font-size: .85rem; color: #111; }

    .prd-card-actions {
        display: flex;
        gap: 8px;
        padding: 12px 16px 16px;
        border-top: 1px solid #f3f3f3;
        margin-top: auto;
    }

    .prd-table thead th {
        font-size: .72rem;
        text-transform: uppercase;
        letter-spacing: .04em;
        border-top: 0;
        border-bottom: 2px solid #eee;
        color: #666;
        background: #fafafa;
    }
    .prd-table td { vertical-align: middle; }
    .prd-list-name { color: #8B0000; }

    .prd-empty {
        text-align: center;
        padding: 48px 16px;
        color: #666;
    }
    .prd-empty .fa {
        font-size: 2.2rem;
        margin-bottom: 12px;
        color: #bbb;
        display: block;
    }
    .prd-empty h3 {
        font-size: 1.15rem;
        font-weight: 700;
        color: #222;
        margin-bottom: 6px;
    }
    .prd-empty p { margin-bottom: 16px; }

    #prdResults.is-loading { opacity: .55; pointer-events: none; transition: opacity .15s ease; }

    @media (max-width: 767px) {
        .prd-toolbar-actions { width: 100%; }
        .prd-dept-filters { width: 100%; }
        .prd-dept-filters .btn { flex: 1; }
    }
</style>
@endsection

@section('scripts')
<script>
(function () {
    const resultsEl = document.getElementById('prdResults');
    const searchInput = document.getElementById('prdSearchInput');
    const clearBtn = document.getElementById('prdSearchClear');
    const spinner = document.getElementById('prdSearchSpinner');
    const baseUrl = resultsEl?.dataset.baseUrl || window.location.pathname;

    let viewMode = @json($viewMode);
    let deptFilter = 'all';
    let debounceTimer = null;
    let abortController = null;
    let requestSeq = 0;

    function syncUrl(search) {
        const params = new URLSearchParams();
        if (search) params.set('search', search);
        if (viewMode === 'list') params.set('view', 'list');
        const qs = params.toString();
        window.history.replaceState({}, '', qs ? (baseUrl + '?' + qs) : baseUrl);
    }

    function setLoading(on) {
        resultsEl?.classList.toggle('is-loading', on);
        spinner?.classList.toggle('d-none', !on);
    }

    function applyDeptFilter() {
        document.querySelectorAll('#prdResults .product-row').forEach(function (row) {
            const ok = deptFilter === 'all' || row.dataset.dept === deptFilter;
            row.style.display = ok ? '' : 'none';
        });
    }

    function bindResultActions() {
        const clearFilters = document.getElementById('prdClearFiltersBtn');
        if (clearFilters) {
            clearFilters.addEventListener('click', function () {
                deptFilter = 'all';
                document.querySelectorAll('#deptFilters [data-filter]').forEach(function (b) {
                    b.classList.toggle('active', b.dataset.filter === 'all');
                });
                if (searchInput) searchInput.value = '';
                clearBtn?.classList.add('d-none');
                fetchResults('');
            });
        }
        applyDeptFilter();
        setViewModeUi();
    }

    function setViewModeUi() {
        const grid = document.getElementById('productsGrid');
        const list = document.getElementById('productsList');
        if (grid) grid.classList.toggle('d-none', viewMode === 'list');
        if (list) list.classList.toggle('d-none', viewMode !== 'list');
        document.querySelectorAll('#viewToggle [data-view]').forEach(function (btn) {
            btn.classList.toggle('active', btn.dataset.view === viewMode);
        });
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

    document.querySelectorAll('#deptFilters [data-filter]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            document.querySelectorAll('#deptFilters [data-filter]').forEach(function (b) {
                b.classList.remove('active');
            });
            btn.classList.add('active');
            deptFilter = btn.dataset.filter || 'all';
            applyDeptFilter();
        });
    });

    document.querySelectorAll('#viewToggle [data-view]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            viewMode = btn.dataset.view || 'grid';
            localStorage.setItem('storekeeperProductsView', viewMode);
            setViewModeUi();
            syncUrl((searchInput?.value || '').trim());
        });
    });

    resultsEl?.addEventListener('click', function (e) {
        const link = e.target.closest('.prd-pagination a');
        if (!link) return;
        e.preventDefault();
        fetchResults((searchInput?.value || '').trim(), link.href);
    });

    const savedView = localStorage.getItem('storekeeperProductsView');
    if (savedView === 'list' || savedView === 'grid') {
        viewMode = savedView;
        setViewModeUi();
    }

    bindResultActions();
})();
</script>
@endsection
