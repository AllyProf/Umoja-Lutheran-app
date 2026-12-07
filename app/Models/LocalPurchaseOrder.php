<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LocalPurchaseOrder extends Model
{
    protected $fillable = [
        'start_date',
        'end_date',
        'total_amount',
        'spent_amount',
        'status',
        'storekeeper_id',
        'accountant_id',
        'manager_id',
        'notes',
        'rejection_reason',
    ];

    protected $casts = [
        'start_date' => 'date',
        'end_date' => 'date',
    ];

    public function items()
    {
        return $this->hasMany(LocalPurchaseOrderItem::class, 'lpo_id');
    }

    public function storekeeper()
    {
        return $this->belongsTo(Staff::class, 'storekeeper_id');
    }

    public function accountant()
    {
        return $this->belongsTo(Staff::class, 'accountant_id');
    }

    public function manager()
    {
        return $this->belongsTo(Staff::class, 'manager_id');
    }

    public function supplierOrders()
    {
        return $this->hasMany(SupplierWeeklyOrder::class, 'lpo_id');
    }

    public function shoppingLists()
    {
        return $this->hasMany(ShoppingList::class, 'lpo_id');
    }

    /**
     * Real money spent against this LPO budget (from receipts / purchases).
     * Do not use items.unit_price × qty — that field stores budget amount, not unit cost.
     */
    public function getTotalSpentAmountAttribute()
    {
        if ($this->relationLoaded('items')) {
            return round((float) $this->items->sum(function ($item) {
                return (float) $item->actual_spent_amount;
            }), 2);
        }

        return round((float) $this->items()->get()->sum(function ($item) {
            return (float) $item->actual_spent_amount;
        }), 2);
    }

    public function getRemainingBalanceAttribute()
    {
        return round((float) $this->total_amount - (float) $this->total_spent_amount, 2);
    }
}
