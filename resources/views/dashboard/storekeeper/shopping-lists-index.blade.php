@extends('dashboard.layouts.app')

@section('content')
@php
    $collection = $shoppingLists->getCollection();
    $pending = $collection->where('status', 'pending')->count();
    $toReceive = $collection
        ->whereIn('status', ['ready_for_purchase', 'purchased'])
        ->filter(fn ($l) => empty($l->hasStockReceipts))
        ->count();
    $done = $collection
        ->filter(fn ($l) => $l->status === 'completed' || !empty($l->hasStockReceipts))
        ->count();
@endphp

<div class="app-title">
    <div>
        <h1><i class="fa fa-shopping-basket"></i> Purchase lists</h1>
        <p>Create lists, wait for payment, then receive goods into the store</p>
    </div>
    <ul class="app-breadcrumb breadcrumb mb-0">
        <li class="breadcrumb-item"><i class="fa fa-home fa-lg"></i></li>
        <li class="breadcrumb-item"><a href="{{ route('storekeeper.dashboard') }}">Dashboard</a></li>
        <li class="breadcrumb-item active">Purchase lists</li>
    </ul>
</div>

<div class="row sl-stat-row">
    <div class="col-6 col-md-3 mb-3">
        <div class="sl-stat">
            <div class="sl-stat-label">Pending review</div>
            <div class="sl-stat-value">{{ number_format($pending) }}</div>
        </div>
    </div>
    <div class="col-6 col-md-3 mb-3">
        <div class="sl-stat {{ $toReceive > 0 ? 'is-action' : '' }}">
            <div class="sl-stat-label">Ready to receive</div>
            <div class="sl-stat-value">{{ number_format($toReceive) }}</div>
        </div>
    </div>
    <div class="col-6 col-md-3 mb-3">
        <div class="sl-stat">
            <div class="sl-stat-label">Received / done</div>
            <div class="sl-stat-value">{{ number_format($done) }}</div>
        </div>
    </div>
    <div class="col-6 col-md-3 mb-3">
        <a href="{{ route('storekeeper.shopping-list.create') }}" class="sl-stat sl-stat-link is-action">
            <div class="sl-stat-label">New purchase list</div>
            <div class="sl-stat-value sl-stat-cta">Create →</div>
        </a>
    </div>
</div>

<div class="tile border-0 shadow-sm sl-panel">
    <div class="sl-toolbar">
        <h3 class="sl-title mb-0">All purchase lists</h3>
        <a href="{{ route('storekeeper.shopping-list.create') }}" class="btn btn-success btn-sm">
            <i class="fa fa-plus"></i> Create list
        </a>
    </div>

    @forelse($shoppingLists as $list)
        @php
            $isReceived = !empty($list->hasStockReceipts) || $list->status === 'completed';
            $canReceive = in_array($list->status, ['ready_for_purchase', 'purchased'], true) && !$isReceived;
            $statusLabel = match ($list->status) {
                'pending' => 'Pending accountant',
                'accountant_checked' => 'Awaiting manager',
                'approved' => 'Awaiting payment',
                'ready_for_purchase' => $isReceived ? 'Received' : 'Ready to receive',
                'purchased' => $isReceived ? 'Received' : 'Ready to receive',
                'completed' => 'Received',
                'rejected' => 'Rejected',
                default => ucfirst(str_replace('_', ' ', $list->status)),
            };
            $statusClass = match (true) {
                $isReceived || $list->status === 'completed' => 'is-done',
                $canReceive => 'is-ready',
                $list->status === 'pending' => 'is-pending',
                $list->status === 'rejected' => 'is-rejected',
                default => 'is-wait',
            };
            $showRoute = Route::has('storekeeper.shopping-list.show')
                ? route('storekeeper.shopping-list.show', $list->id)
                : route('admin.restaurants.shopping-list.show', $list->id);
            $editRoute = Route::has('storekeeper.shopping-list.edit')
                ? route('storekeeper.shopping-list.edit', $list->id)
                : route('admin.restaurants.shopping-list.edit', $list->id);
            $downloadRoute = route('admin.restaurants.shopping-list.download', $list->id);
            $receiveRoute = route('storekeeper.stock-receipts.create', [
                'source' => 'purchase_list',
                'purchase_list_id' => $list->id,
            ]);
        @endphp

        <div class="sl-row">
            <div class="sl-row-main">
                <div class="sl-row-top">
                    <h5 class="sl-row-title">{{ $list->name ?: ('List #' . $list->id) }}</h5>
                    <span class="sl-status {{ $statusClass }}">{{ $statusLabel }}</span>
                </div>
                <div class="sl-row-meta">
                    <span><i class="fa fa-calendar"></i> {{ $list->shopping_date ? $list->shopping_date->format('d M Y') : '—' }}</span>
                    <span><i class="fa fa-map-marker"></i> {{ $list->market_name ?: '—' }}</span>
                    <span><i class="fa fa-cubes"></i> {{ $list->items_count }} item{{ $list->items_count == 1 ? '' : 's' }}</span>
                    @if($list->lpo_id)
                        <span><i class="fa fa-file-text-o"></i> LPO #{{ $list->lpo_id }}</span>
                    @endif
                </div>
            </div>
            <div class="sl-row-cost">
                <div class="sl-label">Est. / Actual</div>
                <div class="sl-value">{{ number_format($list->total_estimated_cost ?? 0, 0) }} TZS</div>
                <div class="sl-sub">{{ number_format($list->total_actual_cost ?? 0, 0) }} TZS actual</div>
            </div>
            <div class="sl-row-actions">
                <a href="{{ $showRoute }}" class="btn btn-sm btn-outline-secondary" title="View">
                    <i class="fa fa-eye"></i>
                </a>
                <a href="{{ $downloadRoute }}" target="_blank" class="btn btn-sm btn-outline-secondary" title="Download">
                    <i class="fa fa-download"></i>
                </a>
                @if($list->status === 'pending')
                    <a href="{{ $editRoute }}" class="btn btn-sm btn-outline-primary" title="Edit">
                        <i class="fa fa-pencil"></i>
                    </a>
                @endif
                @if($canReceive)
                    <a href="{{ $receiveRoute }}" class="btn btn-sm btn-success">
                        <i class="fa fa-inbox"></i> Receive
                    </a>
                @elseif($isReceived)
                    <span class="sl-received-tag"><i class="fa fa-check"></i> Received</span>
                @endif
            </div>
        </div>
    @empty
        <div class="sl-empty">
            <i class="fa fa-shopping-basket"></i>
            <h3>No purchase lists yet</h3>
            <p>Create a list and link it to an LPO budget when needed.</p>
            <a href="{{ route('storekeeper.shopping-list.create') }}" class="btn btn-success rounded-pill px-4">
                <i class="fa fa-plus"></i> Create list
            </a>
        </div>
    @endforelse

    <div class="d-flex justify-content-center mt-3">
        {{ $shoppingLists->links() }}
    </div>
</div>

<style>
    .sl-stat-row { margin-top: 2px; }
    .sl-stat {
        background: #fff;
        border: 1px solid #eeeeee;
        border-top: 4px solid #8B0000;
        padding: 16px 18px 18px;
        height: 100%;
    }
    .sl-stat.is-action { border-top-color: #8B0000; }
    a.sl-stat-link {
        display: block;
        text-decoration: none !important;
        color: inherit;
        transition: box-shadow .15s ease, transform .15s ease;
    }
    a.sl-stat-link:hover {
        color: inherit;
        box-shadow: 0 6px 18px rgba(16, 24, 40, .08);
        transform: translateY(-1px);
    }
    .sl-stat-label {
        font-size: .72rem;
        text-transform: uppercase;
        letter-spacing: .06em;
        color: #111;
        font-weight: 700;
        margin-bottom: 8px;
    }
    .sl-stat-value {
        font-size: 1.65rem;
        font-weight: 700;
        line-height: 1;
        color: #111;
        margin: 0;
    }
    .sl-stat-cta { font-size: 1.15rem; color: #8B0000; }

    .sl-panel { border-radius: 0; padding: 18px; }
    .sl-toolbar {
        display: flex;
        justify-content: space-between;
        align-items: center;
        gap: 12px;
        margin-bottom: 14px;
        padding-bottom: 12px;
        border-bottom: 1px solid #eee;
    }
    .sl-title {
        font-size: .95rem;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: .04em;
        color: #111;
    }
    .sl-row {
        display: grid;
        grid-template-columns: minmax(0, 1.7fr) 150px auto;
        gap: 12px;
        align-items: center;
        border: 1px solid #eeeeee;
        border-left: 4px solid #8B0000;
        padding: 14px 16px;
        margin-bottom: 10px;
        background: #fff;
    }
    .sl-row-top {
        display: flex;
        flex-wrap: wrap;
        gap: 8px;
        align-items: center;
        margin-bottom: 6px;
    }
    .sl-row-title {
        margin: 0;
        font-size: 1rem;
        font-weight: 700;
        color: #8B0000;
    }
    .sl-status {
        font-size: .65rem;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: .04em;
        padding: 3px 8px;
    }
    .sl-status.is-pending { background: #fff4e0; color: #9a6700; }
    .sl-status.is-wait { background: #e8f4fc; color: #0b6e99; }
    .sl-status.is-ready { background: #e8f7ee; color: #1b7a3d; }
    .sl-status.is-done { background: #f0f0f0; color: #555; }
    .sl-status.is-rejected { background: #fdecea; color: #b00020; }
    .sl-row-meta {
        display: flex;
        flex-wrap: wrap;
        gap: 12px;
        color: #777;
        font-size: .8rem;
    }
    .sl-row-meta .fa { margin-right: 4px; }
    .sl-label {
        font-size: .65rem;
        text-transform: uppercase;
        letter-spacing: .04em;
        font-weight: 700;
        color: #888;
        margin-bottom: 2px;
    }
    .sl-value { font-weight: 700; color: #111; }
    .sl-sub { font-size: .75rem; color: #777; margin-top: 2px; }
    .sl-row-actions {
        display: flex;
        flex-wrap: wrap;
        gap: 6px;
        justify-content: flex-end;
        align-items: center;
    }
    .sl-received-tag {
        font-size: .75rem;
        font-weight: 700;
        color: #1b7a3d;
        background: #e8f7ee;
        padding: 6px 10px;
    }
    .sl-empty {
        text-align: center;
        padding: 48px 16px;
        color: #666;
    }
    .sl-empty .fa {
        font-size: 2.2rem;
        margin-bottom: 12px;
        color: #bbb;
        display: block;
    }
    .sl-empty h3 {
        font-size: 1.15rem;
        font-weight: 700;
        color: #222;
        margin-bottom: 6px;
    }
    @media (max-width: 900px) {
        .sl-row { grid-template-columns: 1fr; }
        .sl-row-actions { justify-content: flex-start; }
    }
</style>
@endsection
