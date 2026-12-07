@extends('dashboard.layouts.app')

@section('content')
@php
    $firstName = explode(' ', trim($user->name ?? 'Storekeeper'))[0];
@endphp

<div class="app-title sk-dash-title">
    <div>
        <h1><i class="fa fa-archive"></i> Store overview</h1>
        <p>Hello {{ $firstName }} — manage stock in, stock out, and department issues from here</p>
    </div>
    <ul class="app-breadcrumb breadcrumb">
        <li class="breadcrumb-item"><i class="fa fa-home fa-lg"></i></li>
        <li class="breadcrumb-item active">Dashboard</li>
    </ul>
</div>

{{-- Snapshot --}}
<div class="row sk-stat-row">
    <div class="col-6 col-md-3 mb-3">
        <a href="{{ route('storekeeper.products.index') }}" class="sk-stat">
            <div class="sk-stat-label">Products</div>
            <div class="sk-stat-value">{{ number_format($stats['total_items']) }}</div>
        </a>
    </div>
    <div class="col-6 col-md-3 mb-3">
        <a href="{{ route('storekeeper.inventory') }}" class="sk-stat {{ $stats['low_stock_alerts'] > 0 ? 'is-warn' : '' }}">
            <div class="sk-stat-label">Low stock</div>
            <div class="sk-stat-value">{{ number_format($stats['low_stock_alerts']) }}</div>
        </a>
    </div>
    <div class="col-6 col-md-3 mb-3">
        <a href="{{ route('storekeeper.transfers.create') }}" class="sk-stat {{ $stats['approved_requests'] > 0 ? 'is-action' : '' }}">
            <div class="sk-stat-label">Ready to issue</div>
            <div class="sk-stat-value">{{ number_format($stats['approved_requests']) }}</div>
        </a>
    </div>
    <div class="col-6 col-md-3 mb-3">
        <a href="{{ route('storekeeper.stock-receipts.create') }}" class="sk-stat {{ $stats['ready_to_receive'] > 0 ? 'is-action' : '' }}">
            <div class="sk-stat-label">Ready to receive</div>
            <div class="sk-stat-value">{{ number_format($stats['ready_to_receive']) }}</div>
        </a>
    </div>
</div>

{{-- Main workflow --}}
<div class="sk-actions-block mb-4">
    <h3 class="sk-section-title">What do you want to do?</h3>
    <div class="row">
        <div class="col-md-4 mb-3">
            <a href="{{ route('storekeeper.stock-receipts.create') }}" class="sk-action">
                <div class="sk-action-label">Receive stock</div>
                <div class="sk-action-value">1</div>
                <div class="sk-action-hint">From approved purchase list or LPO</div>
            </a>
        </div>
        <div class="col-md-4 mb-3">
            <a href="{{ route('storekeeper.transfers.create') }}" class="sk-action">
                <div class="sk-action-label">Distribute stock</div>
                <div class="sk-action-value">2</div>
                <div class="sk-action-hint">Issue to Restaurant or Housekeeping</div>
            </a>
        </div>
        <div class="col-md-4 mb-3">
            <a href="{{ route('storekeeper.products.create') }}" class="sk-action">
                <div class="sk-action-label">Register product</div>
                <div class="sk-action-value">+</div>
                <div class="sk-action-hint">Restaurant · Housekeeping · Shared</div>
            </a>
        </div>
    </div>

    <div class="row sk-secondary-row">
        <div class="col-6 col-md mb-3">
            <a href="{{ route('storekeeper.shopping-list.create') }}" class="sk-mini">
                <div class="sk-action-label">Purchase list</div>
                <div class="sk-mini-value">New</div>
            </a>
        </div>
        <div class="col-6 col-md mb-3">
            <a href="{{ route('storekeeper.inventory') }}" class="sk-mini">
                <div class="sk-action-label">Main store</div>
                <div class="sk-mini-value">Stock</div>
            </a>
        </div>
        <div class="col-6 col-md mb-3">
            <a href="{{ route('stock-requests.index') }}" class="sk-mini">
                <div class="sk-action-label">Department</div>
                <div class="sk-mini-value">Requests</div>
            </a>
        </div>
        <div class="col-6 col-md mb-3">
            <a href="{{ route('lpo.index') }}" class="sk-mini">
                <div class="sk-action-label">LPO</div>
                <div class="sk-mini-value">Budgets</div>
            </a>
        </div>
        <div class="col-6 col-md mb-3">
            <a href="{{ route('storekeeper.purchase-requests.emergency') }}" class="sk-mini is-urgent">
                <div class="sk-action-label">Emergency</div>
                <div class="sk-mini-value">Purchase</div>
            </a>
        </div>
    </div>
</div>

<div class="row">
    {{-- Waiting to issue --}}
    <div class="col-lg-6 mb-4">
        <div class="tile shadow-sm h-100">
            <div class="tile-title-w-btn">
                <h3 class="title"><i class="fa fa-clock-o mr-1"></i> Waiting to issue</h3>
                <a href="{{ route('storekeeper.transfers.create') }}" class="btn btn-sm btn-success">Distribute</a>
            </div>
            <p class="text-muted small mb-3">Manager-approved department requests ready for the storekeeper.</p>

            @forelse($waitingRequests as $req)
                <div class="sk-list-row">
                    <div>
                        <strong>{{ $req->productVariant->product->name ?? 'Item' }}</strong>
                        <div class="small text-muted">
                            {{ $req->requester->name ?? 'Department' }}
                            · {{ number_format($req->quantity, 2) }} {{ $req->unit }}
                            · {{ optional($req->updated_at)->diffForHumans() }}
                        </div>
                    </div>
                    <span class="badge badge-success">Approved</span>
                </div>
            @empty
                <div class="sk-empty">
                    <i class="fa fa-check-circle text-success"></i>
                    <p>No approved requests waiting.</p>
                </div>
            @endforelse
        </div>
    </div>

    {{-- Low stock --}}
    <div class="col-lg-6 mb-4">
        <div class="tile shadow-sm h-100">
            <div class="tile-title-w-btn">
                <h3 class="title"><i class="fa fa-exclamation-triangle mr-1"></i> Low stock alerts</h3>
                <a href="{{ route('storekeeper.inventory') }}" class="btn btn-sm btn-outline-secondary">Inventory</a>
            </div>
            <p class="text-muted small mb-3">Items at or below their minimum stock level.</p>

            @forelse($lowStockItems as $item)
                <div class="sk-list-row">
                    <div>
                        <strong>{{ $item['name'] }}</strong>
                        <div class="small text-muted">
                            Min {{ number_format($item['minimum'], 2) }} {{ $item['unit'] }}
                        </div>
                    </div>
                    <span class="badge badge-warning">
                        {{ number_format($item['stock'], 2) }} {{ $item['unit'] }}
                    </span>
                </div>
            @empty
                <div class="sk-empty">
                    <i class="fa fa-thumbs-up text-primary"></i>
                    <p>No low-stock alerts right now.</p>
                </div>
            @endforelse
        </div>
    </div>
</div>

<div class="row">
    {{-- Recent receipts --}}
    <div class="col-lg-4 mb-4">
        <div class="tile shadow-sm h-100">
            <div class="tile-title-w-btn">
                <h3 class="title">Recent receipts</h3>
                <a href="{{ route('storekeeper.stock-receipts.index') }}" class="btn btn-sm btn-link">All</a>
            </div>
            @forelse($recentReceipts as $receipt)
                <div class="sk-list-row compact">
                    <div>
                        <strong>{{ $receipt->product->name ?? 'Item' }}</strong>
                        <div class="small text-muted">
                            {{ number_format($receipt->quantity_received_packages, 2) }}
                            · {{ optional($receipt->received_date)->format('d M') }}
                        </div>
                    </div>
                </div>
            @empty
                <div class="sk-empty small-empty"><p>No receipts yet.</p></div>
            @endforelse
            <div class="small text-muted mt-2">Today: {{ $stats['today_receipts'] }}</div>
        </div>
    </div>

    {{-- Recent transfers --}}
    <div class="col-lg-4 mb-4">
        <div class="tile shadow-sm h-100">
            <div class="tile-title-w-btn">
                <h3 class="title">Recent transfers</h3>
                <a href="{{ route('storekeeper.transfers.index') }}" class="btn btn-sm btn-link">All</a>
            </div>
            @forelse($recentTransfers as $transfer)
                <div class="sk-list-row compact">
                    <div>
                        <strong>{{ $transfer->product->name ?? 'Item' }}</strong>
                        <div class="small text-muted">
                            {{ $transfer->formatted_quantity }} {{ $transfer->quantity_unit_name }}
                            → {{ $transfer->receivedBy->name ?? '—' }}
                        </div>
                    </div>
                    @if($transfer->status === 'completed')
                        <span class="badge badge-success">Done</span>
                    @else
                        <span class="badge badge-warning">Pending</span>
                    @endif
                </div>
            @empty
                <div class="sk-empty small-empty"><p>No transfers yet.</p></div>
            @endforelse
            <div class="small text-muted mt-2">Today: {{ $stats['today_transfers'] }}</div>
        </div>
    </div>

    {{-- Purchase lists --}}
    <div class="col-lg-4 mb-4">
        <div class="tile shadow-sm h-100">
            <div class="tile-title-w-btn">
                <h3 class="title">Purchase lists</h3>
                <a href="{{ route('storekeeper.shopping-list.index') }}" class="btn btn-sm btn-link">All</a>
            </div>
            @forelse($recentShoppingLists as $list)
                <div class="sk-list-row compact">
                    <div>
                        <strong>{{ $list->name ?: ('List #'.$list->id) }}</strong>
                        <div class="small text-muted">{{ optional($list->created_at)->diffForHumans() }}</div>
                    </div>
                    @php
                        $statusClass = match ($list->status) {
                            'pending', 'accountant_checked' => 'badge-warning',
                            'approved', 'ready_for_purchase' => 'badge-info',
                            'purchased', 'completed' => 'badge-success',
                            'rejected' => 'badge-danger',
                            default => 'badge-secondary'
                        };
                    @endphp
                    <span class="badge {{ $statusClass }}">{{ str_replace('_', ' ', $list->status) }}</span>
                </div>
            @empty
                <div class="sk-empty small-empty"><p>No purchase lists yet.</p></div>
            @endforelse
            <div class="small text-muted mt-2">
                Pending review: {{ $stats['pending_lists'] }} · Ready to receive: {{ $stats['ready_to_receive'] }}
            </div>
        </div>
    </div>
</div>
@endsection

@section('scripts')
<style>
    .sk-stat-row { margin-top: 4px; }
    a.sk-stat {
        display: block;
        text-decoration: none !important;
        color: inherit;
        transition: box-shadow .15s ease, transform .15s ease;
    }
    a.sk-stat:hover {
        color: inherit;
        box-shadow: 0 6px 18px rgba(16, 24, 40, .08);
        transform: translateY(-1px);
    }
    .sk-stat {
        background: #fff;
        border: 1px solid #eeeeee;
        border-top: 4px solid #8B0000;
        border-radius: 0;
        padding: 18px 20px 20px;
        height: 100%;
        box-shadow: none;
        text-align: left;
    }
    .sk-stat.is-warn { border-top-color: #c47b00; }
    .sk-stat.is-action { border-top-color: #8B0000; }
    .sk-stat-label {
        font-size: .72rem;
        text-transform: uppercase;
        letter-spacing: .06em;
        color: #111;
        font-weight: 700;
        margin-bottom: 10px;
        line-height: 1.3;
    }
    .sk-stat-value {
        font-size: 1.75rem;
        font-weight: 700;
        line-height: 1;
        color: #111;
        margin: 0;
    }

    .sk-actions-block { margin-top: 4px; }
    .sk-section-title {
        font-size: .95rem;
        font-weight: 700;
        color: #111;
        margin: 0 0 14px;
        text-transform: uppercase;
        letter-spacing: .04em;
    }
    a.sk-action,
    a.sk-mini {
        display: block;
        background: #fff;
        border: 1px solid #eeeeee;
        border-top: 4px solid #8B0000;
        border-radius: 0;
        padding: 18px 20px 20px;
        height: 100%;
        text-align: left;
        text-decoration: none !important;
        color: inherit;
        transition: box-shadow .15s ease, transform .15s ease;
    }
    a.sk-action:hover,
    a.sk-mini:hover {
        color: inherit;
        box-shadow: 0 6px 18px rgba(16, 24, 40, .08);
        transform: translateY(-1px);
    }
    .sk-action-label {
        font-size: .72rem;
        text-transform: uppercase;
        letter-spacing: .06em;
        color: #111;
        font-weight: 700;
        margin-bottom: 10px;
        line-height: 1.3;
    }
    .sk-action-value {
        font-size: 1.75rem;
        font-weight: 700;
        line-height: 1;
        color: #111;
        margin: 0 0 8px;
    }
    .sk-action-hint {
        font-size: .82rem;
        color: #666;
        line-height: 1.35;
    }
    .sk-mini-value {
        font-size: 1.15rem;
        font-weight: 700;
        line-height: 1.1;
        color: #111;
        margin: 0;
    }
    a.sk-mini.is-urgent { border-top-color: #b00020; }
    .sk-secondary-row { margin-top: 2px; }

    .sk-list-row {
        display: flex;
        justify-content: space-between;
        align-items: center;
        gap: 12px;
        padding: 12px 0;
        border-bottom: 1px solid #eef1f6;
    }
    .sk-list-row.compact { padding: 10px 0; }
    .sk-list-row:last-of-type { border-bottom: 0; }
    .sk-empty {
        text-align: center;
        padding: 28px 10px;
        color: #6c757d;
    }
    .sk-empty .fa { font-size: 1.8rem; margin-bottom: 8px; display: block; }
    .sk-empty p { margin: 0; }
    .sk-empty.small-empty { padding: 18px 8px; }
</style>
@endsection
