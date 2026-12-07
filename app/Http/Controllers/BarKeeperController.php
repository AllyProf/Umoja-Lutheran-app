<?php

namespace App\Http\Controllers;

use App\Models\StockTransfer;
use App\Models\ServiceRequest;
use App\Models\ShiftClosure;
use App\Support\CounterShiftContext;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class BarKeeperController extends Controller
{
    /**
     * Bar Keeper Dashboard
     */
    public function dashboard()
    {
        $user = Auth::guard('staff')->user();

        // Get pending transfers for this bar keeper
        $pendingTransfers = StockTransfer::with(['product', 'productVariant', 'transferredBy'])
            ->where('received_by', $user->id)
            ->where('status', 'pending')
            ->orderBy('transfer_date', 'desc')
            ->orderBy('created_at', 'desc')
            ->paginate(20);

        // Get completed transfers (recent)
        $completedTransfers = StockTransfer::with(['product', 'productVariant', 'transferredBy'])
            ->where('received_by', $user->id)
            ->where('status', 'completed')
            ->orderBy('received_at', 'desc')
            ->limit(10)
            ->get();

        $barCategories = ['drinks', 'non_alcoholic_beverage', 'water', 'juices', 'energy_drinks', 'hot_beverages', 'food', 'restaurant', 'traditional', 'bites', 'snacks', 'chai', 'fruit_salad', 'soft_drinks', 'beers', 'wines', 'spirits', 'cocktails', 'liquor', 'breakfast', 'lunch', 'dinner', 'supplies', 'equipment', 'sauces'];

        // Counter "current orders" = TODAY only.
        // Older unpaid walk-ins must NOT mix into today's bill (use Debts page).
        $today = now()->toDateString();
        $pendingOrders = \App\Models\ServiceRequest::with(['booking.room', 'service'])
            ->where(function ($q) use ($barCategories) {
                $q->whereHas('service', function ($query) use ($barCategories) {
                    $query->whereIn('category', $barCategories);
                })->orWhereIn('service_id', [3, 4]); // Generic Bar (3) and Generic Food (4)
            })
            ->where(function ($query) {
                // All pending orders (from waiters, guests, etc.)
                $query->where('status', 'pending')
                    // OR approved orders waiting to be served
                    ->orWhere('status', 'approved')
                    // OR completed orders unpaid at counter
                    ->orWhere(function ($q) {
                        $q->where('status', 'completed')
                            ->where('payment_status', 'pending');
                    })
                    // OR room charges still unpaid at reception (not paid yet)
                    ->orWhere(function ($q) {
                        $q->where('status', 'completed')
                            ->where('payment_status', 'room_charge');
                    });
                // Note: paid_at_reception orders are excluded — once paid they leave this list
            })
            ->where(function ($q) use ($today) {
                $q->whereDate('requested_at', $today)
                    ->orWhereDate('created_at', $today);
            })
            ->orderBy('requested_at', 'desc')
            ->get();

        // Statistics
        $totalPending = StockTransfer::where('received_by', $user->id)
            ->where('status', 'pending')
            ->count();

        $totalCompleted = StockTransfer::where('received_by', $user->id)
            ->where('status', 'completed')
            ->count();

        $totalProducts = StockTransfer::where('received_by', $user->id)
            ->where('status', 'completed')
            ->distinct('product_id')
            ->count('product_id');

        $totalPendingOrders = $pendingOrders->count();

        $isProxySeller = CounterShiftContext::isProxySeller($user);
        $activeCounterShifts = $isProxySeller ? CounterShiftContext::activeCounterShifts() : collect();
        $activeShift = CounterShiftContext::resolveOperatingShift($user);
        $staffId = $activeShift
            ? (int) CounterShiftContext::saleOwnerStaffId($user, $activeShift)
            : (int) Auth::guard('staff')->id();

        // Completed/paid sales for verification — current shift when open, otherwise today
        // Exclude reception-paid room bills (cash goes via reception → cashier, not counter)
        $completedSalesQuery = \App\Models\ServiceRequest::with(['booking.room', 'service'])
            ->where(function ($q) use ($barCategories) {
                $q->whereHas('service', function ($query) use ($barCategories) {
                    $query->whereIn('category', $barCategories);
                })->orWhereIn('service_id', [3, 4]);
            })
            ->where('status', 'completed')
            ->where('payment_status', 'paid')
            ->where(function ($q) {
                $q->whereNull('service_specific_data->paid_at_reception')
                    ->orWhere('service_specific_data->paid_at_reception', false);
            })
            ->where('approved_by', $staffId);

        if ($activeShift) {
            $this->scopeSalesForShift($completedSalesQuery, $staffId, $activeShift);
        } else {
            $completedSalesQuery->whereDate('completed_at', now()->toDateString());
        }

        $salesForSummary = (clone $completedSalesQuery)->orderBy('completed_at', 'desc')->get();
        $salesSummary = $salesForSummary->groupBy(function ($sale) {
            if ($sale->is_walk_in) {
                return 'Walk-in: ' . ($sale->walk_in_name ?: 'Guest');
            }
            $room = $sale->booking?->room?->room_number;
            $guest = $sale->booking?->guest_name;

            return $room ? ('Room ' . $room . ($guest ? ' — ' . $guest : '')) : ($guest ?: 'Guest');
        })->map(function ($rows, $label) {
            return [
                'label' => $label,
                'orders' => $rows->count(),
                'qty' => (float) $rows->sum('quantity'),
                'total' => (float) $rows->sum('total_price_tsh'),
            ];
        })->sortByDesc('total')->values();

        $completedSales = $completedSalesQuery
            ->orderBy('completed_at', 'desc')
            ->paginate(20)
            ->withQueryString()
            ->fragment('sales-history');

        // Calculate Current Shift Revenue (Only if shift is active)
        $todayRevenue = 0;
        if ($activeShift) {
            $todayRevenue = (float) $this->scopeSalesForShift(
                ServiceRequest::where('payment_status', 'paid')
                    ->where('status', 'completed')
                    ->where(function ($q) {
                        $q->whereNull('service_specific_data->paid_at_reception')
                            ->orWhere('service_specific_data->paid_at_reception', false);
                    })
                    ->where(function ($q) use ($barCategories) {
                        $q->whereHas('service', fn ($query) => $query->whereIn('category', $barCategories))
                            ->orWhereIn('service_id', [3, 4]);
                    }),
                $staffId,
                $activeShift
            )->sum('total_price_tsh');
        }

        // Get active ceremonies (registered by reception today)
        $activeCeremonies = \App\Models\DayService::with(['serviceRequests.service'])
            ->where(function ($query) {
                $query->where('service_type', 'LIKE', '%ceremony%')
                    ->orWhere('service_type', 'LIKE', '%ceremory%')
                    ->orWhere('service_type', 'LIKE', '%birthday%');
            })
            ->whereDate('service_date', now()->toDateString())
            ->get();

        // --- Walk-in Sale Menu Items (POS) ---
        // Match logic from customer restaurant page for consistency
        $barCategories = ['drinks', 'non_alcoholic_beverage', 'water', 'juices', 'energy_drinks', 'hot_beverages', 'food', 'restaurant', 'traditional', 'bites', 'snacks', 'chai', 'fruit_salad', 'soft_drinks', 'beers', 'wines', 'spirits', 'cocktails', 'liquor', 'breakfast', 'lunch', 'dinner', 'supplies', 'equipment', 'sauces'];

        // 1. Calculate stock levels from transfers and sales
        $allTransfers = \App\Models\StockTransfer::where('status', 'completed')->get();
        $allSales = \App\Models\ServiceRequest::where('status', 'completed')
            ->whereHas('service', function ($q) use ($barCategories) {
                $q->whereIn('category', $barCategories);
            })->get();

        $stockLevels = [];
        foreach ($allTransfers as $t) {
            $vid = $t->product_variant_id;
            if (!isset($stockLevels[$vid]))
                $stockLevels[$vid] = 0;
            $itemsPerPkg = $t->productVariant->items_per_package ?? 1;
            $pics = ($t->quantity_unit === 'packages') ? ($t->quantity_transferred * $itemsPerPkg) : $t->quantity_transferred;
            $stockLevels[$vid] += $pics;
        }

        foreach ($allSales as $s) {
            $meta = $s->service_specific_data;
            $vid = $meta['product_variant_id'] ?? ($meta['variant_id'] ?? null);
            if ($vid && isset($stockLevels[$vid])) {
                $variant = \App\Models\ProductVariant::find($vid);
                if ($variant) {
                    $unitPrice = (float) $s->unit_price_tsh;
                    $isPicSale = abs($unitPrice - (float) $variant->selling_price_per_pic) < 100;
                    if ($isPicSale) {
                        $stockLevels[$vid] -= $s->quantity;
                    } else {
                        $servingsPerPic = $variant->servings_per_pic > 0 ? $variant->servings_per_pic : 1;
                        $stockLevels[$vid] -= ($s->quantity / $servingsPerPic);
                    }
                }
            }
        }

        // 2. Fetch Products and group options
        $products = \App\Models\Product::whereIn('category', $barCategories)
            ->with(['variants'])
            ->get();

        $drinks = [];
        foreach ($products as $product) {
            foreach ($product->variants as $variant) {
                // Filter out hidden items for bar keeper
                if (!$variant->is_visible_to_bar) {
                    continue;
                }
                $options = [];
                // Option A: Bottle (PIC)
                if ($variant->can_sell_as_pic && $variant->selling_price_per_pic > 0) {
                    $options[] = (object) [
                        'type' => $variant->packaging ?: 'Bottle',
                        'method' => 'pic',
                        'price' => (float) $variant->selling_price_per_pic
                    ];
                }
                // Option B: Glass (Serving)
                if ($variant->can_sell_as_serving && $variant->selling_price_per_serving > 0) {
                    $options[] = (object) [
                        'type' => $variant->selling_unit_name ?: 'Glass',
                        'method' => 'serving',
                        'price' => (float) $variant->selling_price_per_serving
                    ];
                }

                // Fallback for legacy items
                if (empty($options)) {
                    $latestReceipt = \App\Models\StockReceipt::where('product_variant_id', $variant->id)->orderBy('received_date', 'desc')->first();
                    $price = $latestReceipt ? $latestReceipt->selling_price_per_bottle : 0;
                    if ($price > 0) {
                        $options[] = (object) ['type' => 'Bottle', 'method' => 'pic', 'price' => (float) $price];
                    }
                }

                if (!empty($options)) {
                    $currentStock = $stockLevels[$variant->id] ?? 0;
                    $imgPath = $variant->image ?: $product->image;
                    // Verify if file actually exists in public storage
                    if ($imgPath && !file_exists(public_path('storage/' . $imgPath))) {
                        $imgPath = null;
                    }

                    $drinks[] = (object) [
                        'product_id' => $product->id,
                        'variant_id' => $variant->id,
                        'name' => ($variant->variant_name ?: $product->name) . ($variant->measurement ? ' (' . $variant->measurement . ')' : ''),
                        'category' => $product->category,
                        'image' => $imgPath,
                        'options' => $options,
                        'current_stock' => $currentStock,
                        'is_product' => true
                    ];
                }
            }
        }

        // 3. Include Services that overlap with drinks
        $serviceDrinks = \App\Models\Service::whereIn('category', $barCategories)->where('is_active', true)->get();
        foreach ($serviceDrinks as $service) {
            $alreadyAdded = false;
            foreach ($drinks as $drink) {
                if (str_contains(strtolower($service->name), strtolower($drink->name))) {
                    $alreadyAdded = true;
                    break;
                }
            }
            if (!$alreadyAdded) {
                $drinks[] = (object) [
                    'id' => $service->id,
                    'variant_id' => null,
                    'name' => $service->name,
                    'category' => $service->category,
                    'options' => [(object) ['type' => 'Unit', 'method' => 'pic', 'price' => (float) $service->price_tsh]],
                    'image' => null,
                    'current_stock' => 999,
                    'is_product' => false,
                    'service_id' => $service->id
                ];
            }
        }

        // 4. Group Food Recipes for Dynamic POS integration
        $recipes = \App\Models\Recipe::where('is_available', true)->get();
        $foodBases = [];
        $standaloneFoods = [];
        $seenSides = [];

        $bases = ['Chips', 'Chipsi', 'Pilau', 'Wali', 'Ugali', 'Ndizi', 'Tambi', 'Chapati'];

        foreach ($recipes as $recipe) {
            $nameLower = strtolower(trim($recipe->name));
            $matchedBase = null;

            foreach ($bases as $base) {
                if (str_starts_with($nameLower, strtolower($base))) {
                    $matchedBase = $base;
                    break;
                }
            }

            if ($matchedBase) {
                // Extract the side (mboga)
                $side = trim(str_ireplace(strtolower($matchedBase), '', $nameLower));
                if (empty($side)) {
                    $side = 'Plain'; // Replaced 'Kavu (Plain)' with 'Plain'
                }
                $side = ucwords($side);

                if (!isset($foodBases[$matchedBase])) {
                    $foodBases[$matchedBase] = [];
                    $seenSides[$matchedBase] = [];
                }

                $sideImg = $recipe->image;
                if ($sideImg && !file_exists(public_path('storage/' . $sideImg))) {
                    $sideImg = null;
                }

                $sideKey = strtolower($side);
                if (!in_array($sideKey, $seenSides[$matchedBase])) {
                    $foodBases[$matchedBase][] = [
                        'id' => $recipe->id,
                        'name' => $recipe->name,
                        'side' => $side,
                        'price' => (float) $recipe->selling_price,
                        'image' => $sideImg,
                    ];
                    $seenSides[$matchedBase][] = $sideKey;
                }
            } else {
                // Standalone items like Samosa, Soup, Chai
                $foodImg = $recipe->image;
                if ($foodImg && !file_exists(public_path('storage/' . $foodImg))) {
                    $foodImg = null;
                }

                $standaloneFoods[] = (object) [
                    'id' => $recipe->id,
                    'recipe_id' => $recipe->id,
                    'variant_id' => null,
                    'product_id' => null,
                    'name' => $recipe->name,
                    'category' => $recipe->category ?: 'food',
                    'options' => [(object) ['type' => 'Plate', 'method' => 'plate', 'price' => (float) $recipe->selling_price]],
                    'image' => $foodImg,
                    'current_stock' => 999,
                    'is_product' => false,
                    'servings_per_pic' => 1
                ];
            }
        }

        // Add standalone foods directly to drinks for normal cards
        foreach ($standaloneFoods as $foodCard) {
            $drinks[] = $foodCard;
        }

        $role = CounterShiftContext::isProxySeller($user) ? 'restaurant_manager' : 'bar_keeper';

        $barService = \App\Models\Service::where('name', 'Generic Bar Order')->first();
        $foodService = \App\Models\Service::where('name', 'Generic Food Order')->first();
        $barServiceId = $barService ? $barService->id : 47;
        $foodServiceId = $foodService ? $foodService->id : 48;

        return view('dashboard.bar-keeper-dashboard', compact(
            'pendingTransfers',
            'completedTransfers',
            'pendingOrders',
            'completedSales',
            'salesSummary',
            'salesForSummary',
            'totalPending',
            'totalCompleted',
            'totalProducts',
            'totalPendingOrders',
            'todayRevenue',
            'activeShift',
            'isProxySeller',
            'activeCounterShifts',
            'drinks',
            'foodBases',
            'activeCeremonies',
            'role',
            'barServiceId',
            'foodServiceId'
        ));
    }

    /**
     * Restaurant manager selects which open counter shift to sell under.
     */
    public function selectProxyShift(Request $request)
    {
        $user = Auth::guard('staff')->user();
        if (!CounterShiftContext::isProxySeller($user)) {
            return response()->json(['success' => false, 'message' => 'Not allowed.'], 403);
        }

        $request->validate([
            'shift_id' => 'required|integer|exists:shift_closures,id',
        ]);

        $shift = CounterShiftContext::resolveOperatingShift($user, (int) $request->shift_id);
        if (!$shift) {
            return response()->json([
                'success' => false,
                'message' => 'That shift does not exist or is not an active counter shift.',
            ], 422);
        }

        session([CounterShiftContext::SESSION_KEY => $shift->id]);

        return response()->json([
            'success' => true,
            'message' => 'You are now selling on behalf of ' . ($shift->staff->name ?? 'Counter') . '.',
            'shift_id' => $shift->id,
            'counter_name' => $shift->staff->name ?? 'Counter',
        ]);
    }

    /**
     * Update transfer status (mark as received)
     */
    public function receiveTransfer(Request $request, StockTransfer $stockTransfer)
    {
        // Verify this transfer is for the logged-in bar keeper
        if ($stockTransfer->received_by != Auth::guard('staff')->id()) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized. This transfer is not assigned to you.',
            ], 403);
        }

        $validated = $request->validate([
            'status' => 'required|in:completed,cancelled',
        ]);

        if ($validated['status'] === 'completed' && !$stockTransfer->received_at) {
            $validated['received_at'] = now();
        }

        $stockTransfer->update($validated);

        if ($request->expectsJson()) {
            return response()->json([
                'success' => true,
                'message' => 'Transfer status updated successfully!',
                'transfer' => $stockTransfer->load(['product', 'productVariant', 'transferredBy']),
            ]);
        }

        return redirect()->back()
            ->with('success', 'Transfer status updated successfully!');
    }

    /**
     * Bar Keeper Stock & Sales Reports (Matching Kitchen Style)
     */
    public function reports(Request $request)
    {
        $user = Auth::guard('staff')->user();
        $dateType = $request->get('date_type', 'daily');
        $date = $request->date ? \Carbon\Carbon::parse($request->date) : now();

        if ($dateType === 'weekly') {
            $startDate = $date->copy()->startOfWeek();
            $endDate = $date->copy()->endOfWeek();
        } else {
            $startDate = $date->copy()->startOfDay();
            $endDate = $date->copy()->endOfDay();
        }

        // 1. Get ALL products ever transferred TO the target bar keepers
        $targetUserIds = [$user->id];
        // Check if user is manager or admin to show consolidated stock
        if (in_array($user->role, ['manager', 'admin'])) {
            $barKeeperIds = \App\Models\Staff::whereIn('role', ['counter', 'bar_keeper', 'waiter'])->pluck('id')->toArray();
            if (!empty($barKeeperIds)) {
                $targetUserIds = $barKeeperIds;
            }
        }

        $variantIds = StockTransfer::whereIn('received_by', $targetUserIds)
            ->where('status', 'completed')
            ->distinct()
            ->pluck('product_variant_id')
            ->toArray();

        // Also include variants that appear in sales records
        $soldVariantIds = \App\Models\ServiceRequest::where(function ($q) {
            $q->where('status', 'completed')
                ->orWhereNotNull('day_service_id');
        })
            ->whereNotNull('service_specific_data->product_variant_id')
            ->get()
            ->pluck('service_specific_data.product_variant_id')
            ->toArray();

        $allVariantIds = array_unique(array_merge($variantIds, $soldVariantIds));
        $variants = \App\Models\ProductVariant::with('product')->whereIn('id', $allVariantIds)->get();
        // Filter to only show bar categories in stock movements
        $barCategories = ['drinks', 'beverage', 'non_alcoholic_beverage', 'water', 'juices', 'energy_drinks', 'soda', 'beverages', 'hot_beverages', 'bar', 'soft_drinks', 'beers', 'wines', 'spirits', 'cocktails', 'liquor', 'food', 'restaurant', 'traditional', 'bites', 'snacks', 'chai', 'fruit_salad'];

        $reportData = [];
        foreach ($variants as $variant) {
            // Check if product belongs to bar categories
            if (!$variant->product || !in_array($variant->product->category, $barCategories)) {
                continue;
            }

            // Opening Stock: (Received before) - (Sold before)
            // RECEIVED BEFORE
            $receivedBefore = StockTransfer::where('product_variant_id', $variant->id)
                ->whereIn('received_by', $targetUserIds)
                ->where('status', 'completed')
                ->where(function ($q) use ($startDate) {
                    $q->where('received_at', '<', $startDate)
                        ->orWhere(function ($sub) use ($startDate) {
                            $sub->whereNull('received_at')->where('created_at', '<', $startDate);
                        });
                })
                ->get()
                ->sum(function ($t) {
                    return $t->quantity_unit === 'packages'
                        ? (float) $t->quantity_transferred * (float) ($t->productVariant->items_per_package ?? 1)
                        : (float) $t->quantity_transferred;
                });

            // SOLD BEFORE (Need to robustly filter ServiceRequests)
            $soldBefore = \App\Models\ServiceRequest::where(function ($q) use ($startDate) {
                $q->where(function ($sub) use ($startDate) {
                    $sub->where('status', 'completed')
                        ->whereNull('day_service_id')
                        ->where('completed_at', '<', $startDate);
                })->orWhere(function ($sub) use ($startDate) {
                    $sub->whereNotNull('day_service_id')
                        ->where('created_at', '<', $startDate);
                });
            })
                ->where(function ($q) use ($variant) {
                    $q->where('service_specific_data->product_variant_id', $variant->id)
                        ->orWhere('service_specific_data->product_variant_id', (string) $variant->id)
                        ->orWhere('service_specific_data->variant_id', $variant->id)
                        ->orWhere('service_specific_data->variant_id', (string) $variant->id);
                })
                ->get()
                ->sum(function ($s) use ($variant) {
                    $servingsPerPic = ($variant->servings_per_pic > 0) ? (float) $variant->servings_per_pic : 1.0;
                    return (isset($s->service_specific_data['selling_method']) && $s->service_specific_data['selling_method'] === 'serving')
                        ? ($s->quantity / $servingsPerPic)
                        : $s->quantity;
                });

            $openingStock = max(0, $receivedBefore - $soldBefore);

            // Movements IN PERIOD
            $receivedInPeriod = StockTransfer::where('product_variant_id', $variant->id)
                ->whereIn('received_by', $targetUserIds)
                ->where('status', 'completed')
                ->whereBetween('received_at', [$startDate, $endDate])
                ->get()
                ->sum(function ($t) {
                    return $t->quantity_unit === 'packages'
                        ? (float) $t->quantity_transferred * (float) ($t->productVariant->items_per_package ?? 1)
                        : (float) $t->quantity_transferred;
                });

            $salesInPeriod = \App\Models\ServiceRequest::where(function ($q) use ($startDate, $endDate) {
                $q->where(function ($sub) use ($startDate, $endDate) {
                    $sub->where('status', 'completed')
                        ->whereNull('day_service_id')
                        ->whereBetween('completed_at', [$startDate, $endDate]);
                })->orWhere(function ($sub) use ($startDate, $endDate) {
                    $sub->whereNotNull('day_service_id')
                        ->whereBetween('created_at', [$startDate, $endDate]);
                });
            })
                ->where(function ($q) use ($variant) {
                    $q->where('service_specific_data->product_variant_id', $variant->id)
                        ->orWhere('service_specific_data->product_variant_id', (string) $variant->id)
                        ->orWhere('service_specific_data->variant_id', $variant->id)
                        ->orWhere('service_specific_data->variant_id', (string) $variant->id);
                })
                ->get();

            $soldInPeriod = $salesInPeriod->sum(function ($s) use ($variant) {
                $servingsPerPic = ($variant->servings_per_pic > 0) ? (float) $variant->servings_per_pic : 1.0;
                return (isset($s->service_specific_data['selling_method']) && $s->service_specific_data['selling_method'] === 'serving')
                    ? ($s->quantity / $servingsPerPic)
                    : $s->quantity;
            });

            // Financial Metrics
            $actualRevenue = $salesInPeriod->sum('total_price_tsh');

            // Expiry
            $latestTransfer = StockTransfer::where('product_variant_id', $variant->id)
                ->where('received_by', $user->id)
                ->where('status', 'completed')
                ->whereNotNull('expiry_date')
                ->orderBy('received_at', 'desc')
                ->first();

            $expireText = "-";
            if ($latestTransfer && $latestTransfer->expiry_date) {
                $daysLeft = now()->startOfDay()->diffInDays($latestTransfer->expiry_date, false);
                if ($daysLeft < 0)
                    $expireText = "Expired";
                elseif ($daysLeft == 0)
                    $expireText = "Today";
                else
                    $expireText = $daysLeft . " Days";
            }

            // Closing Stock = Opening + Received - Sold
            $closingStock = $openingStock + $receivedInPeriod - $soldInPeriod;

            if ($openingStock > 0 || $receivedInPeriod > 0 || $soldInPeriod > 0) {
                // Determine actual revenue from sales records
                $actualRevenue = $salesInPeriod->sum('total_price_tsh');

                // Buying Price for Profit Potential calculations
                $latestReceipt = \App\Models\StockReceipt::where('product_variant_id', $variant->id)
                    ->orderBy('received_date', 'desc')
                    ->first();
                $buyingPricePerPic = $latestReceipt ? (float) $latestReceipt->buying_price_per_bottle : 0;

                // Potential Revenue (Value of stock if sold as PICs)
                // Use higher of PIC price or servings * glass price if configured
                $picPrice = (float) ($variant->selling_price_per_pic ?? 0);
                $servingPriceTotal = (float) ($variant->servings_per_pic ?? 1) * (float) ($variant->selling_price_per_serving ?? 0);
                $bestUnitPrice = max($picPrice, $servingPriceTotal);

                $stockValue = $closingStock * $bestUnitPrice;
                $profitPotential = $stockValue - ($closingStock * $buyingPricePerPic);

                $reportData[] = (object) [
                    'name' => ($variant->variant_name ?: $variant->product->name) . ' (' . $variant->measurement . ')',
                    'category' => $variant->product->category,
                    'unit' => $variant->unit ?? 'pcs',
                    'expiry_date' => $expireText,
                    'servings_per_pic' => $variant->servings_per_pic,
                    'opening_stock' => $openingStock,
                    'received' => $receivedInPeriod > 0 ? $receivedInPeriod : 0,
                    'sold' => $soldInPeriod,
                    'expected_revenue' => $soldInPeriod * $picPrice, // Base bottle revenue
                    'actual_revenue' => $actualRevenue,
                    'max_potential_revenue' => ($openingStock + $receivedInPeriod) * $bestUnitPrice,
                    'stock_value' => $stockValue,
                    'profit_potential' => $profitPotential,
                    'image' => $variant->image ?: $variant->product->image,
                    'in_use' => 0,
                    'closing_stock' => $closingStock,
                ];
            }
        }

        // 2. Production (Bar Sales) during this period
        $rawSales = \App\Models\ServiceRequest::with(['service', 'booking.room', 'approvedBy'])
            ->where(function ($q) use ($barCategories) {
                $q->whereHas('service', function ($query) use ($barCategories) {
                    $query->whereIn('category', $barCategories);
                })->orWhereIn('service_id', [3, 4]); // Generic Bar (3) and Generic Food (4)
            })
            ->where('status', 'completed')
            ->whereNull('day_service_id')
            ->whereBetween('completed_at', [$startDate, $endDate])
            ->orderBy('completed_at', 'desc')
            ->get();

        $salesData = $rawSales->map(function ($order) {
            // Determine Destination
            $dest = 'N/A';
            $guestLabel = 'Room Guest';
            if ($order->is_walk_in) {
                $walkInName = $order->walk_in_name ?? 'Guest';
                $dest = str_contains(strtolower($walkInName), 'walk-in') ? $walkInName : 'Walk-in (' . $walkInName . ')';
                $guestLabel = 'Walk-in';
            } elseif ($order->booking) {
                $dest = ($order->booking->room->room_number ?? 'N/A') . ' - ' . ($order->booking->guest_name ?? 'N/A');
                $guestLabel = 'Room ' . ($order->booking->room->room_number ?? 'N/A');
            }

            return (object) [
                'item_name' => $order->service_specific_data['item_name'] ?? $order->service->name ?? 'Unknown Drink',
                'destinations' => $dest,
                'guest_label' => $guestLabel,
                'category' => ucfirst($order->service->category ?? 'Beverage'),
                'total_qty' => $order->quantity,
                'unit_price' => $order->unit_price_tsh,
                'total_revenue' => $order->total_price_tsh,
                'time' => $order->completed_at ? $order->completed_at->format('H:i') : '-',
                'served_by' => $order->approvedBy->name ?? 'Bar Staff',
                'payment_status' => $order->payment_status,
                'payment_method' => $order->payment_method,
                'payment_reference' => $order->payment_reference,
            ];
        });

        // 3. Ceremony Usage Breakdown
        $ceremonyUsage = \App\Models\ServiceRequest::with(['service', 'dayService'])
            ->whereNotNull('day_service_id')
            ->whereBetween('created_at', [$startDate, $endDate])
            ->where(function ($q) use ($barCategories) {
                $q->whereHas('service', function ($query) use ($barCategories) {
                    $query->whereIn('category', $barCategories);
                })->orWhereIn('service_id', [3, 4]);
            })
            ->orderBy('created_at', 'desc')
            ->get();

        // 4. Unpaid orders for the same period
        $isManager = CounterShiftContext::canSeeAllCounterOrders($user);
        $unpaidOrders = $this->fetchUnpaidOrdersForPeriod($user, $isManager, $startDate, $endDate);
        $unpaidGuests = $this->groupUnpaidGuests($unpaidOrders);
        $unpaidTotal = (float) $unpaidOrders->sum('total_price_tsh');

        // 5. Shift opening / closing / duration for the period
        $periodShifts = ShiftClosure::with('staff')
            ->where(function ($q) use ($startDate, $endDate) {
                $q->whereBetween('opened_at', [$startDate, $endDate])
                    ->orWhereBetween('closed_at', [$startDate, $endDate])
                    ->orWhere(function ($q2) use ($startDate, $endDate) {
                        $q2->where('status', 'active')
                            ->where('opened_at', '<=', $endDate)
                            ->where(function ($q3) use ($startDate) {
                                $q3->whereNull('closed_at')
                                    ->orWhere('closed_at', '>=', $startDate);
                            });
                    });
            })
            ->when(!$isManager, fn ($q) => $q->where('staff_id', $user->id))
            ->when($isManager, function ($q) {
                $q->whereHas('staff', fn ($s) => $s->whereIn('role', ['counter', 'bar_keeper', 'waiter'])
                    ->orWhere('role', 'LIKE', '%counter%')
                    ->orWhere('role', 'LIKE', '%bar%'));
            })
            ->orderByDesc('opened_at')
            ->get()
            ->map(function ($shift) {
                $openedAt = $shift->opened_at ?? $shift->created_at;
                $closedAt = $shift->status === 'active' ? null : $shift->closed_at;
                $endForDuration = $closedAt ?? now();
                $mins = ($openedAt && $endForDuration) ? $openedAt->diffInMinutes($endForDuration) : 0;
                $hours = intdiv($mins, 60);
                $rem = $mins % 60;
                $duration = $hours > 0
                    ? ($hours . 'h' . ($rem ? ' ' . $rem . 'm' : ''))
                    : ($rem . 'm');

                return (object) [
                    'staff_name' => $shift->staff->name ?? 'Counter',
                    'status' => $shift->status,
                    'opened_at' => $openedAt,
                    'closed_at' => $closedAt,
                    'duration' => $duration,
                ];
            });

        return view('dashboard.bar-keeper-reports', compact(
            'reportData',
            'salesData',
            'ceremonyUsage',
            'unpaidGuests',
            'unpaidOrders',
            'unpaidTotal',
            'periodShifts',
            'date',
            'startDate',
            'endDate',
            'dateType'
        ));
    }

    /**
     * Complete a Guest Order (Service Request)
     */
    public function completeOrder(Request $request, \App\Models\ServiceRequest $serviceRequest)
    {
        $user = Auth::guard('staff')->user();
        $activeShift = CounterShiftContext::resolveOperatingShift($user);
        if (!$activeShift) {
            $msg = CounterShiftContext::isProxySeller($user)
                ? 'Please select a counter with an open shift first.'
                : 'You do not have an open shift. Please open a shift first.';
            return response()->json(['success' => false, 'message' => $msg], 403);
        }

        $request->validate([
            'payment_method' => 'required|string',
            'payment_reference' => 'nullable|string|max:255',
        ]);

        $saleOwnerId = CounterShiftContext::saleOwnerStaffId($user, $activeShift);

        try {
            \DB::beginTransaction();

            // 1. Mark status as completed
            $isRoomCharge = $request->payment_method === 'room_charge';
            $meta = $isRoomCharge
                ? (is_array($serviceRequest->service_specific_data) ? $serviceRequest->service_specific_data : [])
                : $serviceRequest->withPriorDebtPaymentMeta($activeShift);
            $meta = CounterShiftContext::proxyPlacementMeta($user, $activeShift, is_array($meta) ? $meta : []);

            $notes = (string) ($serviceRequest->reception_notes ?? '');
            $notes .= " | Served by {$user->name} (" . ucfirst(str_replace('_', ' ', $request->payment_method)) . ")"
                . ($request->payment_reference ? " Ref: {$request->payment_reference}" : '');
            $notes .= CounterShiftContext::proxyPlacementNote($user, $activeShift);
            if (!$isRoomCharge && !empty($meta['paid_from_prior_debt']) && !str_contains($notes, 'Paid from prior debt')) {
                $orig = $meta['original_order_at'] ?? optional($serviceRequest->requested_at)->toDateTimeString();
                $notes .= ' | Paid from prior debt (order: ' . $orig . ')';
            }

            $serviceRequest->update([
                'status' => 'completed',
                'completed_at' => now(),
                'approved_by' => $saleOwnerId,
                'approved_at' => now(), // Auto-approve when completed by bar keeper
                'payment_status' => $isRoomCharge ? 'room_charge' : 'paid',
                'payment_method' => $request->payment_method,
                'payment_reference' => $request->payment_reference,
                'shift_closure_id' => $activeShift->id,
                'service_specific_data' => $meta,
                'reception_notes' => $notes,
            ]);

            // 2. Handle Payment for Residents (Booking-based) — amounts are TSh only
            if ($serviceRequest->booking_id && $request->payment_method !== 'room_charge') {
                $booking = $serviceRequest->booking;
                $amountTsh = $serviceRequest->total_price_tsh;
                $newAmountPaid = ($booking->amount_paid ?? 0) + $amountTsh;

                // Finalize Booking Payment Status if fully paid
                $serviceTotalTsh = $booking->serviceRequests()->whereIn('status', ['approved', 'completed'])->sum('total_price_tsh');
                $roomTotalTsh = $booking->total_price;

                // Extension cost check
                $extensionCostTsh = 0;
                if ($booking->extension_status === 'approved' && $booking->original_check_out && $booking->extension_requested_to) {
                    $nights = \Carbon\Carbon::parse($booking->original_check_out)->diffInDays($booking->extension_requested_to);
                    if ($nights > 0 && $booking->room)
                        $extensionCostTsh = $booking->room->price_per_night * $nights;
                }

                $totalBillTsh = $roomTotalTsh + $serviceTotalTsh + $extensionCostTsh;
                $isFullyPaid = ($newAmountPaid >= ($totalBillTsh - 50));

                $booking->update([
                    'amount_paid' => $newAmountPaid,
                    'payment_status' => $isFullyPaid ? 'paid' : 'partial'
                ]);
            }

            // Note: Ingredient deduction for food items is now handled manually.
            // Bar item stock deduction is handled via transfers and sales logic in the stock view.

            \DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Order marked as completed successfully!',
            ]);

        } catch (\Exception $e) {
            \DB::rollBack();
            \Log::error('Error completing bar order: ' . $e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'Error processing order: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Mark a Guest Order as SERVED (Taken) but Payment is Pending
     */
    public function serveOrder(Request $request, \App\Models\ServiceRequest $serviceRequest)
    {
        $user = Auth::guard('staff')->user();
        $activeShift = CounterShiftContext::resolveOperatingShift($user);
        if (!$activeShift) {
            $msg = CounterShiftContext::isProxySeller($user)
                ? 'Please select a counter with an open shift first.'
                : 'You do not have an open shift. Please open a shift first.';
            return response()->json(['success' => false, 'message' => $msg], 403);
        }

        $saleOwnerId = CounterShiftContext::saleOwnerStaffId($user, $activeShift);
        $meta = CounterShiftContext::proxyPlacementMeta(
            $user,
            $activeShift,
            is_array($serviceRequest->service_specific_data) ? $serviceRequest->service_specific_data : []
        );

        try {
            $serviceRequest->update([
                'status' => 'completed', // Moved from Pending to Completed (Taken out of queue)
                'completed_at' => now(),
                'approved_by' => $saleOwnerId,
                'approved_at' => now(),
                'payment_status' => 'pending', // Explicitly Pending Payment
                'shift_closure_id' => $activeShift->id,
                'service_specific_data' => $meta,
                'reception_notes' => $serviceRequest->reception_notes
                    . " | Served by {$user->name} (Pending Payment)"
                    . CounterShiftContext::proxyPlacementNote($user, $activeShift),
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Order marked as SERVED (Awaiting Payment)!',
            ]);

        } catch (\Exception $e) {
            \Log::error('Error serving bar order: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Error: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Cancel an Order (Service Request)
     */
    public function cancelOrder(Request $request, \App\Models\ServiceRequest $serviceRequest)
    {
        $staffId = Auth::guard('staff')->id();
        $user = Auth::guard('staff')->user();

        $request->validate([
            'cancellation_reason' => 'required|string|min:5|max:500',
        ]);

        try {
            \DB::beginTransaction();

            // 1. Verify if already completed or cancelled
            if ($serviceRequest->status === 'cancelled') {
                return response()->json(['success' => false, 'message' => 'This order has already been cancelled.'], 422);
            }

            // Record old status for logging/notes
            $oldStatus = $serviceRequest->status;

            // 2. Update Service Request
            $serviceRequest->update([
                'status' => 'cancelled',
                'cancellation_reason' => $request->cancellation_reason,
                'cancelled_by' => $user->id,
                'cancelled_at' => now(),
                'reception_notes' => $serviceRequest->reception_notes . " | ORDER CANCELLED by {$user->name}. Reason: " . $request->cancellation_reason,
            ]);

            // 3. Handle Stock Restoration (if applicable)
            // Note: The stock logic in reports/dashboard recalculates based on 'completed' status.
            // By changing status to 'cancelled', it will naturally be excluded from 'completed' sales,
            // effectively 'restoring' the stock in the system's eyes since stock is transfers - completed_sales.

            \DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Order cancelled successfully and stock has been adjusted.',
            ]);

        } catch (\Exception $e) {
            \DB::rollBack();
            \Log::error('Error cancelling order: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Error: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * View Completed Order History & Statistics
     */
    public function completedOrders(Request $request)
    {
        $user = Auth::guard('staff')->user();

        // Base query for completed bar services
        $barCategories = ['drinks', 'non_alcoholic_beverage', 'water', 'juices', 'energy_drinks', 'bar', 'beverage', 'soda', 'beverages', 'hot_beverages', 'soft_drinks', 'beers', 'wines', 'spirits', 'cocktails', 'liquor', 'food', 'restaurant', 'traditional', 'bites', 'snacks', 'chai', 'fruit_salad'];

        $query = \App\Models\ServiceRequest::with(['service', 'booking'])
            ->where(function ($q) use ($barCategories) {
                $q->whereHas('service', function ($query) use ($barCategories) {
                    $query->whereIn('category', $barCategories);
                })->orWhereIn('service_id', [3, 4]); // Generic Bar (3) and Food (4)
            })
            ->where('status', 'completed')
            ->latest('completed_at');

        // Statistics
        $today = now()->startOfDay();
        $thisMonth = now()->startOfMonth();

        $stats = [
            'today_orders' => (clone $query)->where('completed_at', '>=', $today)->count(),
            'today_revenue' => (clone $query)->where('completed_at', '>=', $today)->sum('total_price_tsh'),
            'month_revenue' => (clone $query)->where('completed_at', '>=', $thisMonth)->sum('total_price_tsh'),
        ];

        // Paginated results for the table
        $orders = $query->paginate(20);

        return view('dashboard.bar-keeper-orders', compact('orders', 'stats'));
    }

    /**
     * Order Summary – sold items per counter (self for bar_keeper, all for manager)
     */
    public function orderSummary(Request $request)
    {
        $user = Auth::guard('staff')->user();
        $isManager = CounterShiftContext::canSeeAllCounterOrders($user);

        $period = $this->resolveOrderSummaryPeriod($request);
        $dateType = $period['dateType'];
        $date = $period['date'];
        $startDate = $period['startDate'];
        $endDate = $period['endDate'];

        $barCategories = $this->barOrderCategories();

        // Base query builder (closure so we can reuse)
        $baseQuery = function () use ($barCategories) {
            return \App\Models\ServiceRequest::with(['service', 'booking.room', 'approvedBy', 'cancelledBy'])
                ->where(function ($q) use ($barCategories) {
                    $q->whereHas('service', fn($sq) => $sq->whereIn('category', $barCategories))
                      ->orWhereIn('service_id', [3, 4]);
                });
        };

        // ── Sold orders (completed + paid or pending payment after serve) ──
        $soldQuery = $baseQuery()
            ->whereIn('status', ['completed'])
            ->whereBetween('completed_at', [$startDate, $endDate]);

        if (!$isManager) {
            $soldQuery->where('approved_by', $user->id);
        }

        $soldOrders = $soldQuery->orderBy('completed_at', 'desc')->get();

        // ── Cancelled orders ──
        $cancelledQuery = $baseQuery()
            ->where('status', 'cancelled')
            ->whereBetween('cancelled_at', [$startDate, $endDate]);

        if (!$isManager) {
            $cancelledQuery->where('cancelled_by', $user->id);
        }

        $cancelledOrders = $cancelledQuery->orderBy('cancelled_at', 'desc')->get();

        // ── Unpaid guests (served / ordered but not yet paid) ──
        $unpaidOrders = $this->fetchUnpaidOrdersForPeriod($user, $isManager, $startDate, $endDate);
        $unpaidGuests = $this->groupUnpaidGuests($unpaidOrders);

        // ── Shift info for counters (live + closed duration) ──
        $formatDuration = function ($from, $to) {
            if (!$from) {
                return null;
            }
            $to = $to ?? now();
            $totalMinutes = max(0, $from->diffInMinutes($to));
            $hours = intdiv($totalMinutes, 60);
            $minutes = $totalMinutes % 60;
            if ($hours > 0 && $minutes > 0) {
                return "{$hours}h {$minutes}m";
            }
            if ($hours > 0) {
                return "{$hours}h";
            }
            return "{$minutes}m";
        };

        $counterStaffScope = function ($q) {
            $q->where(function ($inner) {
                $inner->whereIn('role', ['counter', 'bar_keeper', 'waiter'])
                    ->orWhere('role', 'LIKE', '%bar%')
                    ->orWhere('role', 'LIKE', '%counter%')
                    ->orWhere('role', 'LIKE', '%waiter%');
            });
        };

        // Live shifts (always current — never mix with a past weekly/monthly period)
        $liveShifts = ShiftClosure::with('staff')
            ->where('status', 'active')
            ->when(!$isManager, fn ($q) => $q->where('staff_id', $user->id))
            ->when($isManager, fn ($q) => $q->whereHas('staff', $counterStaffScope))
            ->orderByDesc('id')
            ->get();

        $pastShifts = ShiftClosure::with('staff')
            ->whereNotNull('closed_at')
            ->where(function ($q) use ($startDate, $endDate) {
                $q->whereBetween('opened_at', [$startDate, $endDate])
                    ->orWhereBetween('closed_at', [$startDate, $endDate]);
            })
            ->when(!$isManager, fn ($q) => $q->where('staff_id', $user->id))
            ->when($isManager, fn ($q) => $q->whereHas('staff', $counterStaffScope))
            ->orderByDesc('id')
            ->get();

        $buildShiftCard = function ($shift, $orders, bool $isLive) use ($formatDuration) {
            $openedAt = $shift->opened_at ?? $shift->created_at;
            $closedAt = $isLive ? null : $shift->closed_at;
            $durationTo = $isLive ? now() : $closedAt;
            $counterPaid = $orders->filter(fn ($o) => $o->countsAsCounterCash());
            $receptionUnpaid = $orders->where('payment_status', 'room_charge');
            $receptionPaid = $orders->filter(fn ($o) => $o->wasPaidAtReception());

            return [
                'counter_id'      => (int) $shift->staff_id,
                'counter_name'    => $shift->staff->name ?? 'Counter',
                'is_live'         => $isLive,
                'shift_id'        => $shift->id,
                'closed_shift_id' => $isLive ? null : $shift->id,
                'opened_at'       => $openedAt,
                'closed_at'       => $closedAt,
                'duration_label'  => $formatDuration($openedAt, $durationTo),
                'total_orders'    => $orders->count(),
                'total_revenue'   => (float) $counterPaid->sum('total_price_tsh')
                    + (float) $orders->whereIn('payment_status', ['pending', 'room_charge'])->sum('total_price_tsh'),
                'paid_revenue'    => (float) $counterPaid->sum('total_price_tsh'),
                'pending_revenue' => (float) $orders->whereIn('payment_status', ['pending', 'room_charge'])->sum('total_price_tsh'),
                'reception_unpaid'=> (float) $receptionUnpaid->sum('total_price_tsh'),
                'reception_paid'  => (float) $receptionPaid->sum('total_price_tsh'),
                'orders'          => $orders->values(),
            ];
        };

        // LIVE cards: only sales from this open shift window (not the whole week/month)
        $liveCards = $liveShifts->map(function ($shift) use ($baseQuery, $buildShiftCard, $isManager, $user) {
            $openedAt = $shift->opened_at ?? $shift->created_at;
            $orders = $baseQuery()
                ->whereIn('status', ['completed'])
                ->where('approved_by', $shift->staff_id)
                ->where(function ($q) use ($shift, $openedAt) {
                    $q->where('shift_closure_id', $shift->id)
                        ->orWhere(function ($sub) use ($openedAt) {
                            $sub->whereNull('shift_closure_id')
                                ->where('completed_at', '>=', $openedAt);
                        });
                })
                ->orderByDesc('completed_at')
                ->get();

            // Non-managers already filtered by staff_id on the shift query.
            if (!$isManager && (int) $shift->staff_id !== (int) $user->id) {
                $orders = collect();
            }

            return $buildShiftCard($shift, $orders, true);
        })->values();

        // PERIOD cards: one card per closed shift in range (sealed sales only)
        $periodCards = $pastShifts->map(function ($shift) use ($soldOrders, $buildShiftCard) {
            $orders = $soldOrders
                ->where('shift_closure_id', $shift->id)
                ->values();

            // Fallback for older unlinked sales that still fall inside this shift window
            if ($orders->isEmpty()) {
                $openedAt = $shift->opened_at ?? $shift->created_at;
                $closedAt = $shift->closed_at;
                $orders = $soldOrders->filter(function ($o) use ($shift, $openedAt, $closedAt) {
                    if ((int) ($o->approved_by ?: 0) !== (int) $shift->staff_id) {
                        return false;
                    }
                    if ($o->shift_closure_id) {
                        return (int) $o->shift_closure_id === (int) $shift->id;
                    }
                    if (!$o->completed_at || !$openedAt || !$closedAt) {
                        return false;
                    }

                    return $o->completed_at->between($openedAt, $closedAt);
                })->values();
            }

            return $buildShiftCard($shift, $orders, false);
        })->values();

        // Orphan period sales (no shift link / no matching closed shift card)
        $assignedIds = $periodCards->flatMap(fn ($c) => $c['orders']->pluck('id'))->all();
        $orphanOrders = $soldOrders->whereNotIn('id', $assignedIds)->values();
        $orphanCards = $orphanOrders->groupBy(fn ($o) => $o->approved_by ?: 0)->map(function ($group, $counterId) {
            $name = $group->first()?->approvedBy?->name
                ?? ((int) $counterId === 0 ? 'System / Walk-in' : 'Unknown Counter');

            return [
                'counter_id'      => (int) $counterId,
                'counter_name'    => $name,
                'is_live'         => false,
                'shift_id'        => null,
                'closed_shift_id' => null,
                'opened_at'       => null,
                'closed_at'       => null,
                'duration_label'  => null,
                'total_orders'    => $group->count(),
                'total_revenue'   => (float) $group->filter(fn ($o) => $o->countsAsCounterCash())->sum('total_price_tsh')
                    + (float) $group->whereIn('payment_status', ['pending', 'room_charge'])->sum('total_price_tsh'),
                'paid_revenue'    => (float) $group->filter(fn ($o) => $o->countsAsCounterCash())->sum('total_price_tsh'),
                'pending_revenue' => (float) $group->whereIn('payment_status', ['pending', 'room_charge'])->sum('total_price_tsh'),
                'reception_unpaid'=> (float) $group->where('payment_status', 'room_charge')->sum('total_price_tsh'),
                'reception_paid'  => (float) $group->filter(fn ($o) => $o->wasPaidAtReception())->sum('total_price_tsh'),
                'orders'          => $group->values(),
                'is_orphan'       => true,
            ];
        })->values();

        $byCounter = $periodCards->concat($orphanCards);

        // ── Summary stats (period only — live is separate) ──
        $summary = [
            'total_sold'      => $soldOrders->count(),
            'total_revenue'   => $soldOrders->filter(fn ($o) => $o->countsAsCounterCash())->sum('total_price_tsh'),
            'paid_revenue'    => $soldOrders->filter(fn ($o) => $o->countsAsCounterCash())->sum('total_price_tsh'),
            'pending_revenue' => $unpaidOrders->sum('total_price_tsh'),
            'unpaid_guests'   => count($unpaidGuests),
            'total_cancelled' => $cancelledOrders->count(),
            'live_counters'   => $liveShifts->count(),
        ];

        return view('dashboard.bar-keeper-order-summary', compact(
            'byCounter', 'liveCards', 'cancelledOrders', 'unpaidGuests', 'unpaidOrders', 'summary', 'pastShifts',
            'isManager', 'startDate', 'endDate', 'date', 'dateType'
        ));
    }

    /**
     * Download PDF of unpaid guests (wanaodaiwa) for the selected period.
     */
    public function downloadUnpaidReport(Request $request)
    {
        $user = Auth::guard('staff')->user();
        $isManager = CounterShiftContext::canSeeAllCounterOrders($user);

        $period = $this->resolveOrderSummaryPeriod($request);
        $unpaidOrders = $this->fetchUnpaidOrdersForPeriod($user, $isManager, $period['startDate'], $period['endDate']);
        $unpaidGuests = $this->groupUnpaidGuests($unpaidOrders);
        $unpaidTotal = (float) $unpaidOrders->sum('total_price_tsh');

        $report = [
            'staff_name' => $user->name ?? 'Counter',
            'is_manager' => $isManager,
            'period_label' => ucfirst($period['dateType']),
            'start_date' => $period['startDate']->format('d M Y'),
            'end_date' => $period['endDate']->format('d M Y'),
            'range_label' => $period['startDate']->format('d M Y') . ' – ' . $period['endDate']->format('d M Y'),
            'guest_count' => count($unpaidGuests),
            'order_count' => $unpaidOrders->count(),
            'unpaid_total' => $unpaidTotal,
            'guests' => $unpaidGuests,
        ];

        $filename = 'unpaid-guests-' . $period['startDate']->format('Ymd') . '-' . $period['endDate']->format('Ymd') . '.pdf';

        return Pdf::loadView('dashboard.print-unpaid-guests-report', compact('report'))
            ->download($filename);
    }

    /**
     * Search checked-in (in-house) guests for restaurant/bar POS.
     */
    public function searchInHouseGuests(Request $request)
    {
        $q = trim((string) $request->get('q', ''));

        $bookings = \App\Models\Booking::with('room')
            ->where('check_in_status', 'checked_in')
            ->when($q !== '', function ($query) use ($q) {
                $query->where(function ($inner) use ($q) {
                    $inner->where('guest_name', 'like', "%{$q}%")
                        ->orWhere('first_name', 'like', "%{$q}%")
                        ->orWhere('last_name', 'like', "%{$q}%")
                        ->orWhere('main_guest_name', 'like', "%{$q}%")
                        ->orWhere('guest_phone', 'like', "%{$q}%")
                        ->orWhere('booking_reference', 'like', "%{$q}%")
                        ->orWhereHas('room', function ($roomQ) use ($q) {
                            $roomQ->where('room_number', 'like', "%{$q}%");
                        });
                });
            })
            ->orderBy('guest_name')
            ->limit(20)
            ->get()
            ->map(function ($b) {
                $name = $b->guest_name
                    ?: trim(($b->first_name ?? '') . ' ' . ($b->last_name ?? ''))
                    ?: ($b->main_guest_name ?? 'Guest');

                return [
                    'id' => $b->id,
                    'guest_name' => $name,
                    'room_number' => $b->room->room_number ?? 'N/A',
                    'booking_reference' => $b->booking_reference,
                ];
            });

        return response()->json([
            'success' => true,
            'guests' => $bookings,
        ]);
    }

    /**
     * Debt Management — all unpaid counter guests/orders.
     */
    public function debtManagement(Request $request)
    {
        $user = Auth::guard('staff')->user();
        $canSeeAll = CounterShiftContext::canSeeAllCounterOrders($user);
        $search = trim((string) $request->get('q', ''));

        $unpaidOrders = $this->fetchAllUnpaidOrders($user, $canSeeAll);
        $shiftCache = [];

        if ($search !== '') {
            $needle = mb_strtolower($search);
            $unpaidOrders = $unpaidOrders->filter(function ($order) use ($needle, &$shiftCache) {
                $guest = mb_strtolower($this->guestLabelForSale($order));
                $item = mb_strtolower((string) (
                    data_get($order->service_specific_data, 'item_name')
                    ?? $order->service->name
                    ?? ''
                ));
                $walkIn = mb_strtolower((string) ($order->walk_in_name ?? ''));
                $room = mb_strtolower((string) ($order->booking->room->room_number ?? ''));
                $shiftInfo = $this->shiftInfoForOrder($order, $shiftCache);
                $shiftName = mb_strtolower((string) ($shiftInfo['staff_name'] ?? ''));

                return str_contains($guest, $needle)
                    || str_contains($item, $needle)
                    || str_contains($walkIn, $needle)
                    || str_contains($room, $needle)
                    || str_contains($shiftName, $needle);
            })->values();
        }

        $debtors = $unpaidOrders->groupBy(fn ($sale) => $this->guestKeyForSale($sale))
            ->map(function ($rows) use (&$shiftCache) {
                $first = $rows->first();
                $items = $rows->sortBy(fn ($o) => $o->completed_at ?? $o->requested_at)->values()->map(function ($sale) use (&$shiftCache) {
                    $shiftInfo = $this->shiftInfoForOrder($sale, $shiftCache);

                    return [
                        'id' => $sale->id,
                        'time' => optional($sale->completed_at ?? $sale->requested_at)->format('d M Y H:i'),
                        'item' => data_get($sale->service_specific_data, 'item_name')
                            ?? $sale->service->name
                            ?? 'Item',
                        'qty' => (float) $sale->quantity,
                        'amount' => (float) $sale->total_price_tsh,
                        'served_by' => $sale->approvedBy->name ?? '—',
                        'is_walk_in' => (bool) $sale->is_walk_in,
                        'shift_staff' => $shiftInfo['staff_name'] ?? ($sale->approvedBy->name ?? '—'),
                        'shift_label' => $shiftInfo['label'] ?? 'Unknown shift',
                        'shift_status' => $shiftInfo['status'] ?? null,
                    ];
                })->all();

                $shiftLabels = collect($items)->pluck('shift_label')->unique()->filter()->values()->all();

                return [
                    'guest' => $this->guestLabelForSale($first),
                    'orders' => $rows->count(),
                    'qty' => (float) $rows->sum('quantity'),
                    'amount' => (float) $rows->sum('total_price_tsh'),
                    'oldest_at' => $rows->min(fn ($o) => $o->completed_at ?? $o->requested_at),
                    'shift_labels' => $shiftLabels,
                    'items' => $items,
                ];
            })
            ->sortByDesc('amount')
            ->values();

        $summary = [
            'debtors' => $debtors->count(),
            'orders' => $unpaidOrders->count(),
            'total_due' => (float) $unpaidOrders->sum('total_price_tsh'),
        ];

        $isManager = $canSeeAll;

        return view('dashboard.bar-keeper-debts', compact(
            'debtors',
            'summary',
            'isManager',
            'search'
        ));
    }

    /**
     * Combined period PDF (daily / weekly / monthly) — one file for all shifts.
     */
    public function downloadPeriodReport(Request $request)
    {
        $user = Auth::guard('staff')->user();
        $isManager = CounterShiftContext::canSeeAllCounterOrders($user);

        $period = $this->resolveOrderSummaryPeriod($request);
        $startDate = $period['startDate'];
        $endDate = $period['endDate'];
        $dateType = $period['dateType'];
        $barCategories = $this->barOrderCategories();

        $soldQuery = ServiceRequest::with(['service', 'booking.room', 'approvedBy'])
            ->where(function ($q) use ($barCategories) {
                $q->whereHas('service', fn ($sq) => $sq->whereIn('category', $barCategories))
                    ->orWhereIn('service_id', [3, 4]);
            })
            ->where('status', 'completed')
            ->whereBetween('completed_at', [$startDate, $endDate]);

        if (!$isManager) {
            $soldQuery->where('approved_by', $user->id);
        }

        $soldOrders = $soldQuery->orderBy('completed_at')->get();
        $paidOrders = $soldOrders->where('payment_status', 'paid')->values();

        $unpaidOrders = $this->fetchUnpaidOrdersForPeriod($user, $isManager, $startDate, $endDate);
        $unpaidGuests = $this->groupUnpaidGuests($unpaidOrders);

        $cancelledQuery = ServiceRequest::with(['service', 'booking.room', 'cancelledBy'])
            ->where(function ($q) use ($barCategories) {
                $q->whereHas('service', fn ($sq) => $sq->whereIn('category', $barCategories))
                    ->orWhereIn('service_id', [3, 4]);
            })
            ->where('status', 'cancelled')
            ->whereBetween('cancelled_at', [$startDate, $endDate]);

        if (!$isManager) {
            $cancelledQuery->where('cancelled_by', $user->id);
        }

        $cancelledOrders = $cancelledQuery->orderBy('cancelled_at')->get();

        $periodShifts = ShiftClosure::with('staff')
            ->where(function ($q) use ($startDate, $endDate) {
                $q->whereBetween('opened_at', [$startDate, $endDate])
                    ->orWhereBetween('closed_at', [$startDate, $endDate]);
            })
            ->when(!$isManager, fn ($q) => $q->where('staff_id', $user->id))
            ->when($isManager, function ($q) {
                $q->whereHas('staff', function ($s) {
                    $s->where(function ($inner) {
                        $inner->whereIn('role', ['counter', 'bar_keeper', 'waiter'])
                            ->orWhere('role', 'LIKE', '%bar%')
                            ->orWhere('role', 'LIKE', '%counter%')
                            ->orWhere('role', 'LIKE', '%waiter%');
                    });
                });
            })
            ->orderBy('opened_at')
            ->get()
            ->map(function ($shift) {
                $openedAt = $shift->opened_at ?? $shift->created_at;
                $closedAt = $shift->status === 'active' ? null : $shift->closed_at;
                $endForDuration = $closedAt ?? now();
                $mins = ($openedAt && $endForDuration) ? $openedAt->diffInMinutes($endForDuration) : 0;
                $totalSales = (float) $shift->total_cash_tzs + (float) $shift->total_mpesa_tzs + (float) $shift->total_other_tzs;

                return [
                    'staff_name' => $shift->staff->name ?? 'Counter',
                    'status' => $shift->status,
                    'opened_at' => $openedAt?->format('d M Y H:i'),
                    'closed_at' => $closedAt?->format('d M Y H:i'),
                    'duration' => $this->formatShiftDuration($mins),
                    'total_sales' => $totalSales,
                    'cash' => (float) $shift->total_cash_tzs,
                    'mpesa' => (float) $shift->total_mpesa_tzs,
                    'other' => (float) $shift->total_other_tzs,
                ];
            })
            ->values()
            ->all();

        $paidRevenue = (float) $paidOrders->sum('total_price_tsh');
        $pendingRevenue = (float) $unpaidOrders->sum('total_price_tsh');
        $totalCash = (float) collect($periodShifts)->sum('cash');
        $totalMpesa = (float) collect($periodShifts)->sum('mpesa');
        $totalOther = (float) collect($periodShifts)->sum('other');

        if ($totalCash + $totalMpesa + $totalOther <= 0 && $paidOrders->isNotEmpty()) {
            $totalCash = (float) $paidOrders->filter(fn ($o) => strtolower((string) $o->payment_method) === 'cash')->sum('total_price_tsh');
            $totalMpesa = (float) $paidOrders->filter(fn ($o) => in_array(strtolower((string) $o->payment_method), ['mpesa', 'm-pesa', 'mobile_money'], true))->sum('total_price_tsh');
            $totalOther = max(0, $paidRevenue - $totalCash - $totalMpesa);
        }

        $periodTitles = [
            'daily' => 'DAILY COUNTER SALES SHEET',
            'weekly' => 'WEEKLY COUNTER SALES SUMMARY',
            'monthly' => 'MONTHLY COUNTER SALES SUMMARY',
        ];

        $report = [
            'title' => $periodTitles[$dateType] ?? 'PERIOD COUNTER SALES REPORT',
            'period_label' => ucfirst($dateType),
            'range_label' => $startDate->format('d M Y') . ($startDate->isSameDay($endDate) ? '' : ' – ' . $endDate->format('d M Y')),
            'start_date' => $startDate->format('F d, Y'),
            'end_date' => $endDate->format('F d, Y'),
            'is_manager' => $isManager,
            'staff_name' => $user->name ?? 'Counter',
            'generated_by' => $user->name ?? 'Staff',
            'shift_count' => count($periodShifts),
            'shifts' => $periodShifts,
            'order_count' => $paidOrders->count(),
            'guest_count' => $this->countShiftGuests($paidOrders),
            'total_sales' => $paidRevenue,
            'total_cash' => $totalCash,
            'total_mpesa' => $totalMpesa,
            'total_other' => $totalOther,
            'unpaid_total' => $pendingRevenue,
            'unpaid_guest_count' => count($unpaidGuests),
            'unpaid_order_count' => $unpaidOrders->count(),
            'debt_collections_total' => (float) $paidOrders->filter(fn ($o) => $o->wasPaidFromPriorDebt())->sum('total_price_tsh'),
            'debt_collections_count' => $paidOrders->filter(fn ($o) => $o->wasPaidFromPriorDebt())->count(),
            'cancelled_count' => $cancelledOrders->count(),
            'cancelled_value' => (float) $cancelledOrders->sum('total_price_tsh'),
            'items' => $this->mapShiftSaleItems($paidOrders, 'other', true),
            'unpaid_guests' => $unpaidGuests,
            'cancelled_items' => $cancelledOrders->map(function ($order) {
                return [
                    'time' => optional($order->cancelled_at)->format('d M H:i'),
                    'item' => data_get($order->service_specific_data, 'item_name')
                        ?? $order->service->name
                        ?? 'Item',
                    'guest' => $this->guestLabelForSale($order),
                    'qty' => (float) $order->quantity,
                    'amount' => (float) $order->total_price_tsh,
                    'reason' => $order->cancellation_reason ?: '—',
                    'by' => $order->cancelledBy->name ?? '—',
                ];
            })->values()->all(),
        ];

        $filename = 'period-report-' . $dateType . '-' . $startDate->format('Ymd') . '-' . $endDate->format('Ymd') . '.pdf';

        return Pdf::loadView('dashboard.print-period-sales-report', compact('report'))
            ->setPaper('a4', 'portrait')
            ->download($filename);
    }

    private function barOrderCategories(): array
    {
        return ['drinks', 'non_alcoholic_beverage', 'water', 'juices', 'energy_drinks', 'bar',
            'beverage', 'soda', 'beverages', 'hot_beverages', 'soft_drinks', 'beers', 'wines', 'spirits',
            'cocktails', 'liquor', 'food', 'restaurant', 'traditional', 'bites', 'snacks', 'chai', 'fruit_salad'];
    }

    private function resolveOrderSummaryPeriod(Request $request): array
    {
        $dateType = $request->input('date_type', 'daily');
        $date = $request->filled('date')
            ? \Carbon\Carbon::parse($request->date)->startOfDay()
            : now()->startOfDay();

        if ($dateType === 'weekly') {
            // Weekly defaults to the previous full week (not current week of "today").
            if (!$request->filled('date') || $date->isSameDay(now())) {
                $date = now()->subWeek()->startOfDay();
            }
            $startDate = $date->copy()->startOfWeek();
            $endDate = $date->copy()->endOfWeek();
            $date = $startDate->copy();
        } elseif ($dateType === 'monthly') {
            $startDate = $date->copy()->startOfMonth();
            $endDate = $date->copy()->endOfMonth();
            $date = $startDate->copy();
        } else {
            $startDate = $date->copy()->startOfDay();
            $endDate = $date->copy()->endOfDay();
        }

        return compact('dateType', 'date', 'startDate', 'endDate');
    }

    private function fetchUnpaidOrdersForPeriod($user, bool $isManager, $startDate, $endDate)
    {
        $barCategories = $this->barOrderCategories();

        $query = ServiceRequest::with(['service', 'booking.room', 'approvedBy'])
            ->where(function ($q) use ($barCategories) {
                $q->whereHas('service', fn ($sq) => $sq->whereIn('category', $barCategories))
                    ->orWhereIn('service_id', [3, 4]);
            })
            ->whereIn('payment_status', ['pending', 'room_charge'])
            ->whereNotIn('status', ['cancelled'])
            ->where(function ($q) use ($startDate, $endDate) {
                $q->whereBetween('completed_at', [$startDate, $endDate])
                    ->orWhere(function ($q2) use ($startDate, $endDate) {
                        $q2->whereNull('completed_at')
                            ->whereBetween('requested_at', [$startDate, $endDate]);
                    });
            });

        if (!$isManager) {
            $query->where('approved_by', $user->id);
        }

        return $query->orderByDesc('completed_at')->orderByDesc('requested_at')->get();
    }

    /**
     * All unpaid counter orders (no date limit) for Debt Management.
     */
    private function fetchAllUnpaidOrders($user, bool $canSeeAll)
    {
        $barCategories = $this->barOrderCategories();

        $query = ServiceRequest::with(['service', 'booking.room', 'approvedBy', 'shiftClosure.staff'])
            ->where(function ($q) use ($barCategories) {
                $q->whereHas('service', fn ($sq) => $sq->whereIn('category', $barCategories))
                    ->orWhereIn('service_id', [3, 4]);
            })
            ->whereIn('payment_status', ['pending', 'room_charge', 'unpaid'])
            ->whereNotIn('status', ['cancelled']);

        if (!$canSeeAll) {
            // Own sales OR unpaid sealed onto one of this counter's closed/active shifts
            $query->where(function ($q) use ($user) {
                $q->where('approved_by', $user->id)
                    ->orWhereIn('shift_closure_id', function ($sub) use ($user) {
                        $sub->select('id')
                            ->from('shift_closures')
                            ->where('staff_id', $user->id);
                    });
            });
        }

        return $query->orderByDesc('completed_at')->orderByDesc('requested_at')->get();
    }

    /**
     * Resolve which counter shift an unpaid order belongs to.
     */
    private function shiftInfoForOrder($order, array &$cache = []): array
    {
        $cacheKey = 'order:' . $order->id;
        if (isset($cache[$cacheKey])) {
            return $cache[$cacheKey];
        }

        $shift = $order->shiftClosure;
        if (!$shift && $order->approved_by) {
            $at = $order->completed_at ?? $order->requested_at ?? now();
            $staffCacheKey = 'staff:' . $order->approved_by . ':' . optional($at)->format('YmdHi');
            if (isset($cache[$staffCacheKey])) {
                $shift = $cache[$staffCacheKey];
            } else {
                $shift = ShiftClosure::with('staff')
                    ->where('staff_id', $order->approved_by)
                    ->where('opened_at', '<=', $at)
                    ->where(function ($q) use ($at) {
                        $q->whereNull('closed_at')
                            ->orWhere('closed_at', '>=', $at);
                    })
                    ->orderByDesc('id')
                    ->first();

                // Fallback: nearest closed shift of that staff around order time
                if (!$shift) {
                    $shift = ShiftClosure::with('staff')
                        ->where('staff_id', $order->approved_by)
                        ->whereNotNull('closed_at')
                        ->where('opened_at', '<=', $at)
                        ->orderByDesc('closed_at')
                        ->first();
                }

                $cache[$staffCacheKey] = $shift;
            }
        }

        if (!$shift) {
            $info = [
                'staff_name' => $order->approvedBy->name ?? null,
                'label' => $order->approvedBy
                    ? ('Shift for ' . $order->approvedBy->name . ' (unknown)')
                    : 'Unknown shift',
                'status' => null,
            ];
            $cache[$cacheKey] = $info;
            return $info;
        }

        $opened = $shift->opened_at ?? $shift->created_at;
        $closed = $shift->closed_at;
        $staffName = $shift->staff->name ?? ($order->approvedBy->name ?? 'Counter');
        $openLabel = $opened ? $opened->format('d M H:i') : '—';
        $closeLabel = $closed ? $closed->format('d M H:i') : 'still open';
        $status = $shift->status === 'active' ? 'OPEN' : 'CLOSED';

        $info = [
            'staff_name' => $staffName,
            'label' => "Shift for {$staffName} ({$openLabel} – {$closeLabel})",
            'status' => $status,
        ];
        $cache[$cacheKey] = $info;

        return $info;
    }

    /**
     * Dedicated Stock Transfers Page
     */
    public function transfers(Request $request)
    {
        $user = Auth::guard('staff')->user();

        $query = StockTransfer::with(['product', 'productVariant', 'transferredBy'])
            ->where('received_by', $user->id);

        // Status filter
        if ($request->has('status') && in_array($request->status, ['pending', 'completed', 'cancelled'])) {
            $query->where('status', $request->status);
        }

        // Sort by date (pending first effectively via status check, but mainly date)
        $transfers = $query->orderBy('transfer_date', 'desc')
            ->orderBy('created_at', 'desc')
            ->paginate(20);

        $role = 'bar_keeper';

        return view('dashboard.bar-keeper-transfers', compact('transfers', 'role'));
    }

    /**
     * My Stock Overview Page
     */
    public function stock(Request $request)
    {
        $user = Auth::guard('staff')->user();
        $role = strtolower($user->role ?? 'bar_keeper');
        $isManager = in_array($role, ['manager', 'restaurant_manager', 'super_admin'], true);

        // 1. Fetch Key Data
        // ----------------------------------------

        // A. Transfers (IN)
        $transfersQuery = StockTransfer::with(['product', 'productVariant'])
            ->where('status', 'completed');

        if (!$isManager) {
            $transfersQuery->where('received_by', $user->id);
        }
        $allTransfers = $transfersQuery->get();

        // B. Sales (OUT) - All POS Categories
        $barCategories = ['drinks', 'beverage', 'non_alcoholic_beverage', 'water', 'juices', 'energy_drinks', 'bar', 'soft_drinks', 'beers', 'wines', 'spirits', 'cocktails', 'liquor', 'supplies', 'equipment', 'sauces', 'hot_beverages'];

        $allSales = \App\Models\ServiceRequest::with(['service'])
            ->where(function ($q) use ($barCategories) {
                $q->whereHas('service', function ($query) use ($barCategories) {
                    $query->whereIn('category', $barCategories);
                })->orWhereIn('service_id', [3, 4]);
            })
            ->where('status', 'completed')
            ->get();

        // 2. Build Stock Map
        // ----------------------------------------
        $stockMap = [];

        // Initialize from ALL relevant variants to ensures cards show up even with 0 stock
        $allVariants = \App\Models\ProductVariant::with(['product'])
            ->whereHas('product', function ($q) use ($barCategories) {
                $q->whereIn('category', $barCategories);
            })
            ->where('is_visible_to_bar', true) // Filter hidden items
            ->get();

        foreach ($allVariants as $variant) {
            $key = $variant->product_id . '_' . $variant->id;

            $stockMap[$key] = [
                'product_id' => $variant->product_id,
                'variant_id' => $variant->id,
                'product_name' => $variant->variant_name ?: $variant->product->name,
                'brand_name' => $variant->product->name,
                'product_image' => $variant->image ?: $variant->product->image,
                'product_category' => $variant->product->category ?? 'other',
                'category_name' => $variant->product->category_name ?? 'Other',
                'variant_name' => $variant->measurement ?? '',
                'packaging' => $variant->packaging ?? 'unit',

                // PIC Configuration
                'servings_per_pic' => (float) ($variant->servings_per_pic ?? 1),
                'selling_unit' => $variant->selling_unit ?? 'pic',
                'can_sell_as_pic' => $variant->can_sell_as_pic,
                'can_sell_as_serving' => $variant->can_sell_as_serving,

                // Prices
                'selling_price_per_pic' => (float) ($variant->selling_price_per_pic ?? 0),
                'selling_price_per_serving' => (float) ($variant->selling_price_per_serving ?? 0),

                // Metrics (In PICs)
                'opening_stock' => (float) ($variant->opening_stock ?? 0),
                'total_received_pics' => (float) ($variant->opening_stock ?? 0), // Start with opening stock
                'total_sold_pics' => 0,
                'current_stock_pics' => 0,
                'total_servings_available' => 0,
                'minimum_stock' => $variant->minimum_stock_level ?? 0,

                // Cost tracking
                'total_cost' => 0,
                'unit_cost' => 0,

                // Financials
                'revenue_pic' => 0,
                'revenue_serving' => 0,
                'expected_profit' => 0,
                'current_profit' => 0,
                'profit_difference' => 0,
                'nearest_expiry' => null,
                'revenue_generated' => 0,
            ];
        }

        // Add Received Quantity from Transfers
        foreach ($allTransfers as $transfer) {
            $key = $transfer->product_id . '_' . $transfer->product_variant_id;

            if (!isset($stockMap[$key]))
                continue;

            $itemsPerPackage = $transfer->productVariant->items_per_package ?? 1;

            $picsReceived = 0;
            if ($transfer->quantity_unit === 'packages') {
                $picsReceived = (float) $transfer->quantity_transferred * (float) $itemsPerPackage;
            } else {
                $picsReceived = (float) $transfer->quantity_transferred;
            }

            $stockMap[$key]['total_received_pics'] += $picsReceived;
            $stockMap[$key]['total_cost'] += (float) ($transfer->total_cost ?? 0);

            // Track nearest expiry
            if ($transfer->expiry_date) {
                $expDate = \Carbon\Carbon::parse($transfer->expiry_date);
                if (!$stockMap[$key]['nearest_expiry'] || $expDate->lt($stockMap[$key]['nearest_expiry'])) {
                    $stockMap[$key]['nearest_expiry'] = $expDate;
                }
            }
        }

        // Calculate average unit cost for each item
        foreach ($stockMap as &$item) {
            if ($item['total_received_pics'] > 0) {
                $item['unit_cost'] = $item['total_cost'] / $item['total_received_pics'];
            }
        }

        // 3. Process Sales (Deduct from Stock)
        // ----------------------------------------
        foreach ($allSales as $sale) {
            $meta = $sale->service_specific_data;
            if (!isset($meta['product_id']) || !isset($meta['product_variant_id'])) {
                continue;
            }

            $key = $meta['product_id'] . '_' . $meta['product_variant_id'];

            if (isset($stockMap[$key])) {
                $item = &$stockMap[$key];
                $qtySold = (float) $sale->quantity;
                $unitPrice = (float) $sale->unit_price_tsh;

                // Precision check for unit matching
                $isPicSale = abs($unitPrice - $item['selling_price_per_pic']) < 100;

                if ($isPicSale) {
                    $item['total_sold_pics'] += $qtySold;
                } else {
                    $ratio = $item['servings_per_pic'] > 0 ? $item['servings_per_pic'] : 1;
                    $item['total_sold_pics'] += ($qtySold / $ratio);
                }

                $item['revenue_generated'] += (float) $sale->total_price_tsh;
            }
        }

        // 4. Calculate Finals
        // ----------------------------------------
        foreach ($stockMap as &$item) {
            $item['current_stock_pics'] = max(0, $item['total_received_pics'] - $item['total_sold_pics']);

            // Breakdown for display
            $item['full_bottles'] = floor($item['current_stock_pics'] + 0.0001); // Handle rounding
            $item['open_stock_fraction'] = max(0, $item['current_stock_pics'] - $item['full_bottles']);
            $item['open_servings'] = round($item['open_stock_fraction'] * $item['servings_per_pic']);

            $item['sold_full_bottles'] = floor($item['total_sold_pics'] + 0.0001);
            $item['sold_fraction'] = max(0, $item['total_sold_pics'] - $item['sold_full_bottles']);
            $item['sold_servings'] = round($item['sold_fraction'] * $item['servings_per_pic']);

            $item['total_servings_available'] = floor(($item['current_stock_pics'] * $item['servings_per_pic']) + 0.0001);

            // Financial Potential
            if ($item['selling_price_per_serving'] > 0) {
                $item['revenue_potential'] = $item['total_servings_available'] * $item['selling_price_per_serving'];
            } else {
                $item['revenue_potential'] = $item['current_stock_pics'] * $item['selling_price_per_pic'];
            }

            $item['revenue_pic'] = $item['current_stock_pics'] * $item['selling_price_per_pic'];
            $item['revenue_serving'] = $item['revenue_potential'];

            // Profit Calculations
            $currentCost = $item['current_stock_pics'] * $item['unit_cost'];
            $item['current_profit'] = $item['revenue_serving'] - $currentCost;

            $soldCost = $item['total_sold_pics'] * $item['unit_cost'];
            $item['profit_generated'] = $item['revenue_generated'] - $soldCost;

            $item['profit_per_pic'] = max(0, $item['selling_price_per_pic'] - $item['unit_cost']);
            if ($item['servings_per_pic'] > 0) {
                $item['profit_per_serving'] = max(0, $item['selling_price_per_serving'] - ($item['unit_cost'] / $item['servings_per_pic']));
            } else {
                $item['profit_per_serving'] = 0;
            }

        }

        $myStock = collect($stockMap)->sortBy('product_name');

        // Group by category for tabs
        $categories = $myStock->groupBy('product_category')->sortKeys();

        return view('dashboard.bar-keeper-stock', compact('myStock', 'role', 'categories'));
    }

    /**
     * Update product variant prices (Both PIC and Serving)
     */
    public function updatePrices(Request $request, \App\Models\ProductVariant $variant)
    {
        $request->validate([
            'selling_price_per_pic' => 'required|numeric|min:0',
            'selling_price_per_serving' => 'nullable|numeric|min:0',
        ]);

        try {
            $oldPic = $variant->selling_price_per_pic;
            $oldServing = $variant->selling_price_per_serving;

            $variant->selling_price_per_pic = $request->selling_price_per_pic;
            $variant->selling_price_per_serving = $request->selling_price_per_serving ?? 0;

            // Record Price History
            $history = $variant->price_history;
            if (!is_array($history)) {
                $history = json_decode((string) $history, true) ?? [];
            }
            $history[] = [
                'old_pic' => $oldPic,
                'old_serving' => $oldServing,
                'new_pic' => $request->selling_price_per_pic,
                'new_serving' => $request->selling_price_per_serving ?? 0,
                'user' => Auth::guard('staff')->user()->name,
                'date' => now()->toDateTimeString()
            ];
            $variant->price_history = $history;
            $variant->save();

            return response()->json([
                'success' => true,
                'message' => 'Prices updated successfully for ' . ($variant->product->name ?? 'Product')
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error updating prices: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Toggle visibility of an item for the bar keeper
     */
    public function toggleBarVisibility(Request $request, $variantId)
    {
        try {
            $variant = \App\Models\ProductVariant::findOrFail($variantId);
            $variant->is_visible_to_bar = $request->input('visible', false) == 'true' || $request->input('visible') === true;
            $variant->save();

            return response()->json([
                'success' => true,
                'message' => $variant->is_visible_to_bar ? 'Item restored to inventory.' : 'Item hidden from counter inventory.'
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error toggling visibility: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get usage tracking for a bar item
     */
    public function getBarItemUsageTrack(\App\Models\ProductVariant $variant)
    {
        $movements = collect();

        // 1. Transfers (IN)
        $transfers = \App\Models\StockTransfer::where('product_variant_id', $variant->id)
            ->where('status', 'completed')
            ->get();

        foreach ($transfers as $t) {
            $itemsPerPackage = $variant->items_per_package ?? 1;
            $qty = ($t->quantity_unit === 'packages') ? ($t->quantity_transferred * $itemsPerPackage) : $t->quantity_transferred;

            $movements->push([
                'date' => $t->received_at ?: $t->updated_at,
                'type' => 'Stock Received',
                'change' => (float) $qty,
                'is_addition' => true,
                'user' => $t->receivedBy->name ?? 'System',
                'notes' => $t->notes ?: 'Transfer from warehouse'
            ]);
        }

        // 2. Sales (OUT)
        $barCategories = ['drinks', 'alcoholic_beverage', 'non_alcoholic_beverage', 'water', 'juices', 'energy_drinks', 'food', 'restaurant', 'spirits', 'wines', 'cocktails', 'hot_beverages', 'soft_drinks', 'beers', 'liquor', 'traditional', 'bites', 'snacks', 'chai', 'fruit_salad'];

        $sales = \App\Models\ServiceRequest::where('status', 'completed')
            ->whereHas('service', function ($q) use ($barCategories) {
                $q->whereIn('category', $barCategories);
            })
            ->get();

        foreach ($sales as $s) {
            $meta = $s->service_specific_data;
            if (isset($meta['product_variant_id']) && $meta['product_variant_id'] == $variant->id) {
                // Check if it was a pic sale or serving sale
                $unitPrice = (float) $s->unit_price_tsh;
                $isPicSale = abs($unitPrice - (float) $variant->selling_price_per_pic) < 100;

                $qtyDeduction = 0;
                if ($isPicSale) {
                    $qtyDeduction = $s->quantity;
                } else {
                    $servingsPerPic = $variant->servings_per_pic > 0 ? $variant->servings_per_pic : 1;
                    $qtyDeduction = ($s->quantity / $servingsPerPic);
                }

                $movements->push([
                    'date' => $s->completed_at ?: $s->created_at,
                    'type' => $s->is_walk_in ? 'Walk-in Sale' : 'Room Service',
                    'change' => (float) $qtyDeduction,
                    'is_addition' => false,
                    'user' => 'System',
                    'notes' => $s->booking ? 'Room ' . $s->booking->room->room_number : 'Direct Sale'
                ]);
            }
        }

        // 2.5 Price Changes (LOGS)
        $history = $variant->price_history;
        if (!is_array($history)) {
            $history = json_decode((string) $history, true) ?? [];
        }
        foreach ($history as $h) {
            $movements->push([
                'date' => $h['date'],
                'type' => 'Price Change',
                'change' => (float) $h['new_pic'],
                'is_addition' => null, // neutral
                'user' => $h['user'],
                'notes' => "PIC: " . number_format($h['old_pic']) . " -> " . number_format($h['new_pic']) . " | Glass: " . number_format($h['old_serving']) . " -> " . number_format($h['new_serving']),
                'is_price_change' => true
            ]);
        }

        // 3. Sort by date and calculate running balance
        $ascMovements = $movements->sortBy('date');
        $runningBalance = 0;
        $formatted = [];

        foreach ($ascMovements as $m) {
            if (isset($m['is_addition']) && $m['is_addition'] !== null) {
                if ($m['is_addition']) {
                    $runningBalance += $m['change'];
                } else {
                    $runningBalance -= $m['change'];
                }
            }

            $ratio = (float) ($variant->servings_per_pic ?? 1);

            // Format Change
            $changeText = "";
            if ($m['type'] === 'Price Change') {
                $changeText = "New Price";
            } else {
                $prefix = $m['is_addition'] ? '+' : '-';
                $val = (float) $m['change'];
                if ($ratio > 1 && ($val - (int) $val) > 0.001) {
                    $cFull = floor($val);
                    $cGls = round(($val - $cFull) * $ratio);
                    $changeText = $prefix . ($cFull > 0 ? $cFull . ' Bot ' : '') . ($cGls > 0 ? ($cFull > 0 ? '+ ' : '') . $cGls . ' gls' : '');
                } else {
                    $changeText = $prefix . number_format($val, 1);
                }
            }

            // Format Balance
            $balanceText = "";
            if ($m['type'] === 'Price Change') {
                $balanceText = number_format((float) $m['change'], 0);
            } else {
                $bAbs = abs($runningBalance);
                if ($ratio > 1 && ($bAbs - (int) $bAbs) > 0.001) {
                    $bFull = floor($bAbs);
                    $bGls = round(($bAbs - $bFull) * $ratio);
                    $balanceText = ($bFull > 0 ? $bFull . ' Bot ' : '') . ($bGls > 0 ? ($bFull > 0 ? '+ ' : '') . $bGls . ' gls' : '');
                } else {
                    $balanceText = number_format($runningBalance, 1);
                }
            }

            $formatted[] = [
                'date' => \Carbon\Carbon::parse($m['date'])->format('M d, Y H:i'),
                'type' => $m['type'],
                'quantity' => $changeText,
                'balance' => $balanceText,
                'unit' => ($m['type'] === 'Price Change') ? 'TSH' : 'Pic',
                'user' => $m['user'],
                'notes' => $m['notes'],
                'is_addition' => $m['is_addition'],
                'is_price_change' => isset($m['is_price_change']) ? $m['is_price_change'] : false
            ];
        }

        return response()->json([
            'success' => true,
            'item_name' => ($variant->product->name ?? 'Deleted Product') . ' (' . $variant->measurement . ')',
            'movements' => array_reverse($formatted)
        ]);
    }

    /**
     * Display all recorded items (walk-in sales and ceremony consumption)
     */
    public function recordedItems(Request $request)
    {
        $user = Auth::guard('staff')->user();
        $role = strtolower($user->role ?? 'bar_keeper');

        $query = ServiceRequest::with(['service', 'dayService'])
            ->where('is_walk_in', true)
            ->orderBy('created_at', 'desc');

        // Filter by date range
        if ($request->filled('start_date')) {
            $query->whereDate('created_at', '>=', $request->start_date);
        }
        if ($request->filled('end_date')) {
            $query->whereDate('created_at', '<=', $request->end_date);
        }

        // Filter by payment status
        if ($request->filled('payment_status')) {
            $query->where('payment_status', $request->payment_status);
        }

        // Filter by type (ceremony vs walk-in)
        if ($request->filled('item_type')) {
            if ($request->item_type === 'ceremony') {
                $query->whereNotNull('day_service_id');
            } elseif ($request->item_type === 'walk_in') {
                $query->whereNull('day_service_id');
            }
        }

        $recordedItems = $query->paginate(20);

        // Calculate statistics
        $stats = [
            'total_items' => ServiceRequest::where('is_walk_in', true)->count(),
            'total_paid' => ServiceRequest::where('is_walk_in', true)->where('payment_status', 'paid')->count(),
            'total_unpaid' => ServiceRequest::where('is_walk_in', true)->where('payment_status', 'pending')->count(),
            'total_revenue' => ServiceRequest::where('is_walk_in', true)->where('payment_status', 'paid')->sum('total_price_tsh'),
            'ceremony_items' => ServiceRequest::where('is_walk_in', true)->whereNotNull('day_service_id')->count(),
            'walk_in_items' => ServiceRequest::where('is_walk_in', true)->whereNull('day_service_id')->count(),
        ];

        return view('dashboard.bar-keeper-recorded-items', compact('recordedItems', 'stats', 'role'));
    }

    /**
     * Update minimum stock level for a product variant
     */
    public function updateMinimumStock(Request $request, $variantId)
    {
        // Manager should not set Inventory Alert as per user request
        if (strtolower(Auth::guard('staff')->user()->role->name ?? '') === 'manager') {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized. Managers cannot adjust stock thresholds.',
            ], 403);
        }

        $request->validate([
            'minimum_stock' => 'required|numeric|min:0',
        ]);

        $variant = \App\Models\ProductVariant::findOrFail($variantId);

        $variant->update([
            'minimum_stock_level' => $request->minimum_stock,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Minimum stock level updated successfully!',
        ]);
    }

    /**
     * Print walk-in docket/receipt
     */
    public function printDocket(ServiceRequest $serviceRequest)
    {
        $user = Auth::guard('staff')->user();

        // Get all items for this walk-in customer (group by walk_in_name if multiple items)
        $items = collect([$serviceRequest]);

        // If this is part of a multi-item order, get all items
        if ($serviceRequest->is_walk_in && $serviceRequest->walk_in_name) {
            $items = ServiceRequest::where('is_walk_in', true)
                ->where('walk_in_name', $serviceRequest->walk_in_name)
                ->where('status', '!=', 'cancelled')
                ->whereDate('created_at', $serviceRequest->created_at->toDateString())
                ->get();
        }

        $totalAmount = $items->sum('total_price_tsh');
        $walkInName = $serviceRequest->walk_in_name ?? 'General Walk-in';
        $guestName = str_ireplace('Walk-in ', '', $walkInName);

        return view('dashboard.print-walk-in-docket', compact('items', 'totalAmount', 'guestName', 'serviceRequest'));
    }

    /**
     * Print Docket for All Items in a Guest Group
     */
    public function printGroupDocket(Request $request)
    {
        // Get group key from request
        $isWalkIn = $request->input('is_walk_in', false);
        $identifier = $request->input('identifier'); // walk_in_name or booking_id

        // Fetch all orders for this group
        $orders = ServiceRequest::with(['service', 'booking.room', 'dayService']);

        if ($isWalkIn) {
            $orders = $orders->where('is_walk_in', true)
                ->where('walk_in_name', $identifier);
        } else {
            $orders = $orders->where('booking_id', $identifier);
        }

        $orders = $orders->orderBy('requested_at', 'desc')->get();

        if ($orders->isEmpty()) {
            abort(404, 'No orders found');
        }

        // If walk-in, further filter by date to avoid picking up same name from different days
        if ($isWalkIn) {
            $firstDate = $orders->first()->requested_at->toDateString();
            $orders = $orders->filter(function ($o) use ($firstDate) {
                return $o->requested_at->toDateString() === $firstDate;
            });
        }

        $first = $orders->first();

        // Determine Destination
        $destination = 'Internal';
        if ($first->is_walk_in) {
            $walkInName = $first->walk_in_name ?? 'Guest';
            $destination = str_contains(strtolower($walkInName), 'walk-in') ? $walkInName : 'WALK-IN (' . $walkInName . ')';
        } elseif ($first->booking) {
            $destination = 'ROOM ' . ($first->booking->room->room_number ?? 'N/A');
        }

        // Determine Guest Name
        $guestName = $first->is_walk_in ? ($first->walk_in_name ?? 'General Guest') : ($first->booking->guest_name ?? 'Hotel Guest');
        
        // Clean up guest name for walk-ins (remove "Walk-in " prefix)
        if ($first->is_walk_in) {
            $guestName = str_ireplace('Walk-in ', '', $guestName);
        }

        // Determine Requested By (Waiter or Bar)
        $requestedBy = 'Bar Keeper';
        if ($first->reception_notes && str_contains($first->reception_notes, 'Waiter: ')) {
            $parts = explode('Waiter: ', $first->reception_notes);
            $byParts = explode(' - Msg:', $parts[1] ?? '');
            $requestedBy = $byParts[0] ?? 'Waiter';
        }

        // Calculate total
        $totalAmount = $orders->sum('total_price_tsh');

        return view('dashboard.print-waiter-group-docket', compact('orders', 'destination', 'guestName', 'requestedBy', 'totalAmount', 'first'));
    }

    /**
     * Get shift summary (sales linked to the active shift)
     */
    public function getShiftSummary()
    {
        $staffId = Auth::guard('staff')->id();

        $activeShift = ShiftClosure::where('staff_id', $staffId)
            ->where('status', 'active')
            ->first();

        if (!$activeShift) {
            return response()->json([
                'success' => false,
                'message' => 'You do not have an open shift.',
                'summary' => [
                    'total_cash' => 0,
                    'total_mpesa' => 0,
                    'total_other' => 0,
                    'count' => 0,
                ],
            ], 400);
        }

        // Only sales from this open shift window (never prior unlinked sales).
        $shiftSales = $this->paidSalesForShift($staffId, $activeShift);

        $openedAt = $activeShift->opened_at ?? $activeShift->created_at;
        $closingAt = now();
        $durationMinutes = $openedAt ? $openedAt->diffInMinutes($closingAt) : 0;

        $summary = [
            'total_cash' => (float) $shiftSales->where('payment_method', 'cash')->sum('total_price_tsh'),
            'total_mpesa' => (float) $shiftSales->where('payment_method', 'mpesa')->sum('total_price_tsh'),
            'total_other' => (float) $shiftSales->whereNotIn('payment_method', ['cash', 'mpesa'])->sum('total_price_tsh'),
            'count' => $shiftSales->count(),
            'total_sales' => (float) $shiftSales->sum('total_price_tsh'),
            'total_guests' => $this->countShiftGuests($shiftSales),
            'opened_at' => $openedAt?->format('d M Y H:i'),
            'closing_at' => $closingAt->format('d M Y H:i'),
            'opened_at_iso' => $openedAt?->toIso8601String(),
            'duration_minutes' => $durationMinutes,
            'duration_label' => $this->formatShiftDuration($durationMinutes),
            'staff_name' => Auth::guard('staff')->user()->name ?? 'Counter',
        ];

        return response()->json([
            'success' => true,
            'summary' => $summary
        ]);
    }

    private function countShiftGuests($shiftSales): int
    {
        return $shiftSales->map(function ($sale) {
            if ($sale->is_walk_in) {
                return 'walk:' . strtolower(trim((string) ($sale->walk_in_name ?: 'guest')));
            }

            if ($sale->booking_id) {
                return 'booking:' . $sale->booking_id;
            }

            $room = $sale->booking?->room?->room_number;
            $guest = $sale->booking?->guest_name;

            return 'guest:' . strtolower(trim(($room ? 'room-' . $room : '') . '|' . ($guest ?: 'unknown')));
        })->unique()->count();
    }

    private function formatShiftDuration(int $minutes): string
    {
        $hours = intdiv(max(0, $minutes), 60);
        $mins = max(0, $minutes) % 60;

        if ($hours > 0 && $mins > 0) {
            return $hours . 'h ' . $mins . 'm';
        }
        if ($hours > 0) {
            return $hours . 'h';
        }

        return $mins . 'm';
    }

    /**
     * Sales belonging only to this shift window.
     * Never pulls older unlinked sales into a newer shift.
     */
    private function scopeSalesForShift($query, int $staffId, ShiftClosure $shift)
    {
        $openedAt = $shift->opened_at ?? $shift->created_at;

        return $query->where(function ($q) use ($staffId, $shift, $openedAt) {
            $q->where('shift_closure_id', $shift->id)
                ->orWhere(function ($sub) use ($staffId, $openedAt) {
                    $sub->where('approved_by', $staffId)
                        ->whereNull('shift_closure_id')
                        ->where('completed_at', '>=', $openedAt);
                });
        });
    }

    private function paidSalesForShift(int $staffId, ShiftClosure $shift)
    {
        return $this->scopeSalesForShift(
            ServiceRequest::with(['booking.room', 'service'])
                ->where('payment_status', 'paid')
                ->where(function ($q) {
                    $q->whereNull('service_specific_data->paid_at_reception')
                        ->orWhere('service_specific_data->paid_at_reception', false);
                }),
            $staffId,
            $shift
        )->get();
    }

    private function guestLabelForSale($sale): string
    {
        if ($sale->is_walk_in) {
            return 'Walk-in: ' . ($sale->walk_in_name ?: 'Guest');
        }

        $room = $sale->booking?->room?->room_number;
        $guestName = $sale->booking?->guest_name;

        return $room
            ? ('Room ' . $room . ($guestName ? ' — ' . $guestName : ''))
            : ($guestName ?: 'Guest');
    }

    private function guestKeyForSale($sale): string
    {
        if ($sale->is_walk_in) {
            return 'walk:' . strtolower(trim((string) ($sale->walk_in_name ?: 'guest')));
        }

        if ($sale->booking_id) {
            return 'booking:' . $sale->booking_id;
        }

        return 'guest:' . strtolower(trim($this->guestLabelForSale($sale)));
    }

    /**
     * Group unpaid orders by guest for reports / order summary.
     */
    private function groupUnpaidGuests($unpaidOrders): array
    {
        return $unpaidOrders->groupBy(fn ($sale) => $this->guestKeyForSale($sale))
            ->map(function ($rows) {
                $first = $rows->first();
                $payAtReception = $rows->contains(fn ($o) => $o->payment_status === 'room_charge');
                $allReception = $rows->every(fn ($o) => $o->payment_status === 'room_charge');

                return [
                    'guest' => $this->guestLabelForSale($first),
                    'orders' => $rows->count(),
                    'qty' => (float) $rows->sum('quantity'),
                    'amount' => (float) $rows->sum('total_price_tsh'),
                    'pay_at_reception' => $payAtReception,
                    'all_reception' => $allReception,
                    'payment_label' => $allReception
                        ? 'Pay at Reception'
                        : ($payAtReception ? 'Mixed (Counter + Reception)' : 'Unpaid at Counter'),
                    'items' => $rows->map(function ($sale) {
                        $payStatus = $sale->payment_status === 'room_charge'
                            ? 'pay_at_reception'
                            : ($sale->payment_status === 'paid' ? 'paid' : 'unpaid');

                        return [
                            'time' => optional($sale->completed_at ?? $sale->requested_at)->format('H:i'),
                            'item' => data_get($sale->service_specific_data, 'item_name')
                                ?? $sale->service->name
                                ?? 'Item',
                            'qty' => (float) $sale->quantity,
                            'amount' => (float) $sale->total_price_tsh,
                            'status' => $sale->status,
                            'payment_status' => $sale->payment_status,
                            'pay_status' => $payStatus,
                        ];
                    })->values()->all(),
                ];
            })
            ->sortByDesc('amount')
            ->values()
            ->all();
    }

    private function unpaidOrdersForShift(int $staffId, ShiftClosure $shift)
    {
        $openedAt = $shift->opened_at ?? $shift->created_at;
        $closedAt = $shift->closed_at ?? now();

        return ServiceRequest::with(['booking.room', 'service'])
            ->whereIn('payment_status', ['pending', 'room_charge', 'unpaid'])
            ->whereNotIn('status', ['cancelled'])
            ->where(function ($q) use ($staffId, $shift, $openedAt, $closedAt) {
                // Already linked to this shift
                $q->where('shift_closure_id', $shift->id)
                    // Or owned by this counter within the shift window
                    ->orWhere(function ($q2) use ($staffId, $openedAt, $closedAt) {
                        $q2->where('approved_by', $staffId)
                            ->where(function ($q3) use ($openedAt, $closedAt) {
                                $q3->whereBetween('completed_at', [$openedAt, $closedAt])
                                    ->orWhere(function ($q4) use ($openedAt, $closedAt) {
                                        $q4->whereNull('completed_at')
                                            ->whereBetween('requested_at', [$openedAt, $closedAt]);
                                    });
                            });
                    });
            })
            ->orderBy('completed_at')
            ->orderBy('requested_at')
            ->get();
    }

    /**
     * Move unpaid counter bills from this shift into Debt Management
     * by sealing them to the closed shift_closure_id.
     */
    private function sealUnpaidToShift(int $staffId, ShiftClosure $shift): int
    {
        $openedAt = $shift->opened_at ?? $shift->created_at;
        $closedAt = $shift->closed_at ?? now();

        $ids = ServiceRequest::whereIn('payment_status', ['pending', 'room_charge', 'unpaid'])
            ->whereNotIn('status', ['cancelled'])
            ->where(function ($q) use ($staffId, $shift, $openedAt, $closedAt) {
                $q->where('shift_closure_id', $shift->id)
                    ->orWhere(function ($q2) use ($staffId, $openedAt, $closedAt) {
                        // Owned by this counter, or orphan unpaid (no owner) in the shift window
                        $q2->where(function ($owner) use ($staffId) {
                            $owner->where('approved_by', $staffId)
                                ->orWhereNull('approved_by');
                        })
                            ->where(function ($q3) use ($openedAt, $closedAt) {
                                $q3->whereBetween('completed_at', [$openedAt, $closedAt])
                                    ->orWhere(function ($q4) use ($openedAt, $closedAt) {
                                        $q4->whereNull('completed_at')
                                            ->whereBetween('requested_at', [$openedAt, $closedAt]);
                                    });
                            });
                    });
            })
            ->pluck('id');

        if ($ids->isEmpty()) {
            return 0;
        }

        ServiceRequest::whereIn('id', $ids)->update(['shift_closure_id' => $shift->id]);
        ServiceRequest::whereIn('id', $ids)->whereNull('approved_by')->update(['approved_by' => $staffId]);

        return $ids->count();
    }

    /**
     * Line items for shift print/PDF report.
     * When $aggregateFood is true, food dishes with the same name are collapsed
     * into one row with summed quantity and amount (e.g. Ugali Dagaa x3).
     */
    private function mapShiftSaleItems($shiftSales, string $paymentFallback = 'other', bool $aggregateFood = false): array
    {
        $foodCategories = [
            'food', 'restaurant', 'traditional', 'bites', 'snacks', 'chai',
            'fruit_salad', 'breakfast', 'lunch', 'dinner',
        ];

        $detailRows = [];
        $foodGroups = [];

        foreach ($shiftSales->sortBy(fn ($s) => $s->completed_at ?? $s->requested_at)->values() as $sale) {
            $fromDebt = $sale->wasPaidFromPriorDebt();
            $paymentLabel = $sale->payment_status === 'pending'
                ? 'Unpaid'
                : ucfirst(str_replace('_', ' ', (string) ($sale->payment_method ?: $paymentFallback)));
            if ($fromDebt && $sale->payment_status === 'paid') {
                $paymentLabel .= ' (from prior debt)';
            }

            $originalOrderAt = data_get($sale->service_specific_data, 'original_order_at');
            $itemName = (string) (data_get($sale->service_specific_data, 'item_name')
                ?? $sale->service->name
                ?? 'Item');

            $row = [
                'time' => optional($sale->completed_at ?? $sale->requested_at)->format('H:i'),
                'item' => $itemName,
                'guest' => $this->guestLabelForSale($sale),
                'qty' => (float) $sale->quantity,
                'payment' => $paymentLabel,
                'amount' => (float) $sale->total_price_tsh,
                'from_prior_debt' => $fromDebt,
                'original_order_at' => $originalOrderAt,
            ];

            $category = strtolower((string) (
                data_get($sale->service_specific_data, 'category')
                ?? $sale->service->category
                ?? ''
            ));
            $isFood = in_array((int) $sale->service_id, [4, 48], true)
                || filled(data_get($sale->service_specific_data, 'recipe_id'))
                || in_array($category, $foodCategories, true);

            if ($aggregateFood && $isFood) {
                $key = mb_strtolower(trim($itemName));
                if (!isset($foodGroups[$key])) {
                    $row['guest'] = '—';
                    $foodGroups[$key] = $row;
                    continue;
                }

                $foodGroups[$key]['qty'] += $row['qty'];
                $foodGroups[$key]['amount'] += $row['amount'];
                if ($foodGroups[$key]['payment'] !== $row['payment']) {
                    $foodGroups[$key]['payment'] = 'Mixed';
                }
                if ($row['from_prior_debt']) {
                    $foodGroups[$key]['from_prior_debt'] = true;
                }
                continue;
            }

            $detailRows[] = $row;
        }

        if (!$aggregateFood || empty($foodGroups)) {
            return $detailRows;
        }

        // Food totals first (A–Z), then individual drink/other lines in sale order.
        $aggregatedFood = collect($foodGroups)
            ->sortBy(fn ($row) => mb_strtolower($row['item']))
            ->values()
            ->all();

        return array_merge($aggregatedFood, $detailRows);
    }

    private function sealSalesToShift(int $staffId, ShiftClosure $shift): void
    {
        $openedAt = $shift->opened_at ?? $shift->created_at;

        ServiceRequest::where('payment_status', 'paid')
            ->where('approved_by', $staffId)
            ->whereNull('shift_closure_id')
            ->where('completed_at', '>=', $openedAt)
            ->where(function ($q) {
                $q->whereNull('service_specific_data->paid_at_reception')
                    ->orWhere('service_specific_data->paid_at_reception', false);
            })
            ->update(['shift_closure_id' => $shift->id]);
    }

    /**
     * Attach leftover unlinked paid sales to the staff's last closed shift
     * so a newly opened shift starts empty.
     */
    private function sealOrphanSalesBeforeNewShift(int $staffId): void
    {
        $previous = ShiftClosure::where('staff_id', $staffId)
            ->whereNotNull('closed_at')
            ->orderByDesc('id')
            ->first();

        if (!$previous) {
            return;
        }

        // Seal every leftover unlinked sale so the next shift starts at zero.
        ServiceRequest::where('payment_status', 'paid')
            ->where('approved_by', $staffId)
            ->whereNull('shift_closure_id')
            ->update(['shift_closure_id' => $previous->id]);
    }

    /**
     * Open a new shift for the current staff member
     */
    public function openShift(Request $request)
    {
        $user = Auth::guard('staff')->user();
        if (CounterShiftContext::isProxySeller($user)) {
            return response()->json([
                'success' => false,
                'message' => 'Restaurant Manager has no personal shift. Select a counter with an open shift to sell on their behalf.',
            ], 403);
        }

        $staffId = Auth::guard('staff')->id();

        // Check if there is already an active shift
        $activeShift = ShiftClosure::where('staff_id', $staffId)
            ->where('status', 'active')
            ->first();

        if ($activeShift) {
            return response()->json([
                'success' => false,
                'message' => 'You already have an open shift. Started at: ' . $activeShift->opened_at->format('H:i')
            ], 400);
        }

        // Attach any leftover unlinked sales to the previous closed shift
        // so this new shift starts clean (no carry-over orders).
        $this->sealOrphanSalesBeforeNewShift($staffId);

        $shift = ShiftClosure::create([
            'staff_id' => $staffId,
            'opened_at' => now(),
            'status' => 'active'
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Shift opened successfully. Good luck!',
            'shift' => $shift
        ]);
    }

    /**
     * Close shift and submit handover
     */
    public function closeShift(Request $request)
    {
        $user = Auth::guard('staff')->user();
        if (CounterShiftContext::isProxySeller($user)) {
            return response()->json([
                'success' => false,
                'message' => 'Restaurant Manager has no personal shift to close. The counter closes their own shift.',
            ], 403);
        }

        $request->validate([
            'amount_submitted' => 'required|numeric|min:0',
            'notes' => 'nullable|string'
        ]);

        $staffId = Auth::guard('staff')->id();

        // Find the active shift
        $activeShift = ShiftClosure::where('staff_id', $staffId)
            ->where('status', 'active')
            ->first();

        if (!$activeShift) {
            return response()->json([
                'success' => false,
                'message' => 'You do not have an open shift. Please open a shift first.'
            ], 400);
        }

        // Only sales from this shift window — seal them so they cannot inflate the next shift.
        $shiftSales = $this->paidSalesForShift($staffId, $activeShift);

        $totalCash = (float) $shiftSales->where('payment_method', 'cash')->sum('total_price_tsh');
        $totalMpesa = (float) $shiftSales->where('payment_method', 'mpesa')->sum('total_price_tsh');
        $totalOther = (float) $shiftSales->whereNotIn('payment_method', ['cash', 'mpesa'])->sum('total_price_tsh');
        $totalSales = $totalCash + $totalMpesa + $totalOther;
        $totalGuests = $this->countShiftGuests($shiftSales);
        $debtCollections = $shiftSales->filter(fn ($s) => $s->wasPaidFromPriorDebt());
        $debtCollectionsTotal = (float) $debtCollections->sum('total_price_tsh');
        $debtCollectionsCount = $debtCollections->count();

        $amountSubmitted = (float) $request->amount_submitted;
        $difference = $amountSubmitted - $totalCash;
        $closedAt = now();
        $openedAt = $activeShift->opened_at ?? $activeShift->created_at;
        $durationMinutes = $openedAt ? $openedAt->diffInMinutes($closedAt) : 0;

        $activeShift->update([
            'closed_at' => $closedAt,
            'total_cash_tzs' => $totalCash,
            'total_mpesa_tzs' => $totalMpesa,
            'total_other_tzs' => $totalOther,
            'amount_submitted_tzs' => $amountSubmitted,
            'difference_tzs' => $difference,
            'status' => 'pending_cashier',
            'notes' => $request->notes
        ]);

        $this->sealSalesToShift($staffId, $activeShift);
        // Explicitly move unpaid bills from this shift into Debt Management
        $debtsMoved = $this->sealUnpaidToShift($staffId, $activeShift);

        $activeShift->refresh();

        $unpaidOrders = $this->unpaidOrdersForShift($staffId, $activeShift);
        $unpaidGuests = $this->groupUnpaidGuests($unpaidOrders);

        $debtMsg = $debtsMoved > 0
            ? " {$debtsMoved} unpaid order(s) moved to Debt Management."
            : '';

        return response()->json([
            'success' => true,
            'message' => 'Shift closed successfully. Please hand over the cash to the Cashier.' . $debtMsg,
            'closure' => $activeShift,
            'debts_moved' => $debtsMoved,
            'download_url' => route('bar-keeper.shifts.report', $activeShift->id, false),
            'report' => [
                'staff_name' => Auth::guard('staff')->user()->name ?? 'Counter',
                'opened_at' => $openedAt?->format('d M Y H:i'),
                'closed_at' => $closedAt->format('d M Y H:i'),
                'duration_label' => $this->formatShiftDuration($durationMinutes),
                'total_guests' => $totalGuests,
                'total_sales' => $totalSales,
                'total_cash' => $totalCash,
                'total_mpesa' => $totalMpesa,
                'total_other' => $totalOther,
                'count' => $shiftSales->count(),
                'amount_submitted' => $amountSubmitted,
                'difference' => $difference,
                'items' => $this->mapShiftSaleItems($shiftSales, 'other', true),
                'debt_collections_total' => $debtCollectionsTotal,
                'debt_collections_count' => $debtCollectionsCount,
                'unpaid_guests' => $unpaidGuests,
                'unpaid_items' => $this->mapShiftSaleItems($unpaidOrders),
                'unpaid_total' => (float) $unpaidOrders->sum('total_price_tsh'),
                'unpaid_guest_count' => count($unpaidGuests),
            ],
        ]);
    }

    /**
     * Download PDF report for a closed shift.
     */
    public function downloadShiftReport(ShiftClosure $shift)
    {
        $user = Auth::guard('staff')->user();
        $role = strtolower(str_replace([' ', '-'], '_', trim((string) ($user->role ?? ''))));

        $canView = ((int) $shift->staff_id === (int) $user->id)
            || in_array($role, ['manager', 'super_admin', 'admin', 'cashier', 'accountant', 'bar_keeper', 'restaurant_manager'], true);

        if (!$canView) {
            abort(403, 'You cannot download this shift report.');
        }

        if ($shift->status === 'active' || !$shift->closed_at) {
            return back()->with('error', 'Shift is not closed yet. The report is available after closing.');
        }

        $openedAt = $shift->opened_at ?? $shift->created_at;
        $closedAt = $shift->closed_at;
        $durationMinutes = $openedAt && $closedAt ? $openedAt->diffInMinutes($closedAt) : 0;
        $totalSales = (float) $shift->total_cash_tzs + (float) $shift->total_mpesa_tzs + (float) $shift->total_other_tzs;

        $shiftSales = ServiceRequest::with(['booking.room', 'service'])
            ->where('shift_closure_id', $shift->id)
            ->where('payment_status', 'paid')
            ->where(function ($q) {
                $q->whereNull('service_specific_data->paid_at_reception')
                    ->orWhere('service_specific_data->paid_at_reception', false);
            })
            ->orderBy('completed_at')
            ->get();

        $shift->loadMissing('staff');
        $staffRole = strtolower((string) ($shift->staff->role ?? ''));
        $isReceptionShift = in_array($staffRole, ['reception', 'receptionist', 'manager'], true);

        $receptionBreakdown = null;
        if ($isReceptionShift) {
            $receptionBreakdown = $shift->receptionCollectionsBreakdown();
            unset($receptionBreakdown['restaurant_orders']);
            $unpaidOrders = collect();
            $unpaidGuests = [];
            $debtCollections = collect();
        } else {
            $unpaidOrders = $this->unpaidOrdersForShift((int) $shift->staff_id, $shift);
            $unpaidGuests = $this->groupUnpaidGuests($unpaidOrders);
            $debtCollections = $shiftSales->filter(fn ($s) => $s->wasPaidFromPriorDebt());
        }

        $report = [
            'shift_id' => $shift->id,
            'staff_name' => $shift->staff->name ?? 'Counter',
            'shift_type' => $isReceptionShift ? 'reception' : 'counter',
            'opened_at' => $openedAt?->format('d M Y H:i'),
            'closed_at' => $closedAt?->format('d M Y H:i'),
            'duration_label' => $this->formatShiftDuration($durationMinutes),
            'total_guests' => $this->countShiftGuests($shiftSales),
            'total_sales' => $totalSales,
            'total_cash' => (float) $shift->total_cash_tzs,
            'total_mpesa' => (float) $shift->total_mpesa_tzs,
            'total_other' => (float) $shift->total_other_tzs,
            'count' => $shiftSales->count(),
            'amount_submitted' => (float) $shift->amount_submitted_tzs,
            'difference' => (float) $shift->difference_tzs,
            'items' => $this->mapShiftSaleItems($shiftSales, 'other', true),
            'debt_collections_total' => (float) $debtCollections->sum('total_price_tsh'),
            'debt_collections_count' => $debtCollections->count(),
            'unpaid_guests' => $unpaidGuests,
            'unpaid_items' => $this->mapShiftSaleItems($unpaidOrders),
            'unpaid_total' => (float) $unpaidOrders->sum('total_price_tsh'),
            'unpaid_guest_count' => count($unpaidGuests),
            'reception_breakdown' => $receptionBreakdown,
        ];

        $filename = 'shift-report-' . $shift->id . '-' . ($closedAt?->format('Ymd-Hi') ?? 'report') . '.pdf';

        $report['staff_name'] = $shift->staff->name ?? $report['staff_name'];

        return Pdf::loadView('dashboard.print-shift-close-report', compact('report'))
            ->download($filename);
    }

    /**
     * Manager force-closes a counter shift that was left open.
     */
    public function forceCloseShift(Request $request, ShiftClosure $shift)
    {
        $manager = Auth::guard('staff')->user();
        $role = strtolower($manager->role ?? '');

        if (!in_array($role, ['manager', 'super_admin', 'restaurant_manager'], true)) {
            return response()->json([
                'success' => false,
                'message' => 'Only manager can force-close a shift.',
            ], 403);
        }

        if ($shift->status !== 'active') {
            return response()->json([
                'success' => false,
                'message' => 'This shift is already closed.',
            ], 400);
        }

        $request->validate([
            'notes' => 'nullable|string|max:500',
            'amount_submitted' => 'nullable|numeric|min:0',
        ]);

        $staffId = (int) $shift->staff_id;

        $shiftSales = $this->paidSalesForShift($staffId, $shift);

        $totalCash = (float) $shiftSales->where('payment_method', 'cash')->sum('total_price_tsh');
        $totalMpesa = (float) $shiftSales->where('payment_method', 'mpesa')->sum('total_price_tsh');
        $totalOther = (float) $shiftSales->whereNotIn('payment_method', ['cash', 'mpesa'])->sum('total_price_tsh');

        $amountSubmitted = $request->filled('amount_submitted')
            ? (float) $request->amount_submitted
            : $totalCash;

        $managerNote = 'Force-closed by manager ' . ($manager->name ?? $manager->id)
            . ' at ' . now()->format('Y-m-d H:i');
        if ($request->filled('notes')) {
            $managerNote .= ' | Reason: ' . $request->notes;
        }

        $shift->update([
            'closed_at' => now(),
            'total_cash_tzs' => $totalCash,
            'total_mpesa_tzs' => $totalMpesa,
            'total_other_tzs' => $totalOther,
            'amount_submitted_tzs' => $amountSubmitted,
            'difference_tzs' => $amountSubmitted - $totalCash,
            'status' => 'pending_cashier',
            'notes' => trim(($shift->notes ? $shift->notes . "\n" : '') . $managerNote),
        ]);

        $this->sealSalesToShift($staffId, $shift);
        $debtsMoved = $this->sealUnpaidToShift($staffId, $shift);

        return response()->json([
            'success' => true,
            'message' => 'Counter shift has been closed by the manager.'
                . ($debtsMoved > 0 ? " {$debtsMoved} unpaid order(s) moved to Debt Management." : ''),
            'closure' => $shift->fresh('staff'),
            'debts_moved' => $debtsMoved,
            'summary' => [
                'total_cash' => $totalCash,
                'total_mpesa' => $totalMpesa,
                'total_other' => $totalOther,
                'count' => $shiftSales->count(),
            ],
        ]);
    }
}
