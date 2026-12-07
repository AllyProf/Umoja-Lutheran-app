<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LocalPurchaseOrderItem extends Model
{
    protected $fillable = [
        'lpo_id',
        'item_name',
        'product_variant_id',
        'quantity',
        'qty_received',
        'unit_price',
        'total_price',
        'unit',
    ];

    protected $appends = ['qty_ordered', 'qty_remaining', 'actual_spent_amount', 'actual_balance'];

    public function lpo()
    {
        return $this->belongsTo(LocalPurchaseOrder::class, 'lpo_id');
    }

    public function productVariant()
    {
        return $this->belongsTo(ProductVariant::class, 'product_variant_id');
    }

    public function getQtyOrderedAttribute()
    {
        if (!$this->product_variant_id) {
            return 0;
        }

        $weeklyQty = SupplierWeeklyOrderItem::whereHas('supplierWeeklyOrder', function ($query) {
            $query->where('lpo_id', $this->lpo_id);
        })->where('product_variant_id', $this->product_variant_id)->sum('quantity');

        $dailyQty = ShoppingListItem::whereHas('shoppingList', function ($query) {
            $query->where('lpo_id', $this->lpo_id);
        })->where('product_variant_id', $this->product_variant_id)->sum('quantity');

        return $weeklyQty + $dailyQty;
    }

    public function getQtyRemainingAttribute()
    {
        return $this->quantity - $this->qty_ordered;
    }

    public function getQtyReceivedAttribute()
    {
        $directReceived = (float) ($this->attributes['qty_received'] ?? 0);

        if (!$this->product_variant_id) {
            return $directReceived;
        }

        $weeklyReceived = SupplierWeeklyOrderItem::whereHas('supplierWeeklyOrder', function ($query) {
            $query->where('lpo_id', $this->lpo_id);
        })->where('product_variant_id', $this->product_variant_id)->sum('qty_received');

        $dailyReceived = ShoppingListItem::whereHas('shoppingList', function ($query) {
            $query->where('lpo_id', $this->lpo_id);
        })->where('product_variant_id', $this->product_variant_id)->where('is_found', true)->sum('purchased_quantity');

        return (float) ($directReceived + $weeklyReceived + $dailyReceived);
    }

    /**
     * Real money spent against this LPO budget line.
     * LPO unit_price/total_price = budget AMOUNT (not unit cost), so never multiply qty_received × unit_price.
     */
    public function getActualSpentAmountAttribute()
    {
        $variantId = (int) ($this->product_variant_id ?? 0);
        $lpoId = (int) $this->lpo_id;
        if ($lpoId <= 0) {
            return 0.0;
        }

        $spent = 0.0;

        // 1) Direct receives from this LPO
        $spent += $this->sumReceiptSpend(
            'Received from LPO #' . $lpoId . ' ·%',
            $variantId
        );

        // 2) Receives from purchase lists linked to this LPO
        $listIds = ShoppingList::where('lpo_id', $lpoId)->pluck('id');
        foreach ($listIds as $listId) {
            $spent += $this->sumReceiptSpend(
                'Received from purchase list #' . $listId . ' ·%',
                $variantId
            );
        }

        // 3) Weekly supplier orders
        if ($variantId > 0) {
            $weeklySpent = SupplierWeeklyOrderItem::whereHas('supplierWeeklyOrder', function ($query) use ($lpoId) {
                $query->where('lpo_id', $lpoId);
            })
                ->where('product_variant_id', $variantId)
                ->get()
                ->sum(function ($item) {
                    return (float) ($item->qty_received * $item->unit_price);
                });
            $spent += (float) $weeklySpent;
        }

        // 4) Fallback: shopping purchased_cost only if nothing received yet for this line
        if ($spent <= 0 && $variantId > 0) {
            $spent += (float) ShoppingListItem::whereHas('shoppingList', function ($query) use ($lpoId) {
                $query->where('lpo_id', $lpoId);
            })
                ->where('product_variant_id', $variantId)
                ->sum('purchased_cost');
        }

        return round((float) $spent, 2);
    }

    protected function sumReceiptSpend(string $notesLike, int $variantId): float
    {
        $query = StockReceipt::query()->where('notes', 'like', $notesLike);
        if ($variantId > 0) {
            $query->where('product_variant_id', $variantId);
        }

        $total = $query
            ->selectRaw('COALESCE(SUM(quantity_received_packages * buying_price_per_bottle), 0) as total')
            ->value('total');

        return (float) $total;
    }

    public function getActualBalanceAttribute()
    {
        return (float) (($this->total_price ?? 0) - $this->actual_spent_amount);
    }

    public function getSpentAmountAttribute()
    {
        return $this->actual_spent_amount;
    }

    public function getRemainingAmountAttribute()
    {
        return $this->actual_balance;
    }
}
