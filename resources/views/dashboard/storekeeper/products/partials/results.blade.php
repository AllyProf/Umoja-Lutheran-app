@php
    $viewMode = $viewMode ?? request('view', 'grid');
    $productCards = $products->map(function ($product) {
        $codes = $product->departments->pluck('code')->filter()->map(fn ($c) => strtolower($c))->all();
        $cat = strtolower((string) $product->category);
        $typ = strtolower((string) $product->type);

        if (in_array('shared', $codes) || count(array_intersect($codes, ['bar', 'kitchen', 'housekeeping'])) >= 3 || $cat === 'general') {
            $deptGroup = 'shared';
            $deptLabel = 'Shared';
            $deptBadge = 'warning';
        } elseif (in_array('housekeeping', $codes) || $cat === 'housekeeping' || $typ === 'housekeeping') {
            $deptGroup = 'housekeeping';
            $deptLabel = 'Housekeeping';
            $deptBadge = 'secondary';
        } else {
            $deptGroup = 'restaurant';
            $deptLabel = 'Restaurant';
            $deptBadge = 'info';
        }

        if (in_array($cat, ['vinywaji', 'alcoholic_beverage', 'non_alcoholic_beverage', 'water', 'juices', 'spirits', 'wines']) || $typ === 'drink') {
            $kindLabel = 'Drinks';
        } elseif (in_array($cat, ['chakula', 'food', 'meat_poultry', 'seafood', 'vegetables', 'dairy', 'kitchen', 'snacks']) || $typ === 'food') {
            $kindLabel = 'Food';
        } elseif ($cat === 'housekeeping' || $typ === 'housekeeping') {
            $kindLabel = 'Housekeeping';
        } elseif ($cat === 'general' || $typ === 'general') {
            $kindLabel = 'General';
        } else {
            $kindLabel = $cat ? ucfirst(str_replace('_', ' ', $cat)) : '—';
        }

        $firstVariant = $product->variants->first();
        $receivingUnit = $firstVariant->receiving_unit ?? 'Pcs';
        $rawSell = strtolower((string) ($firstVariant->selling_unit ?? ''));
        $sellingUnit = in_array($rawSell, ['glass', 'pic', 'serving', 'tot', 'shot', 'cocktail', ''])
            ? 'Pcs'
            : ($firstVariant->selling_unit ?? 'Pcs');
        $buyingPrice = $firstVariant->buying_price ?? 0;
        $sellingPrice = $firstVariant->selling_price_per_pic ?? 0;

        $stockQty = 0.0;
        foreach ($product->variants as $variant) {
            $stockQty += (float) $variant->getCurrentStock();
        }
        $unitLower = strtolower($receivingUnit);
        $isWholeUnit = in_array($unitLower, ['pcs', 'pc', 'piece', 'pieces', 'unit', 'units', 'bottle', 'bottles', 'pic'], true)
            || !preg_match('/kg|litre|liter|gram|ml/i', $receivingUnit);
        $stockDisplay = $isWholeUnit
            ? number_format((int) round(max(0, $stockQty)))
            : rtrim(rtrim(number_format(max(0, $stockQty), 2, '.', ','), '0'), '.');

        return [
            'product' => $product,
            'deptGroup' => $deptGroup,
            'deptLabel' => $deptLabel,
            'deptBadge' => $deptBadge,
            'kindLabel' => $kindLabel,
            'usage' => $product->usage ?? 'for_sale',
            'is_returnable' => (bool) ($product->is_returnable ?? false),
            'receivingUnit' => $receivingUnit,
            'sellingUnit' => $sellingUnit,
            'buyingPrice' => $buyingPrice,
            'sellingPrice' => $sellingPrice,
            'stockQty' => $stockQty,
            'stockDisplay' => $stockDisplay,
            'stockLow' => $stockQty <= 0,
        ];
    });
@endphp

@if($products->count() > 0)
    <div class="prd-results-meta">
        <span>Showing <strong>{{ $products->count() }}</strong> of <strong>{{ $products->total() }}</strong> products</span>
        @if(request('search'))
            <span class="prd-results-query">for “{{ request('search') }}”</span>
        @endif
    </div>

    <div id="productsGrid" class="prd-grid {{ $viewMode === 'list' ? 'd-none' : '' }}">
        @foreach($productCards as $card)
            @php $product = $card['product']; @endphp
            <div class="prd-card product-row {{ $card['stockLow'] ? 'is-low' : '' }}"
                 data-name="{{ strtolower($product->name) }}"
                 data-dept="{{ $card['deptGroup'] }}">
                <div class="prd-card-main">
                    <div class="prd-card-top">
                        <div class="prd-card-titles">
                            <h5 class="prd-card-title">{{ $product->name }}</h5>
                            <div class="prd-card-badges">
                                <span class="prd-badge prd-badge-{{ $card['deptBadge'] }}">{{ $card['deptLabel'] }}</span>
                                @if($card['usage'] === 'internal')
                                    <span class="prd-badge prd-badge-muted">Internal</span>
                                @else
                                    <span class="prd-badge prd-badge-success">For sale</span>
                                @endif
                                @if($card['is_returnable'])
                                    <span class="prd-badge prd-badge-info"><i class="fa fa-undo"></i> Returnable</span>
                                @endif
                            </div>
                        </div>
                    </div>

                    <div class="prd-meta-grid">
                        <div>
                            <span class="prd-meta-label">In stock</span>
                            <strong class="{{ $card['stockLow'] ? 'text-danger' : 'text-success' }}">
                                {{ $card['stockDisplay'] }} {{ $card['receivingUnit'] }}
                            </strong>
                        </div>
                        <div>
                            <span class="prd-meta-label">Receive</span>
                            <strong>{{ $card['receivingUnit'] }}</strong>
                        </div>
                        @if($card['usage'] === 'for_sale')
                            <div>
                                <span class="prd-meta-label">Sell unit</span>
                                <strong>{{ $card['sellingUnit'] }}</strong>
                            </div>
                        @endif
                        <div>
                            <span class="prd-meta-label">Buy</span>
                            <strong>{{ number_format($card['buyingPrice']) }} TZS</strong>
                        </div>
                        @if($card['usage'] === 'for_sale')
                            <div>
                                <span class="prd-meta-label">Sell price</span>
                                <strong>{{ number_format($card['sellingPrice']) }} TZS</strong>
                            </div>
                        @endif
                    </div>
                </div>
                <div class="prd-card-actions">
                    <a href="{{ route('storekeeper.products.edit', $product->id) }}" class="btn btn-sm btn-outline-primary">
                        <i class="fa fa-edit"></i> Edit
                    </a>
                    <form action="{{ route('storekeeper.products.destroy', $product->id) }}"
                          method="POST" class="d-inline"
                          onsubmit="return confirm('Delete this product and all its sizes?');">
                        @csrf
                        @method('DELETE')
                        <button type="submit" class="btn btn-sm btn-outline-danger" title="Delete">
                            <i class="fa fa-trash"></i>
                        </button>
                    </form>
                </div>
            </div>
        @endforeach
    </div>

    <div id="productsList" class="table-responsive {{ $viewMode === 'list' ? '' : 'd-none' }}">
        <table class="table table-hover mb-0 prd-table">
            <thead>
                <tr>
                    <th>Product</th>
                    <th>Department</th>
                    <th>Usage</th>
                    <th class="text-center">In stock</th>
                    <th>Units</th>
                    <th class="text-right">Actions</th>
                </tr>
            </thead>
            <tbody>
                @foreach($productCards as $card)
                    @php $product = $card['product']; @endphp
                    <tr class="product-row"
                        data-name="{{ strtolower($product->name) }}"
                        data-dept="{{ $card['deptGroup'] }}">
                        <td>
                            <strong class="prd-list-name">{{ $product->name }}</strong>
                            <small class="d-block text-muted">
                                Buy {{ number_format($card['buyingPrice']) }} TZS
                                @if($card['usage'] === 'for_sale')
                                    · Sell {{ number_format($card['sellingPrice']) }} TZS
                                @endif
                            </small>
                        </td>
                        <td><span class="prd-badge prd-badge-{{ $card['deptBadge'] }}">{{ $card['deptLabel'] }}</span></td>
                        <td>
                            @if($card['usage'] === 'internal')
                                <span class="prd-badge prd-badge-muted">Internal</span>
                            @else
                                <span class="prd-badge prd-badge-success">For sale</span>
                            @endif
                            @if($card['is_returnable'])
                                <span class="prd-badge prd-badge-info ml-1"><i class="fa fa-undo"></i> Returnable</span>
                            @endif
                        </td>
                        <td class="text-center">
                            <strong class="{{ $card['stockLow'] ? 'text-danger' : 'text-success' }}">{{ $card['stockDisplay'] }}</strong>
                            <small class="d-block text-muted">{{ $card['receivingUnit'] }}</small>
                        </td>
                        <td>
                            <small class="text-muted">In:</small> {{ $card['receivingUnit'] }}
                            @if($card['usage'] === 'for_sale')
                                <br><small class="text-muted">Out:</small> {{ $card['sellingUnit'] }}
                            @endif
                        </td>
                        <td class="text-right text-nowrap">
                            <a href="{{ route('storekeeper.products.edit', $product->id) }}" class="btn btn-sm btn-outline-primary">
                                <i class="fa fa-edit"></i> Edit
                            </a>
                            <form action="{{ route('storekeeper.products.destroy', $product->id) }}"
                                  method="POST" class="d-inline"
                                  onsubmit="return confirm('Delete this product and all its sizes?');">
                                @csrf
                                @method('DELETE')
                                <button type="submit" class="btn btn-sm btn-outline-danger" title="Delete">
                                    <i class="fa fa-trash"></i>
                                </button>
                            </form>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>

    <div class="d-flex justify-content-center mt-3 prd-pagination">
        @include('dashboard.partials.bootstrap-pagination', ['paginator' => $products])
    </div>
@else
    <div class="prd-empty">
        <i class="fa fa-cubes"></i>
        <h3>No products found</h3>
        <p>Try another name, or clear search and filters.</p>
        <div class="d-flex justify-content-center flex-wrap" style="gap:8px;">
            <button type="button" class="btn btn-danger rounded-pill px-4" id="prdClearFiltersBtn">Clear filters</button>
            <a href="{{ route('storekeeper.products.create') }}" class="btn btn-outline-secondary rounded-pill px-4">
                <i class="fa fa-plus"></i> Register product
            </a>
        </div>
    </div>
@endif
