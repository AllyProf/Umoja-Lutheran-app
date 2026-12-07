@php
    $viewMode = $viewMode ?? request('view', 'grid');
    $beverageCategories = ['spirits', 'wines', 'alcoholic_beverage', 'non_alcoholic_beverage', 'energy_drinks', 'water', 'juices', 'hot_beverages', 'cocktails', 'soda', 'soft_drinks'];
@endphp

@if($products->count() > 0)
    <div class="inv-results-meta">
        <span>Showing <strong>{{ $products->count() }}</strong> of <strong>{{ $products->total() }}</strong> products</span>
        @if(request('search'))
            <span class="inv-results-query">for “{{ request('search') }}”</span>
        @endif
    </div>

    <div id="inventoryGrid" class="row {{ $viewMode === 'list' ? 'inv-list-mode' : 'inv-grid-mode' }}">
        @foreach($products as $product)
            @foreach($product->variants as $variant)
                @php
                    $totalStock = (float) $variant->current_stock;
                    $itemsPerPackage = $variant->items_per_package > 0 ? $variant->items_per_package : 1;
                    $packages = floor($totalStock / $itemsPerPackage);
                    $remItems = fmod($totalStock, $itemsPerPackage);
                    $isLowStock = $variant->isLowStock($totalStock);
                    $isBeverage = in_array($product->category, $beverageCategories);
                    $pUnit = $variant->purchasing_unit ?: ($variant->packaging ?: 'Package');
                    $rUnit = $variant->receiving_unit ?: 'pcs';
                    if ($isBeverage && strtolower($rUnit) === 'crate' && strtolower($pUnit) === 'bottle') {
                        $temp = $pUnit; $pUnit = $rUnit; $rUnit = $temp;
                    }
                    $vName = $product->category === 'cleaning_supplies'
                        ? trim(str_ireplace(['(ml)', 'ml', '(l)', 'l'], '', $variant->variant_name))
                        : $variant->variant_name;
                    if (strtolower((string) $vName) === 'standard' || strtolower((string) $vName) === strtolower($product->name) || empty($vName)) {
                        $displayName = $product->name;
                    } else {
                        $displayName = $vName;
                    }
                    $searchBlob = strtolower(trim($product->name . ' ' . $displayName . ' ' . ($product->category ?? '') . ' ' . ($product->category_name ?? '')));
                @endphp
                <div class="{{ $viewMode === 'list' ? 'col-12' : 'col-md-6 col-xl-4' }} mb-3 inv-item"
                     data-name="{{ $searchBlob }}">
                    <div class="inv-card {{ $isLowStock ? 'is-low' : '' }} {{ $viewMode === 'list' ? 'is-list' : '' }}">
                        <div class="inv-card-main">
                            <div class="inv-card-top">
                                <div class="inv-card-titles">
                                    <h5 class="inv-card-title">{{ $displayName }}</h5>
                                    <div class="inv-card-meta">{{ ucfirst($product->category_name) }}</div>
                                </div>
                                @if($isLowStock)
                                    <span class="inv-badge inv-badge-danger">Low stock</span>
                                @elseif($product->category !== 'food' && $product->category !== 'cleaning_supplies' && $variant->measurement && !in_array(strtolower(trim($variant->measurement)), ['ml', '0 ml', '0ml', '0']))
                                    <span class="inv-badge inv-badge-muted">{{ $variant->measurement }}</span>
                                @endif
                            </div>

                            <div class="inv-stock-row">
                                <span class="inv-stock-label">Stock level</span>
                                <span class="inv-stock-value {{ $isLowStock ? 'text-danger' : 'text-success' }}">
                                    @if(($variant->items_per_package > 1 || $isBeverage) && $itemsPerPackage > 0)
                                        @if($packages > 0)
                                            {{ (float) $packages }} {{ $pUnit }}
                                            @if($remItems > 0) + {{ (float) $remItems }} {{ $rUnit }} @endif
                                        @else
                                            {{ (float) $totalStock }} {{ $rUnit }}
                                        @endif
                                    @else
                                        {{ (float) $totalStock }} {{ $rUnit }}
                                    @endif
                                </span>
                            </div>

                            @if(($variant->items_per_package > 1 || $isBeverage) && $product->category !== 'food')
                                <div class="inv-stock-row is-sub">
                                    <span class="inv-stock-label">Total units</span>
                                    <span class="inv-stock-value">{{ number_format($totalStock) }} {{ $rUnit }}</span>
                                </div>
                            @endif

                            @if($isBeverage)
                                <div class="inv-price-row">
                                    <div>
                                        <div class="inv-price-label">Bottle</div>
                                        <div class="inv-price-value">Tsh {{ number_format($variant->selling_price_per_pic ?? 0, 0) }}</div>
                                    </div>
                                    <div>
                                        <div class="inv-price-label">Glass / Tot</div>
                                        <div class="inv-price-value">
                                            {{ $variant->can_sell_as_serving ? 'Tsh ' . number_format($variant->selling_price_per_serving, 0) : 'N/A' }}
                                        </div>
                                    </div>
                                </div>
                            @endif
                        </div>

                        <div class="inv-card-actions">
                            <a href="{{ route('storekeeper.stock-receipts.create', ['product_id' => $product->id, 'variant_id' => $variant->id]) }}"
                               class="btn btn-sm btn-outline-success" title="Receive stock">
                                <i class="fa fa-inbox"></i> Receive
                            </a>
                            <a href="{{ route('storekeeper.transfers.create', ['product_id' => $product->id, 'variant_id' => $variant->id]) }}"
                               class="btn btn-sm btn-outline-warning" title="Distribute">
                                <i class="fa fa-exchange"></i> Issue
                            </a>
                        </div>
                    </div>
                </div>
            @endforeach
        @endforeach
    </div>

    <div class="d-flex justify-content-center mt-3 inv-pagination">
        @include('dashboard.partials.bootstrap-pagination', ['paginator' => $products])
    </div>
@else
    <div class="inv-empty">
        <i class="fa fa-search"></i>
        <h3>No items found</h3>
        <p>Try another name, or clear search and filters.</p>
        <button type="button" class="btn btn-danger rounded-pill px-4" id="invClearFiltersBtn">Clear filters</button>
    </div>
@endif
