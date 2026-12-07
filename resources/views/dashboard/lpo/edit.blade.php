@extends('dashboard.layouts.app')

@section('content')
@php
    $formatVariantLabel = function ($product, $variant) {
        $name = $product->name ?? 'Item';
        $vName = trim((string) ($variant->variant_name ?? ''));
        if ($vName !== '' && !in_array(strtolower($vName), ['standard', 'std', 'default', 'n/a', 'na', '-'])) {
            return $name . ' · ' . $vName;
        }
        return $name;
    };

    $catalog = [];
    foreach ($products as $product) {
        foreach ($product->variants as $variant) {
            $catalog[] = [
                'id' => $variant->id,
                'name' => $formatVariantLabel($product, $variant),
                'unit' => $variant->receiving_unit ?: ($variant->purchasing_unit ?: 'Pcs'),
                'price' => (float) ($variant->latest_cost ?? $variant->getLatestUnitCost()),
                'category' => $product->category_name ?? ($product->category ?? ''),
            ];
        }
    }
@endphp

<div class="app-title">
    <div>
        <h1><i class="fa fa-edit"></i>
            {{ ($role ?? '') === 'accountant' ? 'Adjust' : 'Edit' }} LPO Budget Items: #{{ $lpo->id }}
        </h1>
        <p>
            Period: {{ $lpo->start_date->format('M d, Y') }} to {{ $lpo->end_date->format('M d, Y') }}
            @if(($role ?? '') === 'accountant')
                · <span class="text-warning">Accountant review — add/remove items, then Accept or Reject on the details page</span>
            @elseif($lpo->status === 'rejected')
                · <span class="text-danger">Returned by accountant — revise then resend</span>
            @endif
        </p>
    </div>
    <ul class="app-breadcrumb breadcrumb">
        <li class="breadcrumb-item"><i class="fa fa-home fa-lg"></i></li>
        <li class="breadcrumb-item"><a href="{{ route('lpo.index') }}">LPO Budgets</a></li>
        <li class="breadcrumb-item">Edit Items</li>
    </ul>
</div>

<div class="row">
    <div class="col-md-12">
        <div class="tile">
            <div class="tile-title-w-btn border-bottom pb-2">
                <h3 class="title">Budgeted Items</h3>
                <div class="btn-group">
                    <button type="button" class="btn btn-info mr-2" id="addAllItemsBtn">
                        <i class="fa fa-list"></i> Add All Stock Items
                    </button>
                    <button type="button" class="btn btn-primary" id="addItemBtn">
                        <i class="fa fa-plus"></i> Add Row
                    </button>
                </div>
            </div>

            <div class="tile-body pt-3">
                <form action="{{ route('lpo.update', $lpo->id) }}" method="POST" id="lpoForm">
                    @csrf
                    @method('PUT')

                    <div class="table-responsive">
                        <table class="table table-bordered" id="itemsTable">
                            <thead class="bg-light">
                                <tr>
                                    <th>Item Name / Product</th>
                                    <th style="width: 200px;">Estimated Amount (TZS)</th>
                                    <th style="width: 72px;"></th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse($lpo->items as $index => $item)
                                    @php
                                        $cleanName = preg_replace('/\s*[\(\-·]\s*standard\s*\)?\s*$/i', '', $item->item_name);
                                        $cleanName = trim(preg_replace('/\s+/', ' ', $cleanName));
                                    @endphp
                                    <tr class="item-row">
                                        <td>
                                            <div class="lpo-item-search">
                                                <i class="fa fa-search lpo-search-icon"></i>
                                                <input type="text"
                                                    name="items[{{ $index }}][item_name]"
                                                    class="form-control item-name"
                                                    value="{{ $cleanName }}"
                                                    placeholder="Type to search product…"
                                                    autocomplete="off"
                                                    required>
                                            </div>
                                            <input type="hidden" name="items[{{ $index }}][product_variant_id]"
                                                value="{{ $item->product_variant_id }}" class="variant-id">
                                            <input type="hidden" name="items[{{ $index }}][quantity]"
                                                class="quantity" value="{{ $item->quantity > 0 ? $item->quantity : 1 }}">
                                            <input type="hidden" name="items[{{ $index }}][unit]"
                                                class="unit-input" value="{{ $item->unit }}">
                                        </td>
                                        <td>
                                            <input type="number"
                                                name="items[{{ $index }}][unit_price]"
                                                class="form-control unit-price"
                                                value="{{ $item->unit_price }}"
                                                min="0"
                                                step="0.01"
                                                placeholder="0">
                                        </td>
                                        <td class="text-center align-middle">
                                            <button type="button" class="btn btn-danger btn-sm remove-row">
                                                <i class="fa fa-trash"></i>
                                            </button>
                                        </td>
                                    </tr>
                                @empty
                                    <tr class="item-row">
                                        <td>
                                            <div class="lpo-item-search">
                                                <i class="fa fa-search lpo-search-icon"></i>
                                                <input type="text"
                                                    name="items[0][item_name]"
                                                    class="form-control item-name"
                                                    placeholder="Type to search product…"
                                                    autocomplete="off"
                                                    required>
                                            </div>
                                            <input type="hidden" name="items[0][product_variant_id]" class="variant-id">
                                            <input type="hidden" name="items[0][quantity]" class="quantity" value="1">
                                            <input type="hidden" name="items[0][unit]" class="unit-input" value="">
                                        </td>
                                        <td>
                                            <input type="number"
                                                name="items[0][unit_price]"
                                                class="form-control unit-price"
                                                value="0"
                                                min="0"
                                                step="0.01"
                                                placeholder="0">
                                        </td>
                                        <td class="text-center align-middle">
                                            <button type="button" class="btn btn-danger btn-sm remove-row">
                                                <i class="fa fa-trash"></i>
                                            </button>
                                        </td>
                                    </tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>

                    <p class="text-muted small mb-3">
                        <i class="fa fa-info-circle"></i>
                        Type a product name to pick from stock. Estimated amount is the total budget for that item (not unit price). Quantity and unit price are set later on the purchase list.
                    </p>

                    <div class="form-group mt-3">
                        <label class="font-weight-bold">Budget Notes</label>
                        <textarea name="notes" class="form-control" rows="3">{{ $lpo->notes }}</textarea>
                    </div>

                    <div class="tile-footer border-top pt-3 mt-4">
                        <button class="btn btn-primary btn-lg" type="submit">
                            <i class="fa fa-save"></i> Save Budget Items
                        </button>
                        <a href="{{ route('lpo.show', $lpo->id) }}" class="btn btn-secondary btn-lg ml-2">Cancel</a>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>

<script type="text/template" id="rowTemplate">
    <tr class="item-row">
        <td>
            <div class="lpo-item-search">
                <i class="fa fa-search lpo-search-icon"></i>
                <input type="text"
                    name="items[{index}][item_name]"
                    class="form-control item-name"
                    placeholder="Type to search product…"
                    autocomplete="off"
                    required>
            </div>
            <input type="hidden" name="items[{index}][product_variant_id]" class="variant-id">
            <input type="hidden" name="items[{index}][quantity]" class="quantity" value="1">
            <input type="hidden" name="items[{index}][unit]" class="unit-input" value="">
        </td>
        <td>
            <input type="number"
                name="items[{index}][unit_price]"
                class="form-control unit-price"
                value="0"
                min="0"
                step="0.01"
                placeholder="0">
        </td>
        <td class="text-center align-middle">
            <button type="button" class="btn btn-danger btn-sm remove-row"><i class="fa fa-trash"></i></button>
        </td>
    </tr>
</script>
@endsection

@section('scripts')
<style>
    .lpo-item-search {
        position: relative;
    }
    .lpo-search-icon {
        position: absolute;
        left: 12px;
        top: 50%;
        transform: translateY(-50%);
        color: #888;
        z-index: 2;
        pointer-events: none;
    }
    #itemsTable .item-name {
        font-weight: 600;
        padding-left: 36px;
        height: 42px;
    }
    #itemsTable .item-name:focus,
    #itemsTable .unit-price:focus {
        border-color: #8B0000;
        box-shadow: 0 0 0 2px rgba(139, 0, 0, .12);
    }
    #itemsTable .unit-price {
        height: 42px;
        font-weight: 600;
    }
    #lpoSuggestPortal {
        position: fixed;
        z-index: 99999;
        background: #fff;
        border: 1px solid #ddd;
        max-height: 280px;
        overflow-y: auto;
        box-shadow: 0 10px 28px rgba(16, 24, 40, .18);
        display: none;
    }
    #lpoSuggestPortal.is-open { display: block; }
    .lpo-suggest-item {
        display: block;
        width: 100%;
        text-align: left;
        border: 0;
        border-bottom: 1px solid #f0f0f0;
        background: #fff;
        padding: 10px 12px;
        cursor: pointer;
    }
    .lpo-suggest-item:last-child { border-bottom: 0; }
    .lpo-suggest-item:hover,
    .lpo-suggest-item.is-active {
        background: #fff5f5;
    }
    .lpo-suggest-item strong {
        display: block;
        color: #8B0000;
        font-size: .95rem;
    }
    .lpo-suggest-item span {
        display: block;
        color: #777;
        font-size: .78rem;
        margin-top: 2px;
    }
    .lpo-suggest-empty {
        padding: 12px;
        color: #888;
        font-size: .9rem;
    }
</style>
<script src="{{ asset('dashboard_assets/js/plugins/sweetalert.min.js') }}"></script>
<script>
$(document).ready(function () {
    let rowCount = {{ $lpo->items->count() ?: 1 }};
    const catalog = @json($catalog);
    let $activeInput = null;
    const $portal = $('<div id="lpoSuggestPortal"></div>').appendTo('body');

    function cleanVariantLabel(productName, variantName) {
        const name = (productName || 'Item').trim();
        const v = (variantName || '').trim();
        const skip = ['standard', 'std', 'default', 'n/a', 'na', '-', ''];
        if (!v || skip.includes(v.toLowerCase())) {
            return name;
        }
        return name + ' · ' + v;
    }

    function hideAllSuggest() {
        $portal.removeClass('is-open').empty();
        $activeInput = null;
    }

    function positionPortal($input) {
        const rect = $input[0].getBoundingClientRect();
        const width = Math.max(rect.width, 280);
        let top = rect.bottom + 4;
        const spaceBelow = window.innerHeight - rect.bottom;
        $portal.css({
            left: rect.left + 'px',
            width: width + 'px',
            top: top + 'px',
            maxHeight: Math.min(280, Math.max(140, spaceBelow - 12)) + 'px'
        });
        // If almost no space below, flip above
        if (spaceBelow < 120 && rect.top > 160) {
            const h = Math.min(280, rect.top - 12);
            $portal.css({
                top: (rect.top - h - 4) + 'px',
                maxHeight: h + 'px'
            });
        }
    }

    function selectedVariantIds() {
        const ids = [];
        $('.variant-id').each(function () {
            const v = $(this).val();
            if (v) ids.push(String(v));
        });
        return ids;
    }

    function renderSuggest($input, term) {
        $activeInput = $input;
        const $row = $input.closest('tr');
        const q = (term || '').trim().toLowerCase();
        if (q.length < 1) {
            hideAllSuggest();
            return;
        }

        const taken = selectedVariantIds();
        const currentId = String($row.find('.variant-id').val() || '');
        const matches = catalog.filter(function (item) {
            if (taken.includes(String(item.id)) && String(item.id) !== currentId) {
                return false;
            }
            return (item.name || '').toLowerCase().indexOf(q) !== -1
                || (item.category || '').toLowerCase().indexOf(q) !== -1;
        }).slice(0, 12);

        if (!matches.length) {
            $portal.html('<div class="lpo-suggest-empty">No products found for “' + $('<div>').text(term).html() + '”</div>');
            positionPortal($input);
            $portal.addClass('is-open');
            return;
        }

        const html = matches.map(function (item, idx) {
            return '<button type="button" class="lpo-suggest-item' + (idx === 0 ? ' is-active' : '') + '"'
                + ' data-id="' + item.id + '"'
                + ' data-name="' + $('<div>').text(item.name).html() + '"'
                + ' data-unit="' + $('<div>').text(item.unit || '').html() + '"'
                + ' data-price="' + item.price + '">'
                + '<strong>' + $('<div>').text(item.name).html() + '</strong>'
                + '<span>' + $('<div>').text((item.category || 'Product') + (item.unit ? ' · ' + item.unit : '')).html() + '</span>'
                + '</button>';
        }).join('');

        $portal.html(html);
        positionPortal($input);
        $portal.addClass('is-open');
    }

    function pickProduct($row, data) {
        $row.find('.item-name').val(data.name || '');
        $row.find('.variant-id').val(data.id || '');
        $row.find('.unit-input').val(data.unit || '');
        // Estimated amount is TOTAL budget — leave for user to enter (do not use unit cost)
        if (!$row.find('.unit-price').val() || parseFloat($row.find('.unit-price').val()) <= 0) {
            $row.find('.unit-price').val('');
            $row.find('.unit-price').attr('placeholder', 'e.g. 40000');
        }
        if (!$row.find('.quantity').val() || parseFloat($row.find('.quantity').val()) <= 0) {
            $row.find('.quantity').val(1);
        }
        hideAllSuggest();
        $row.find('.unit-price').focus();
    }

    $('#addItemBtn').click(function () {
        let template = $('#rowTemplate').html().replace(/\{index\}/g, rowCount);
        $('#itemsTable tbody').append(template);
        rowCount++;
        $('#itemsTable tbody tr:last .item-name').focus();
    });

    $(document).on('click', '.remove-row', function () {
        if ($('.item-row').length > 1) {
            $(this).closest('tr').remove();
            hideAllSuggest();
        }
    });

    $(document).on('input', '.item-name', function () {
        const $input = $(this);
        const $row = $input.closest('tr');
        if ($row.find('.variant-id').val()) {
            const currentName = ($input.val() || '').trim().toLowerCase();
            const matched = catalog.find(function (item) {
                return String(item.id) === String($row.find('.variant-id').val());
            });
            if (!matched || (matched.name || '').toLowerCase() !== currentName) {
                $row.find('.variant-id').val('');
            }
        }
        renderSuggest($input, $input.val());
    });

    $(document).on('focus', '.item-name', function () {
        renderSuggest($(this), $(this).val());
    });

    $(document).on('keydown', '.item-name', function (e) {
        if (!$portal.hasClass('is-open')) return;

        const $items = $portal.find('.lpo-suggest-item');
        if (!$items.length) return;

        let $active = $items.filter('.is-active');
        if (e.key === 'ArrowDown') {
            e.preventDefault();
            if (!$active.length) {
                $items.first().addClass('is-active');
            } else {
                $active.removeClass('is-active');
                const $next = $active.nextAll('.lpo-suggest-item').first();
                ($next.length ? $next : $items.first()).addClass('is-active');
            }
        } else if (e.key === 'ArrowUp') {
            e.preventDefault();
            if (!$active.length) {
                $items.last().addClass('is-active');
            } else {
                $active.removeClass('is-active');
                const $prev = $active.prevAll('.lpo-suggest-item').first();
                ($prev.length ? $prev : $items.last()).addClass('is-active');
            }
        } else if (e.key === 'Enter') {
            if ($active.length) {
                e.preventDefault();
                $active.trigger('mousedown');
            }
        } else if (e.key === 'Escape') {
            hideAllSuggest();
        }
    });

    $(document).on('mousedown', '#lpoSuggestPortal .lpo-suggest-item', function (e) {
        e.preventDefault();
        if (!$activeInput || !$activeInput.length) return;
        const $btn = $(this);
        pickProduct($activeInput.closest('tr'), {
            id: $btn.data('id'),
            name: $btn.data('name'),
            unit: $btn.data('unit'),
            price: $btn.data('price'),
        });
    });

    $(document).on('mousedown', function (e) {
        if (!$(e.target).closest('.lpo-item-search, #lpoSuggestPortal').length) {
            hideAllSuggest();
        }
    });

    $(window).on('scroll resize', function () {
        if ($activeInput && $portal.hasClass('is-open')) {
            positionPortal($activeInput);
        }
    });

    $('#addAllItemsBtn').click(function () {
        Swal.fire({
            title: 'Add All Stock Items?',
            text: 'This will add every registered stock item to this budget.',
            icon: 'question',
            showCancelButton: true,
            confirmButtonText: 'Yes, Add All'
        }).then((result) => {
            if (!result.isConfirmed) return;

            if ($('.item-row').length === 1 && !$('.item-row').find('.item-name').val()) {
                $('#itemsTable tbody').empty();
            }

            const existing = selectedVariantIds();
            let products = @json($products);
            products.forEach(p => {
                (p.variants || []).forEach(v => {
                    if (existing.includes(String(v.id))) return;
                    let template = $('#rowTemplate').html().replace(/\{index\}/g, rowCount);
                    let $row = $(template);
                    let displayName = cleanVariantLabel(p.name, v.variant_name);
                    let vUnit = v.primary_unit || v.receiving_unit || v.purchasing_unit || '';
                    let vPrice = v.latest_cost || 0;

                    $row.find('.item-name').val(displayName);
                    $row.find('.variant-id').val(v.id);
                    $row.find('.unit-input').val(vUnit);
                    $row.find('.unit-price').val('');
                    $row.find('.unit-price').attr('placeholder', 'e.g. 40000');
                    $row.find('.quantity').val(1);

                    $('#itemsTable tbody').append($row);
                    rowCount++;
                    existing.push(String(v.id));
                });
            });
            Swal.fire('Added!', 'All stock items have been added to the list.', 'success');
        });
    });
});
</script>
@endsection
