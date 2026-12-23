<?php

namespace App\Http\Controllers;
use App\Models\Category;
use App\Models\CustomerPayment;
use App\Models\ExpenseVoucher;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SalesReturn;
use App\Models\VendorPayment;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;


class ReportingController extends Controller
{
    private function buildGlobalStockMaps($startDate) {
        $boughtMap = [];
        $soldMap = [];
        
        $productsList = \App\Models\Product::all(['id', 'initial_stock']);
        foreach ($productsList as $p) {
            $boughtMap[$p->id] = (float) $p->initial_stock;
            $soldMap[$p->id] = 0;
        }
        
        $allPurchases = DB::table('purchase_items')->select('product_id', DB::raw('SUM(qty) as total'))->groupBy('product_id')->get();
        foreach ($allPurchases as $p) {
            if (!isset($boughtMap[$p->product_id])) $boughtMap[$p->product_id] = 0;
            $boughtMap[$p->product_id] += (float)$p->total;
        }
        
        $allInwards = DB::table('inward_gatepass_items')->select('product_id', DB::raw('SUM(qty) as total'))->groupBy('product_id')->get();
        foreach ($allInwards as $i) {
            if (!isset($boughtMap[$i->product_id])) $boughtMap[$i->product_id] = 0;
            $boughtMap[$i->product_id] += (float)$i->total;
        }

        $allPReturns = DB::table('purchase_return_items')->select('product_id', DB::raw('SUM(qty) as total'))->groupBy('product_id')->get();
        foreach ($allPReturns as $pr) {
            if (isset($boughtMap[$pr->product_id])) $boughtMap[$pr->product_id] -= (float)$pr->total;
        }

        $salesBefore = DB::table('sales')->whereDate('created_at', '<', $startDate)->select('product', 'qty')->whereNotNull('product')->get();
        foreach ($salesBefore as $s) {
            $pIds = array_map('trim', explode(',', $s->product));
            $qtys = array_map('trim', explode(',', $s->qty));
            foreach ($pIds as $idx => $pidStr) {
                if (!$pidStr) continue;
                $qNum = (float)($qtys[$idx] ?? 0);
                if (!isset($soldMap[$pidStr])) $soldMap[$pidStr] = 0;
                $soldMap[$pidStr] += $qNum;
            }
        }
        
        $returnsBefore = DB::table('sales_returns')->whereDate('created_at', '<', $startDate)->select('product', 'qty')->get();
        foreach ($returnsBefore as $s) {
            $names = array_map('trim', explode(',', $s->product));
            $qtys = array_map('trim', explode(',', $s->qty));
            foreach ($names as $idx => $nStr) {
                if (!$nStr) continue;
                $prodModel = \App\Models\Product::where('item_name', $nStr)->first();
                if ($prodModel) {
                    $pidStr = $prodModel->id;
                    $qNum = (float)($qtys[$idx] ?? 0);
                    if (!isset($soldMap[$pidStr])) $soldMap[$pidStr] = 0;
                    $soldMap[$pidStr] -= $qNum;
                }
            }
        }

        $groupProduced = DB::table('group_products')->select('product_id', DB::raw('SUM(quantity_produced) as total'))->groupBy('product_id')->get();
        foreach ($groupProduced as $g) {
            if (!isset($boughtMap[$g->product_id])) $boughtMap[$g->product_id] = 0;
            $boughtMap[$g->product_id] += (float)$g->total;
        }
        
        $groupUsed = DB::table('group_product_components')->select('product_id', DB::raw('SUM(quantity_used) as total'))->groupBy('product_id')->get();
        foreach ($groupUsed as $g) {
            if (!isset($boughtMap[$g->product_id])) $boughtMap[$g->product_id] = 0;
            $boughtMap[$g->product_id] -= (float)$g->total;
        }

        return [$boughtMap, $soldMap];
    }

    public function reports_hub()
    {
        return view('admin_panel.reporting.index');
    }

    public function item_stock_report()
    {
        // Pagination for the table
        $products = \App\Models\Product::orderBy('item_name', 'asc')
            ->select('id', 'item_code', 'item_name')
            ->paginate(50);
            
        // All products for the dropdown filter
        $allProducts = \App\Models\Product::orderBy('item_name', 'asc')
            ->select('id', 'item_code', 'item_name')
            ->get();

        return view('admin_panel.reporting.item_stock_report', compact('products', 'allProducts'));
    }

    public function fetchItemStock(Request $request)
    {
        $productId = $request->product_id;
        $startDate = $request->filled('start_date') ? $request->start_date : null;
        $endDate   = $request->filled('end_date') ? $request->end_date : null;

        $startDateTime = $startDate ? $startDate . ' 00:00:00' : null;
        $endDateTime   = $endDate ? $endDate . ' 23:59:59' : null;

        $rows = [];
        $grandTotalValue = 0;

        // 🔹 Base query — include only products created within range
        $productsQuery = Product::query();

        if ($productId && $productId !== 'all') {
            $productsQuery->where('id', $productId);
        }

        $perPage = 50;

        $products = $productsQuery
            ->orderBy('item_name')
            ->paginate($perPage);

        foreach ($products as $product) {
            // 🔹 Purchases (filter by invoice purchase_date, not created_at)
            $purchaseQuery = DB::table('purchase_items')
                ->join('purchases', 'purchase_items.purchase_id', '=', 'purchases.id')
                ->where('purchase_items.product_id', $product->id);
            if ($startDate && $endDate) {
                $purchaseQuery->whereBetween('purchases.purchase_date', [$startDate, $endDate]);
            } elseif ($startDate) {
                $purchaseQuery->whereDate('purchases.purchase_date', '>=', $startDate);
            } elseif ($endDate) {
                $purchaseQuery->whereDate('purchases.purchase_date', '<=', $endDate);
            }
            $purchaseData = $purchaseQuery
                ->select(
                    DB::raw('COALESCE(SUM(purchase_items.qty),0) as total_qty'),
                    DB::raw('COALESCE(SUM(purchase_items.line_total),0) as total_amount')
                )
                ->first();

            // 🔹 All-time average unit purchase price (no date filter) for stock value
            $allTimePurchase = DB::table('purchase_items')
                ->where('product_id', $product->id)
                ->select(
                    DB::raw('COALESCE(SUM(qty),0) as total_qty'),
                    DB::raw('COALESCE(SUM(line_total),0) as total_amount')
                )
                ->first();
            $avgUnitPrice = ($allTimePurchase->total_qty > 0)
                ? ($allTimePurchase->total_amount / $allTimePurchase->total_qty)
                : (float) ($product->wholesale_price ?? 0);

            // 🔹 Inward Quantity (from inward_gatepasses)
            $inwardQuery = DB::table('inward_gatepasses')
                ->join('inward_gatepass_items', 'inward_gatepasses.id', '=', 'inward_gatepass_items.inward_gatepass_id')
                ->where('inward_gatepass_items.product_id', $product->id);
            if ($startDate && $endDate) {
                $inwardQuery->whereBetween('inward_gatepasses.gatepass_date', [$startDate, $endDate]);
            } elseif ($startDate) {
                $inwardQuery->whereDate('inward_gatepasses.gatepass_date', '>=', $startDate);
            } elseif ($endDate) {
                $inwardQuery->whereDate('inward_gatepasses.gatepass_date', '<=', $endDate);
            }
            $inwardData = $inwardQuery
                ->select(DB::raw('COALESCE(SUM(inward_gatepass_items.qty),0) as total_inward_qty'))
                ->first();

            // 🔹 Sales
            $sold = 0.0;
            $saleAmount = 0.0;
            $salesQuery = DB::table('sales')
                ->select('product', 'qty', 'per_total')
                ->whereNotNull('product');
            if ($startDateTime && $endDateTime) {
                $salesQuery->whereBetween('created_at', [$startDateTime, $endDateTime]);
            } elseif ($startDateTime) {
                $salesQuery->where('created_at', '>=', $startDateTime);
            } elseif ($endDateTime) {
                $salesQuery->where('created_at', '<=', $endDateTime);
            }
            $sales = $salesQuery->get();

            foreach ($sales as $s) {
                $pIds = array_map('trim', explode(',', $s->product));
                $qtys  = array_map('trim', explode(',', $s->qty));
                $totals = array_map('trim', explode(',', $s->per_total));

                foreach ($pIds as $idx => $pid) {
                    if ($pid == $product->id && isset($qtys[$idx])) {
                        $sold += floatval($qtys[$idx]);
                        $saleAmount += isset($totals[$idx]) ? floatval($totals[$idx]) : 0;
                    }
                }
            }

            // 🔹 Group Product Production (Stock Added)
            $producedQuery = DB::table('group_products')
                ->where('product_id', $product->id);
            if ($startDateTime && $endDateTime) {
                $producedQuery->whereBetween('created_at', [$startDateTime, $endDateTime]);
            } elseif ($startDateTime) {
                $producedQuery->where('created_at', '>=', $startDateTime);
            } elseif ($endDateTime) {
                $producedQuery->where('created_at', '<=', $endDateTime);
            }
            $producedData = $producedQuery
                ->select(DB::raw('COALESCE(SUM(quantity_produced),0) as total_produced'))
                ->first();
            $producedQty = (float) $producedData->total_produced;

            // 🔹 Used as Component in Group Product (Stock Deducted)
            $usedQuery = DB::table('group_product_components')
                ->where('product_id', $product->id);
            if ($startDateTime && $endDateTime) {
                $usedQuery->whereBetween('created_at', [$startDateTime, $endDateTime]);
            } elseif ($startDateTime) {
                $usedQuery->where('created_at', '>=', $startDateTime);
            } elseif ($endDateTime) {
                $usedQuery->where('created_at', '<=', $endDateTime);
            }
            $usedData = $usedQuery
                ->select(DB::raw('COALESCE(SUM(quantity_used),0) as total_used'))
                ->first();
            $usedQty = (float) $usedData->total_used;

            // 🔹 Purchase Returns
            $purchaseReturnQuery = DB::table('purchase_return_items')
                ->join('purchase_returns', 'purchase_returns.id', '=', 'purchase_return_items.purchase_return_id')
                ->where('purchase_return_items.product_id', $product->id);
            if ($startDateTime && $endDateTime) {
                $purchaseReturnQuery->whereBetween('purchase_returns.created_at', [$startDateTime, $endDateTime]);
            } elseif ($startDateTime) {
                $purchaseReturnQuery->where('purchase_returns.created_at', '>=', $startDateTime);
            } elseif ($endDateTime) {
                $purchaseReturnQuery->where('purchase_returns.created_at', '<=', $endDateTime);
            }
            $purchaseReturnData = $purchaseReturnQuery
                ->select(
                    DB::raw('COALESCE(SUM(purchase_return_items.qty),0) as total_return_qty'),
                    DB::raw('COALESCE(SUM(purchase_return_items.line_total),0) as total_return_amount')
                )
                ->first();

            // 🔹 Sale Returns
            $saleReturnQuery = DB::table('sales_returns')
                ->select('product', 'qty', 'per_total');
            if ($startDateTime && $endDateTime) {
                $saleReturnQuery->whereBetween('created_at', [$startDateTime, $endDateTime]);
            } elseif ($startDateTime) {
                $saleReturnQuery->where('created_at', '>=', $startDateTime);
            } elseif ($endDateTime) {
                $saleReturnQuery->where('created_at', '<=', $endDateTime);
            }
            $saleReturnData = $saleReturnQuery->get();

            $saleReturnQty = 0;
            $saleReturnAmount = 0;

            foreach ($saleReturnData as $sr) {
                $names = array_map('trim', explode(',', $sr->product));
                $qtys  = array_map('trim', explode(',', $sr->qty));
                $totals = array_map('trim', explode(',', $sr->per_total));

                foreach ($names as $idx => $name) {
                    if ($name === $product->item_name && isset($qtys[$idx])) {
                        $saleReturnQty += floatval($qtys[$idx]);
                        $saleReturnAmount += isset($totals[$idx]) ? floatval($totals[$idx]) : 0;
                    }
                }
            }

            // 🔹 Calculate balance from TRANSACTIONS in date range (correct logic)
            $balance = 
                ($product->initial_stock ?? 0)
                + ($inwardData->total_inward_qty ?? 0)
                + ($purchaseData->total_qty ?? 0)
                + $producedQty
                - ($purchaseReturnData->total_return_qty ?? 0)
                - ($sold ?? 0)
                - $usedQty
                + ($saleReturnQty ?? 0);

            // 🔹 Calculate stock value using calculated balance
            $stockValue = $balance * $avgUnitPrice;
            $grandTotalValue += $stockValue;

            // Check if this is a group product
            $isGroupProduct = DB::table('group_products')
                ->where('product_id', $product->id)
                ->exists();

            $rows[] = [
                'id' => $product->id,
                'date' => date('Y-m-d', strtotime($product->created_at)),
                'item_code' => $product->item_code ?: ('ITEM-' . str_pad($product->id, 4, '0', STR_PAD_LEFT)),
                'item_name' => $product->item_name,
                'is_group_product' => $isGroupProduct,
                'initial_stock' => (float) ($product->initial_stock ?? 0),
                'inward_qty' => (float) ($inwardData->total_inward_qty ?? 0),
                'purchased' => (float) $purchaseData->total_qty,
                'purchase_return' => (float) $purchaseReturnData->total_return_qty,
                'sold' => (float) $sold,
                'sale_return' => (float) $saleReturnQty,
                'group_produced' => $producedQty,
                'group_used' => $usedQty,
                'purchase_price' => (float) ($balance * $avgUnitPrice),
                'balance' => $balance,  // 🔥 Now shows ACTUAL current stock
            ];
        }

        return response()->json([
            'data' => $rows,
            'grand_total' => $grandTotalValue,
            'pagination' => [
                'current_page' => $products->currentPage(),
                'last_page'    => $products->lastPage(),
                'per_page'     => $products->perPage(),
                'total'        => $products->total(),
            ]
        ]);
    }

    // =====================================================================
    // 📊 FINANCIAL SUMMARY DASHBOARD
    // =====================================================================

    public function financialSummary()
    {
        return view('admin_panel.reporting.financial_summary');
    }

    public function fetchFinancialSummary()
    {
        // ── 1. Customer Dues (single source of truth matching Party Balance Sheet) ──
        $customerDues = DB::table('customers')->pluck('id')->sum(function ($customerId) {
            return $this->calculateCustomerBalance($customerId);
        });

        // ── 2. Vendor Dues (single source of truth matching Party Balance Sheet) ────
        $vendorDues = DB::table('vendors')->pluck('id')->sum(function ($vendorId) {
            return $this->calculateVendorBalance($vendorId);
        });

        // ── 3. Cash/Bank Balances from Chart of Accounts ─────────────────
        // Account opening_balance is kept up-to-date by SimpleFinanceController
        $accounts = DB::table('accounts')
            ->join('account_heads', 'accounts.head_id', '=', 'account_heads.id')
            ->select(
                'accounts.id',
                'accounts.title',
                'accounts.opening_balance',
                'account_heads.name as head_name'
            )
            ->where('accounts.status', 1)
            ->get();

        $accountBalances = [];
        $totalAccountBalance = 0;

        foreach ($accounts as $acc) {
            $balance = (float)($acc->opening_balance ?? 0);
            $accountBalances[] = [
                'id'      => $acc->id,
                'title'   => $acc->title,
                'head'    => $acc->head_name,
                'balance' => round($balance, 2),
            ];
            $totalAccountBalance += $balance;
        }


        // ── 4. Stock Value ────────────────────────────────────────────────
        $products = DB::table('products')->get(['id', 'initial_stock', 'wholesale_price']);
        $totalStockValue = 0;

        foreach ($products as $prod) {
            $purchData = DB::table('purchase_items')
                ->where('product_id', $prod->id)
                ->selectRaw('COALESCE(SUM(qty),0) as tq, COALESCE(SUM(line_total),0) as ta')
                ->first();

            $inwardQty = DB::table('inward_gatepass_items')
                ->where('product_id', $prod->id)
                ->sum('qty');

            $soldQty = 0;
            $salesRows = DB::table('sales')->select('product', 'qty')->whereNotNull('product')->get();
            foreach ($salesRows as $s) {
                $pIds = array_map('trim', explode(',', $s->product));
                $qtys = array_map('trim', explode(',', $s->qty));
                foreach ($pIds as $idx => $pid) {
                    if ($pid == $prod->id) $soldQty += (float)($qtys[$idx] ?? 0);
                }
            }

            $saleReturnQty = 0;
            $srRows = DB::table('sales_returns')->select('product', 'qty')->get();
            foreach ($srRows as $sr) {
                $names = array_map('trim', explode(',', $sr->product));
                $qtys  = array_map('trim', explode(',', $sr->qty));
                $prodRow = DB::table('products')->where('id', $prod->id)->value('item_name');
                foreach ($names as $idx => $n) {
                    if ($n === $prodRow) $saleReturnQty += (float)($qtys[$idx] ?? 0);
                }
            }

            $purchReturnQty = DB::table('purchase_return_items')
                ->join('purchase_returns', 'purchase_returns.id', '=', 'purchase_return_items.purchase_return_id')
                ->where('purchase_return_items.product_id', $prod->id)
                ->sum('purchase_return_items.qty');

            $producedQty = DB::table('group_products')->where('product_id', $prod->id)->sum('quantity_produced');
            $usedQty     = DB::table('group_product_components')->where('product_id', $prod->id)->sum('quantity_used');

            $balance = (float)($prod->initial_stock ?? 0)
                + (float)($purchData->tq ?? 0)
                + (float)$inwardQty
                + (float)$producedQty
                - (float)$purchReturnQty
                - (float)$soldQty
                - (float)$usedQty
                + (float)$saleReturnQty;

            $avgPrice = ($purchData->tq > 0)
                ? ($purchData->ta / $purchData->tq)
                : (float)($prod->wholesale_price ?? 0);

            $totalStockValue += $balance * $avgPrice;
        }

        // ── 5. Monthly Sales & Expenses (last 6 months) ──────────────────
        $monthlySales = DB::table('sales')
            ->selectRaw("DATE_FORMAT(created_at, '%Y-%m') as month, SUM(total_net) as total")
            ->where('created_at', '>=', now()->subMonths(6))
            ->groupBy('month')
            ->orderBy('month')
            ->get();

        $monthlyPurchases = DB::table('purchases')
            ->selectRaw("DATE_FORMAT(purchase_date, '%Y-%m') as month, SUM(net_amount) as total")
            ->where('purchase_date', '>=', now()->subMonths(6)->format('Y-m-d'))
            ->groupBy('month')
            ->orderBy('month')
            ->get();

        $monthlyExpenses = DB::table('expense_vouchers')
            ->selectRaw("DATE_FORMAT(entry_date, '%Y-%m') as month, SUM(total_amount) as total")
            ->where('entry_date', '>=', now()->subMonths(6)->toDateString())
            ->groupBy('month')
            ->orderBy('month')
            ->get();

        $totalExpenses = DB::table('expense_vouchers')->sum('total_amount');

        return response()->json([
            'customer_dues'       => round($customerDues, 2),
            'vendor_dues'         => round($vendorDues, 2),
            'total_account_balance' => round($totalAccountBalance, 2),
            'total_stock_value'   => round($totalStockValue, 2),
            'total_expenses'      => round($totalExpenses, 2),
            'account_balances'    => $accountBalances,
            'monthly_sales'       => $monthlySales,
            'monthly_purchases'   => $monthlyPurchases,
            'monthly_expenses'    => $monthlyExpenses,
        ]);
    }


    public function purchase_report()
    {
        return view('admin_panel.reporting.purchase_report');
    }


    public function fetchPurchaseReport(Request $request)
    {
        $startDate = $request->start_date;
        $endDate   = $request->end_date;

        /* ================= NORMAL PURCHASE ================= */
        $purchaseQuery = DB::table('purchases')
            ->leftJoin('purchase_items', 'purchases.id', '=', 'purchase_items.purchase_id')
            ->leftJoin('products', 'purchase_items.product_id', '=', 'products.id')
            ->leftJoin('vendors', 'purchases.vendor_id', '=', 'vendors.id')
            ->select(
                DB::raw("'purchase' as source_type"),
                'purchases.purchase_date as purchase_date',
                'purchases.invoice_no',
                'vendors.name as vendor_name',
                'products.item_code',
                'products.item_name',
                'purchase_items.qty',
                'purchase_items.unit',
                'purchase_items.price',
                'purchase_items.item_discount',
                'purchase_items.line_total',
                'purchases.subtotal',
                'purchases.discount',
                'purchases.extra_cost',
                'purchases.net_amount',
                'purchases.paid_amount',
                'purchases.due_amount'
            );

        if ($startDate && $endDate) {
            $purchaseQuery->whereBetween('purchases.purchase_date', [$startDate, $endDate]);
        }

        /* ================= INWARD AS PURCHASE ================= */
        $inwardQuery = DB::table('inward_gatepasses')
            ->leftJoin('inward_gatepass_items', 'inward_gatepasses.id', '=', 'inward_gatepass_items.inward_gatepass_id')
            ->leftJoin('products', 'inward_gatepass_items.product_id', '=', 'products.id')
            ->leftJoin('vendors', 'inward_gatepasses.vendor_id', '=', 'vendors.id')
            ->where('inward_gatepasses.status', 'linked')
            ->where('inward_gatepasses.bill_status', 'billed')
            ->select(
                DB::raw("'inward' as source_type"),
                'inward_gatepasses.gatepass_date as purchase_date',
                'inward_gatepasses.invoice_no',
                'vendors.name as vendor_name',
                'products.item_code',
                'products.item_name',
                'inward_gatepass_items.qty',
                DB::raw('products.unit_id as unit'),   // ✅ FIX
                'products.wholesale_price as price',
                'inward_gatepass_items.discount_value as item_discount',
                DB::raw('(products.wholesale_price * inward_gatepass_items.qty) as line_total'),
                'inward_gatepasses.subtotal',
                'inward_gatepasses.discount',
                'inward_gatepasses.extra_cost',
                'inward_gatepasses.net_amount',
                'inward_gatepasses.paid_amount',
                'inward_gatepasses.due_amount'
            );


        if ($startDate && $endDate) {
            $inwardQuery->whereBetween('inward_gatepasses.gatepass_date', [$startDate, $endDate]);
        }

        /* ================= PURCHASE RETURNS ================= */
        $returnQuery = DB::table('purchase_returns')
            ->leftJoin('purchase_return_items', 'purchase_returns.id', '=', 'purchase_return_items.purchase_return_id')
            ->leftJoin('products', 'purchase_return_items.product_id', '=', 'products.id')
            ->leftJoin('vendors', 'purchase_returns.vendor_id', '=', 'vendors.id')
            ->select(
                DB::raw("'return' as source_type"),
                'purchase_returns.return_date as purchase_date',
                'purchase_returns.return_invoice as invoice_no',
                'vendors.name as vendor_name',
                'products.item_code',
                'products.item_name',
                'purchase_return_items.qty',
                DB::raw('COALESCE(purchase_return_items.unit, products.unit_id) as unit'),
                'purchase_return_items.price',
                'purchase_return_items.item_discount',
                'purchase_return_items.line_total',
                'purchase_returns.bill_amount as subtotal',
                'purchase_returns.extra_discount as discount',
                DB::raw('0 as extra_cost'),
                'purchase_returns.net_amount',
                'purchase_returns.paid as paid_amount',
                DB::raw('0 as due_amount')
            );

        if ($startDate && $endDate) {
            $returnQuery->whereBetween('purchase_returns.return_date', [$startDate, $endDate]);
        }

        /* ================= UNION ================= */
        $data = $purchaseQuery
            ->unionAll($inwardQuery)
            ->unionAll($returnQuery)
            ->orderBy('purchase_date', 'desc')
            ->get();
        return response()->json([
            'data' => $data
        ]);
    }



    public function sale_report()
    {
        return view('admin_panel.reporting.sale_report');
    }

    public function fetchsaleReport(Request $request)
    {
        if ($request->ajax()) {
            $start = $request->start_date;
            $end = $request->end_date;

            $query = DB::table('sales')
                ->leftJoin('customers', 'sales.customer', '=', 'customers.id')
                ->select(
                    'sales.id',
                    'sales.reference',
                    'sales.product',
                    'sales.product_code',
                    'sales.brand',
                    'sales.unit',
                    'sales.per_price',
                    'sales.per_discount',
                    'sales.qty',
                    'sales.per_total',
                    'sales.total_net',
                    'sales.created_at',
                    'customers.customer_name'
                );

            if ($start && $end) {
                $query->whereBetween(DB::raw('DATE(sales.created_at)'), [$start, $end]);
            }

            $sales = $query->orderBy('sales.created_at', 'asc')->get();

            foreach ($sales as $sale) {
                // --- Fetch Product Names using IDs ---
                if (!empty($sale->product)) {
                    $productIds = explode(',', $sale->product);
                    $products = DB::table('products')
                        ->whereIn('id', $productIds)
                        ->pluck('item_name')
                        ->toArray();
                    $sale->product_names = implode(', ', $products);
                } else {
                    $sale->product_names = '-';
                }

                // --- Merge Sale Returns ---
                $returns = DB::table('sales_returns')
                    ->where('sale_id', $sale->id)
                    ->get();
                $sale->returns = $returns;
            }


            return response()->json($sales);
        }

        return view('admin_panel.reporting.sale_report');
    }



    public function sale_report_category()
    {
        $categories = Category::select('id', 'name')->get();
        return view('admin_panel.reporting.sale_report_category', compact('categories'));
    }

    public function fetchsalecategoryReport(Request $request)
    {
        if ($request->ajax()) {

            $start      = $request->start_date;
            $end        = $request->end_date;
            $categoryId = $request->category_id;

            // ================== BASE SALES QUERY ==================
            $sales = DB::table('sales')
                ->leftJoin('customers', 'sales.customer', '=', 'customers.id')
                ->select(
                    'sales.id',
                    'sales.reference',
                    'sales.product',
                    'sales.product_code',
                    'sales.brand',
                    'sales.unit',
                    'sales.per_price',
                    'sales.per_discount',
                    'sales.qty',
                    'sales.per_total',
                    'sales.total_net',
                    'sales.created_at',
                    'customers.customer_name'
                )
                ->when($start && $end, function ($q) use ($start, $end) {
                    $q->whereBetween(DB::raw('DATE(sales.created_at)'), [$start, $end]);
                })
                ->orderBy('sales.created_at', 'asc')
                ->get();

            $finalSales = [];

            // ================== LOOP SALES ==================
            foreach ($sales as $sale) {

                if (empty($sale->product)) {
                    continue;
                }

                // Convert CSV → Arrays
                $productIds = explode(',', $sale->product);
                $qtyArr     = explode(',', $sale->qty);
                $priceArr   = explode(',', $sale->per_price);
                $totalArr   = explode(',', $sale->per_total);

                // ================== PRODUCTS QUERY ==================
                $products = DB::table('products')
                    ->leftJoin('categories', 'products.category_id', '=', 'categories.id')
                    ->whereIn('products.id', $productIds)
                    ->when($categoryId, function ($q) use ($categoryId) {
                        $q->where('products.category_id', $categoryId);
                    })
                    ->select(
                        'products.id',
                        'products.item_name',
                        'categories.name as category_name'
                    )
                    ->get();

                // Skip if no product matched category
                if ($products->isEmpty()) {
                    continue;
                }

                // ================== MATCH VALUES ==================
                $matchedQty   = [];
                $matchedPrice = [];
                $matchedTotal = [];

                foreach ($products as $product) {
                    $index = array_search($product->id, $productIds);

                    if ($index !== false) {
                        $matchedQty[]   = (float) ($qtyArr[$index] ?? 0);
                        $matchedPrice[] = (float) ($priceArr[$index] ?? 0);
                        $matchedTotal[] = (float) ($totalArr[$index] ?? 0);
                    }
                }

                // ================== ASSIGN FILTERED DATA ==================
                $sale->product_names  = $products->pluck('item_name')->implode(', ');
                $sale->categories     = $products->pluck('category_name')->implode(', ');

                $sale->filtered_qty   = implode(', ', $matchedQty);
                $sale->filtered_price = implode(', ', $matchedPrice);
                $sale->filtered_total = implode(', ', $matchedTotal);

                // IMPORTANT: make sure number is numeric
                $sale->filtered_net   = array_sum($matchedTotal);

                // ================== SALE RETURNS ==================
                $sale->returns = DB::table('sales_returns')
                    ->where('sale_id', $sale->id)
                    ->get();

                $finalSales[] = $sale;
            }

            return response()->json($finalSales);
        }

        return view('admin_panel.reporting.sale_report_category');
    }

    public function customer_ledger_report()
    {
        $customers = DB::table('customers')
            ->where(function ($q) {
                $q->where('customer_type', '!=', 'Dual Party')
                  ->orWhereNull('customer_type');
            })
            ->whereNotIn('customer_id', function ($q) {
                $q->select('customer_id')->from('customers')->where('customer_id', 'LIKE', 'VC-%');
            })
            ->select('id', 'customer_name', 'customer_id', 'mobile')
            ->orderBy('customer_name', 'asc')
            ->get();

        return view('admin_panel.reporting.customer_ledger_report', compact('customers'));
    }

    public function dual_party_ledger_report()
    {
        $dualParties = DB::table('customers')
            ->where('customer_type', 'Dual Party')
            ->orWhere('customer_id', 'LIKE', 'VC-%')
            ->select('id', 'customer_name', 'customer_id', 'mobile')
            ->orderBy('customer_name', 'asc')
            ->get();

        return view('admin_panel.reporting.dual_party_ledger_report', compact('dualParties'));
    }

    public function fetch_dual_party_ledger(Request $request)
    {
        $customerId = $request->customer_id;
        $startDate = $request->start_date;
        $start = $startDate . ' 00:00:00';
        $end = $request->end_date . ' 23:59:59';
        
        $customer = \App\Models\Customer::find($customerId);
        if (!$customer) return response()->json(['error' => 'Customer not found'], 404);

        $vendor = \App\Models\Vendor::where('name', $customer->customer_name)->first();

        // Standardize Base Opening Balance (Dr is positive, Cr is negative)
        $baseOpening = ($customer->opening_balance ?? 0) - ($vendor ? ($vendor->opening_balance ?? 0) : 0);

        // Calculate net balance from all transactions strictly before start_date
        $priorBalance = $this->calculateDualPartyPriorBalance($customer, $vendor, $startDate, $start);
        $opening = $baseOpening + $priorBalance;

        // Fetch CUSTOMER side transactions
        $sales = DB::table('sales')
            ->where('customer', $customer->id)
            ->whereBetween('created_at', [$start, $end])
            ->get()
            ->map(function ($s) {
                return [
                    'date' => $s->created_at,
                    'invoice' => 'INV-' . $s->id,
                    'reference' => 'Sale to Party' . (($s->cash + $s->card > 0) ? ' (Paid: '.$s->cash.')' : ''),
                    'description' => 'Sale',
                    'debit' => $s->total_net,
                    'credit' => (float) ($s->cash + $s->card),
                ];
            });

        $customerPayments = DB::table('customer_payments')
            ->where('customer_id', $customer->id)
            ->whereBetween('payment_date', [$start, $end])
            ->get()
            ->map(function ($p) {
                $isPlus = $p->adjustment_type === 'plus'; // Plus = Debit
                return [
                    'date' => $p->payment_date . ' 23:59:59',
                    'invoice' => '-',
                    'reference' => '-',
                    'description' => 'Cust Rec/Adj: ' . ($p->note ?? ''),
                    'debit' => $isPlus ? (float) $p->amount : 0,
                    'credit' => $isPlus ? 0 : (float) $p->amount,
                ];
            });

        $saleReturns = DB::table('sales_returns')
            ->where('customer', $customer->id)
            ->whereBetween('created_at', [$start, $end])
            ->get()
            ->map(function ($r) {
                $refundPaid = (float) ($r->cash ?? 0) + (float) ($r->card ?? 0);
                return [
                    'date' => $r->created_at,
                    'invoice' => 'RET-' . $r->id,
                    'reference' => '-',
                    'description' => 'Sale Return (Ref: ' . $r->sale_id . ')' . ($refundPaid > 0 ? ' (Refund Paid: Rs.' . $refundPaid . ')' : ''),
                    'debit' => $refundPaid,
                    'credit' => (float) $r->total_net,
                ];
            });

        // Fetch VENDOR side transactions
        $purchases = collect([]);
        $purchaseReturns = collect([]);
        $vendorPayments = collect([]);

        if ($vendor) {
            $purchases = \Illuminate\Support\Facades\DB::table('purchases')
                ->where('vendor_id', $vendor->id)
                ->whereBetween('purchase_date', [$start, $end])
                ->get()
                ->map(function ($p) {
                    return [
                        'date' => $p->purchase_date . ' 23:59:59',
                        'invoice' => $p->invoice_no,
                        'reference' => '-',
                        'description' => 'Purchase from Party',
                        'debit' => 0,
                        'credit' => $p->net_amount, // Liability increases
                    ];
                });

            $purchaseReturns = \Illuminate\Support\Facades\DB::table('purchase_returns')
                ->where('vendor_id', $vendor->id)
                ->whereBetween('return_date', [$start, $end])
                ->get()
                ->map(function ($r) {
                    return [
                        'date' => $r->return_date . ' 23:59:59',
                        'invoice' => $r->return_invoice,
                        'reference' => '-',
                        'description' => 'Purchase Return',
                        'debit' => $r->net_amount, // Reduces liability
                        'credit' => 0,
                    ];
                });

            $vendorPayments = \Illuminate\Support\Facades\DB::table('vendor_payments')
                ->where('vendor_id', $vendor->id)
                ->whereBetween('payment_date', [$start, $end])
                ->get()
                ->map(function ($v) {
                    return [
                        'date' => $v->payment_date . ' 23:59:59',
                        'invoice' => '-',
                        'reference' => '-',
                        'description' => 'Vendor Pmt/Adj: ' . ($v->note ?? ''),
                        'debit' => $v->amount, // We paid them, reduces liability
                        'credit' => 0,
                    ];
                });
        }

        $tvs = DB::table('transfer_vouchers')
            ->where(function($q) use ($customer, $vendor) {
                $q->where('source_party_type', 'customer')->where('source_party_id', $customer->id)
                  ->orWhere('destination_party_type', 'customer')->where('destination_party_id', $customer->id)
                  ->orWhere('customer_id', $customer->id);
                if ($vendor) {
                    $q->orWhere('source_party_type', 'vendor')->where('source_party_id', $vendor->id)
                      ->orWhere('destination_party_type', 'vendor')->where('destination_party_id', $vendor->id)
                      ->orWhere('vendor_id', $vendor->id);
                }
            })
            ->whereBetween('transfer_date', [$start, $end])
            ->get()
            ->flatMap(function ($tv) use ($customer, $vendor) {
                $impacts = [];
                
                // 1. Check if Customer side is affected
                if (($tv->source_party_type == 'customer' && $tv->source_party_id == $customer->id) || ($tv->customer_id == $customer->id && !$tv->source_party_type)) {
                    $impacts[] = [
                        'date' => $tv->transfer_date . ' 23:59:59',
                        'invoice' => $tv->tvid ?? '-',
                        'reference' => '-',
                        'description' => 'Transfer Voucher (Source): ' . ($tv->remarks ?? 'Balance Transferred'),
                        'debit' => 0,
                        'credit' => (float) $tv->amount,
                    ];
                } elseif ($tv->destination_party_type == 'customer' && $tv->destination_party_id == $customer->id) {
                    $impacts[] = [
                        'date' => $tv->transfer_date . ' 23:59:59',
                        'invoice' => $tv->tvid ?? '-',
                        'reference' => '-',
                        'description' => 'Transfer Voucher (Dest): ' . ($tv->remarks ?? 'Balance Transferred'),
                        'debit' => (float) $tv->amount,
                        'credit' => 0,
                    ];
                }

                // 2. Check if Vendor side is affected
                if ($vendor) {
                    if ($tv->source_party_type == 'vendor' && $tv->source_party_id == $vendor->id) {
                        $impacts[] = [
                            'date' => $tv->transfer_date . ' 23:59:59',
                            'invoice' => $tv->tvid ?? '-',
                            'reference' => '-',
                            'description' => 'Transfer Voucher (Source): ' . ($tv->remarks ?? 'Balance Transferred'),
                            'debit' => (float) $tv->amount,
                            'credit' => 0,
                        ];
                    } elseif (($tv->destination_party_type == 'vendor' && $tv->destination_party_id == $vendor->id) || ($tv->vendor_id == $vendor->id && !$tv->destination_party_type)) {
                        $impacts[] = [
                            'date' => $tv->transfer_date . ' 23:59:59',
                            'invoice' => $tv->tvid ?? '-',
                            'reference' => '-',
                            'description' => 'Transfer Voucher (Dest): ' . ($tv->remarks ?? 'Balance Transferred'),
                            'debit' => 0,
                            'credit' => (float) $tv->amount,
                        ];
                    }
                }

                return $impacts;
            });

        $otherIncomes = DB::table('other_incomes')
            ->where(function($q) use ($customer, $vendor) {
                $q->where('party_type', 'customer')->where('customer_id', $customer->id);
                if ($vendor) {
                    $q->orWhere('party_type', 'vendor')->where('vendor_id', $vendor->id);
                }
            })
            ->whereBetween('date', [$start, $end])
            ->get()
            ->map(function ($inc) {
                return [
                    'date' => $inc->date . ' 23:59:59',
                    'invoice' => '-',
                    'reference' => '-',
                    'description' => 'Other Income (Deposit): ' . $inc->title . ' (' . ($inc->remarks ?? '') . ')',
                    'debit' => (float) $inc->amount,
                    'credit' => 0,
                ];
            });

        $transactions = $sales
            ->merge($customerPayments)
            ->merge($saleReturns)
            ->merge($purchases)
            ->merge($purchaseReturns)
            ->merge($vendorPayments)
            ->merge($tvs)
            ->merge($otherIncomes)
            ->sortBy('date') // Sort by Date
            ->values()
            ->all();

        // Calculate running balance
        $balance = $opening;
        foreach ($transactions as $key => $t) {
            $balance = $balance + $t['debit'] - $t['credit'];
            $transactions[$key]['balance'] = $balance;
        }

        return response()->json([
            'customer' => $customer,
            'opening_balance' => $opening,
            'transactions' => $transactions,
        ]);
    }

    /**
     * Calculate net dual-party balance from all transactions strictly before start_date.
     */
    private function calculateDualPartyPriorBalance($customer, $vendor, string $startDate, string $startDateTime): float
    {
        $net = 0.0;

        $net += (float) DB::table('sales')
            ->where('customer', $customer->id)
            ->where('created_at', '<', $startDateTime)
            ->selectRaw('COALESCE(SUM(total_net - (COALESCE(cash, 0) + COALESCE(card, 0))), 0) as net')
            ->value('net');

        $net += (float) DB::table('customer_payments')
            ->where('customer_id', $customer->id)
            ->where('payment_date', '<', $startDate)
            ->selectRaw("COALESCE(SUM(CASE WHEN adjustment_type = 'plus' THEN amount ELSE -amount END), 0) as net")
            ->value('net');

        $net += (float) DB::table('sales_returns')
            ->where('customer', $customer->id)
            ->where('created_at', '<', $startDateTime)
            ->selectRaw('COALESCE(SUM((COALESCE(cash, 0) + COALESCE(card, 0)) - total_net), 0) as net')
            ->value('net');

        if ($vendor) {
            $net -= (float) DB::table('purchases')
                ->where('vendor_id', $vendor->id)
                ->where('purchase_date', '<', $startDate)
                ->sum('net_amount');

            $net += (float) DB::table('purchase_returns')
                ->where('vendor_id', $vendor->id)
                ->where('return_date', '<', $startDate)
                ->sum('net_amount');

            $net += (float) DB::table('vendor_payments')
                ->where('vendor_id', $vendor->id)
                ->where('payment_date', '<', $startDate)
                ->sum('amount');
        }

        $priorTvs = DB::table('transfer_vouchers')
            ->where(function ($q) use ($customer, $vendor) {
                $q->where('source_party_type', 'customer')->where('source_party_id', $customer->id)
                    ->orWhere('destination_party_type', 'customer')->where('destination_party_id', $customer->id)
                    ->orWhere('customer_id', $customer->id);
                if ($vendor) {
                    $q->orWhere('source_party_type', 'vendor')->where('source_party_id', $vendor->id)
                        ->orWhere('destination_party_type', 'vendor')->where('destination_party_id', $vendor->id)
                        ->orWhere('vendor_id', $vendor->id);
                }
            })
            ->where('transfer_date', '<', $startDate)
            ->get();

        foreach ($priorTvs as $tv) {
            if (($tv->source_party_type == 'customer' && $tv->source_party_id == $customer->id) || ($tv->customer_id == $customer->id && !$tv->source_party_type)) {
                $net -= (float) $tv->amount;
            } elseif ($tv->destination_party_type == 'customer' && $tv->destination_party_id == $customer->id) {
                $net += (float) $tv->amount;
            }

            if ($vendor) {
                if ($tv->source_party_type == 'vendor' && $tv->source_party_id == $vendor->id) {
                    $net += (float) $tv->amount;
                } elseif (($tv->destination_party_type == 'vendor' && $tv->destination_party_id == $vendor->id) || ($tv->vendor_id == $vendor->id && !$tv->destination_party_type)) {
                    $net -= (float) $tv->amount;
                }
            }
        }

        $net += (float) DB::table('other_incomes')
            ->where(function ($q) use ($customer, $vendor) {
                $q->where('party_type', 'customer')->where('customer_id', $customer->id);
                if ($vendor) {
                    $q->orWhere('party_type', 'vendor')->where('vendor_id', $vendor->id);
                }
            })
            ->where('date', '<', $startDate)
            ->sum('amount');

        return $net;
    }

    public function fetch_customer_ledger(Request $request)
    {
        $customerId = $request->customer_id;
        $start = $request->start_date;
        $end = $request->end_date;
        $customer = DB::table('customers')->where('id', $customerId)->first();

        $baseOpening = (float) ($customer->opening_balance ?? 0);
        $opening = $baseOpening + $this->calculateCustomerPriorBalance($customerId, $start, $start . ' 00:00:00');

        // Sales = Debit
        $end = $end . ' 23:59:59';

        $sales = DB::table('sales')
            ->where('customer', $customerId)
            ->whereBetween('created_at', [$start, $end])
            ->get()
            ->map(function ($s) {
                return [
                    'date' => $s->created_at,
                    'sort_type' => 1, // 🔥 SALE FIRST
                    'invoice' => 'INV-' . $s->id,
                    'reference' => $s->reference,
                    'description' => 'To Sale A/c' . (($s->cash + $s->card > 0) ? ' (Payment Received: Rs.' . ($s->cash + $s->card) . ')' : ''),
                    'debit' => $s->total_net,
                    'credit' => (float) ($s->cash + $s->card),
                ];
            });
        $payments = DB::table('customer_payments')
            ->where('customer_id', $customerId)
            ->whereBetween('payment_date', [$start, $end])
            ->get()
            ->map(function ($p) {
                // 🔥 Check adjustment type: plus = debit (increases balance), minus = credit (decreases balance)
                $isPlus = $p->adjustment_type === 'plus';
                return [
                    'date' => $p->payment_date . ' 23:59:59',
                    'sort_type' => 2, // RECOVERY/ADJUSTMENT AFTER SALE
                    'invoice' => '-',
                    'reference' => '-',
                    'description' => ($isPlus ? '[+] Adjustment: ' : '[-] Payment: ') . ($p->note ?? ($isPlus ? 'Balance Increased' : 'Payment Received')),
                    'debit' => $isPlus ? (float) $p->amount : 0,
                    'credit' => $isPlus ? 0 : (float) $p->amount,
                ];
            });

        $returns = DB::table('sales_returns')
            ->where('customer', $customerId)
            ->whereBetween('created_at', [$start, $end])
            ->get()
            ->map(function ($r) {
                $refundPaid = (float) ($r->cash ?? 0) + (float) ($r->card ?? 0);
                return [
                    'date' => $r->created_at,
                    'sort_type' => 3, // 🔥 RETURNS AFTER PAYMENTS
                    'invoice' => 'RET-' . $r->id,
                    'reference' => $r->reference ?? '-',
                    'description' => 'Sale Return (Ref: ' . $r->sale_id . ')' . ($refundPaid > 0 ? ' (Refund Paid: Rs.' . $refundPaid . ')' : ''),
                    'debit' => $refundPaid,
                    'credit' => (float) $r->total_net,
                ];
            });

        $rvs = DB::table('receipts_vouchers')
            ->where('type', 'customer')
            ->where('party_id', $customerId)
            ->whereBetween('receipt_date', [$start, $end])
            ->get()
            ->map(function ($rv) {
                return [
                    'date' => $rv->receipt_date . ' 23:59:59',
                    'sort_type' => 2, // SAME AS RECOVERY
                    'invoice' => $rv->rvid ?? '-',
                    'reference' => '-',
                    'description' => 'Receipt Voucher: ' . ($rv->remarks ?? 'N/A'),
                    'debit' => 0,
                    'credit' => (float) $rv->total_amount,
                ];
            });

        $pvs = DB::table('payment_vouchers')
            ->where('type', 'customer')
            ->where('party_id', $customerId)
            ->whereBetween('receipt_date', [$start, $end])
            ->get()
            ->map(function ($pv) {
                return [
                    'date' => $pv->receipt_date . ' 23:59:59',
                    'sort_type' => 4, // AFTER RETURNS
                    'invoice' => $pv->pvid ?? '-',
                    'reference' => '-',
                    'description' => 'Payment Voucher: ' . ($pv->remarks ?? 'N/A'),
                    'debit' => (float) $pv->total_amount,
                    'credit' => 0,
                ];
            });

        $tvs = DB::table('transfer_vouchers')
            ->where(function($q) use ($customerId) {
                $q->where('source_party_type', 'customer')->where('source_party_id', $customerId)
                  ->orWhere('destination_party_type', 'customer')->where('destination_party_id', $customerId)
                  ->orWhere('customer_id', $customerId); // Fallback for old records
            })
            ->whereBetween('transfer_date', [$start, $end])
            ->get()
            ->map(function ($tv) use ($customerId) {
                $isSource = ($tv->source_party_type == 'customer' && $tv->source_party_id == $customerId) || ($tv->customer_id == $customerId && !$tv->source_party_type);
                
                return [
                    'date' => $tv->transfer_date . ' 23:59:59',
                    'sort_type' => 2,
                    'invoice' => $tv->tvid ?? '-',
                    'reference' => '-',
                    'description' => 'Transfer Voucher: ' . ($tv->remarks ?? 'Balance Transferred'),
                    'debit' => $isSource ? 0 : (float) $tv->amount, // Source = Credit (reduces), Destination = Debit (increases)
                    'credit' => $isSource ? (float) $tv->amount : 0,
                ];
            });

        $otherIncomes = DB::table('other_incomes')
            ->where('party_type', 'customer')
            ->where('customer_id', $customerId)
            ->whereBetween('date', [$start, $end])
            ->get()
            ->map(function ($inc) {
                return [
                    'date' => $inc->date . ' 23:59:59',
                    'sort_type' => 2,
                    'invoice' => '-',
                    'reference' => '-',
                    'description' => 'Other Income (Deposit): ' . $inc->title . ' (' . ($inc->remarks ?? '') . ')',
                    'debit' => (float) $inc->amount,
                    'credit' => 0,
                ];
            });

        $transactions = $sales
            ->merge($payments)
            ->merge($returns)
            ->merge($rvs)
            ->merge($pvs)
            ->merge($tvs)
            ->merge($otherIncomes)
            ->sort(function ($a, $b) {

                // 1️⃣ Date compare
                if (strtotime($a['date']) !== strtotime($b['date'])) {
                    return strtotime($a['date']) <=> strtotime($b['date']);
                }

                // 2️⃣ Same date → SALE FIRST
                return $a['sort_type'] <=> $b['sort_type'];
            })
            ->values()
            ->all();

        // Running balance calculation
        $balance = $opening;
        foreach ($transactions as $key => $t) {
            $balance = $balance + $t['debit'] - $t['credit'];
            $transactions[$key]['balance'] = $balance;
        }

        return response()->json([
            'customer' => $customer,
            'opening_balance' => $opening,
            'transactions' => $transactions,
        ]);
    }

    /**
     * Calculate net customer balance from all transactions strictly before start_date.
     */
    private function calculateCustomerPriorBalance($customerId, string $startDate, string $startDateTime): float
    {
        $net = 0.0;

        $net += (float) DB::table('sales')
            ->where('customer', $customerId)
            ->where('created_at', '<', $startDateTime)
            ->selectRaw('COALESCE(SUM(total_net - (COALESCE(cash, 0) + COALESCE(card, 0))), 0) as net')
            ->value('net');

        $net += (float) DB::table('customer_payments')
            ->where('customer_id', $customerId)
            ->where('payment_date', '<', $startDate)
            ->selectRaw("COALESCE(SUM(CASE WHEN adjustment_type = 'plus' THEN amount ELSE -amount END), 0) as net")
            ->value('net');

        $net += (float) DB::table('sales_returns')
            ->where('customer', $customerId)
            ->where('created_at', '<', $startDateTime)
            ->selectRaw('COALESCE(SUM((COALESCE(cash, 0) + COALESCE(card, 0)) - total_net), 0) as net')
            ->value('net');

        $net -= (float) DB::table('receipts_vouchers')
            ->where('type', 'customer')
            ->where('party_id', $customerId)
            ->where('receipt_date', '<', $startDate)
            ->sum('total_amount');

        $net += (float) DB::table('payment_vouchers')
            ->where('type', 'customer')
            ->where('party_id', $customerId)
            ->where('receipt_date', '<', $startDate)
            ->sum('total_amount');

        $priorTvs = DB::table('transfer_vouchers')
            ->where(function ($q) use ($customerId) {
                $q->where('source_party_type', 'customer')->where('source_party_id', $customerId)
                    ->orWhere('destination_party_type', 'customer')->where('destination_party_id', $customerId)
                    ->orWhere('customer_id', $customerId);
            })
            ->where('transfer_date', '<', $startDate)
            ->get();

        foreach ($priorTvs as $tv) {
            $isSource = ($tv->source_party_type == 'customer' && $tv->source_party_id == $customerId)
                || ($tv->customer_id == $customerId && !$tv->source_party_type);
            $net += $isSource ? -(float) $tv->amount : (float) $tv->amount;
        }

        $net += (float) DB::table('other_incomes')
            ->where('party_type', 'customer')
            ->where('customer_id', $customerId)
            ->where('date', '<', $startDate)
            ->sum('amount');

        return $net;
    }

    public function vendor_ledger_report()
    {
        $dualPartyNames = DB::table('customers')
            ->where('customer_type', 'Dual Party')
            ->orWhere('customer_id', 'LIKE', 'VC-%')
            ->pluck('customer_name');
            
        $vendors = DB::table('vendors')
            ->whereNotIn('name', $dualPartyNames)
            ->select('id', 'name', 'phone')
            ->orderBy('name', 'asc')
            ->get();

        return view('admin_panel.reporting.vendor_ledger_report', compact('vendors'));
    }

    public function fetch_vendor_ledger(Request $request)
    {
        $vendorId = $request->vendor_id;
        $start = $request->start_date;
        $end = $request->end_date . ' 23:59:59';

        $vendor = DB::table('vendors')->where('id', $vendorId)->first();
        $opening = $vendor->opening_balance ?? 0;
        // 🔹 1. Purchases → Debit (we owe vendor)
        $purchases = DB::table('purchases')
            ->where('vendor_id', $vendorId)
            ->whereBetween('purchase_date', [$start, $end])
            ->get()
            ->map(function ($p) {
                return [
                    'date' => $p->purchase_date,
                    'invoice' => $p->invoice_no,
                    'description' => 'Purchase Invoice',
                    'debit' => $p->net_amount,
                    'credit' => 0,
                ];
            });

        // 🔹 2. Purchase Returns → Credit (reduces vendor balance)
        $returns = DB::table('purchase_returns')
            ->where('vendor_id', $vendorId)
            ->whereBetween('return_date', [$start, $end])
            ->get()
            ->map(function ($r) {
                return [
                    'date' => $r->return_date,
                    'invoice' => $r->return_invoice,
                    'description' => 'Purchase Return',
                    'debit' => 0,
                    'credit' => $r->net_amount,
                ];
            });

        // 🔹 3. Vendor Payments → Credit (we paid vendor)
        $payments = DB::table('vendor_payments')
            ->where('vendor_id', $vendorId)
            ->whereBetween('payment_date', [$start, $end])
            ->get()
            ->map(function ($v) {
                // adjustment_type 'plus' means Payment In (Receipt from Vendor), 'minus' means Payment Out
                $isPlus = isset($v->adjustment_type) && $v->adjustment_type === 'plus';
                return [
                    'date' => $v->payment_date,
                    'invoice' => '-',
                    'description' => ($isPlus ? '[+] Receipt: ' : '[-] Payment: ') . ($v->note ?? ''),
                    'debit' => $isPlus ? $v->amount : 0,
                    'credit' => $isPlus ? 0 : $v->amount,
                ];
            });

        // 🔹 Merge all
        $transactions = $purchases->merge($returns)->merge($payments)->sortBy('date')->values()->all();

        // 🔹 Running Balance Calculation (Debit increases, Credit decreases)
        $baseOpening = (float) str_replace(',', '', $vendor->opening_balance ?? 0);
        $opening = $baseOpening + $this->calculateVendorPriorBalance($vendorId, $start);

        $tvs = DB::table('transfer_vouchers')
            ->where(function($q) use ($vendorId) {
                $q->where('source_party_type', 'vendor')->where('source_party_id', $vendorId)
                  ->orWhere('destination_party_type', 'vendor')->where('destination_party_id', $vendorId)
                  ->orWhere('vendor_id', $vendorId); // Fallback for old records
            })
            ->whereBetween('transfer_date', [$start, $end])
            ->get()
            ->map(function ($tv) use ($vendorId) {
                $isSource = ($tv->source_party_type == 'vendor' && $tv->source_party_id == $vendorId);
                // Note: old records (without source_party_type) where vendor_id matched were DESTINATION (Minus)
                if (!$tv->source_party_type && $tv->vendor_id == $vendorId) {
                    $isSource = false;
                }

                return [
                    'date' => $tv->transfer_date . ' 23:59:59',
                    'invoice' => $tv->tvid ?? '-',
                    'description' => 'Transfer Voucher: ' . ($tv->remarks ?? 'Balance Transferred'),
                    'debit' => $isSource ? (float) $tv->amount : 0, // Source = Debit (increases), Destination = Credit (decreases)
                    'credit' => $isSource ? 0 : (float) $tv->amount,
                ];
            });

        $otherIncomes = DB::table('other_incomes')
            ->where('party_type', 'vendor')
            ->where('vendor_id', $vendorId)
            ->whereBetween('date', [$start, $end])
            ->get()
            ->map(function ($inc) {
                return [
                    'date' => $inc->date . ' 23:59:59',
                    'invoice' => '-',
                    'description' => 'Other Income (Deposit): ' . $inc->title . ' (' . ($inc->remarks ?? '') . ')',
                    'debit' => 0,
                    'credit' => (float) $inc->amount,
                ];
            });

        $transactions = $purchases
            ->merge($returns)
            ->merge($payments)
            ->merge($tvs)
            ->merge($otherIncomes)
            ->sortBy('date')
            ->values()
            ->all();

        $balance = $opening;

        foreach ($transactions as $key => $t) {

            $debit  = (float) ($t['debit']  ?? 0);
            $credit = (float) ($t['credit'] ?? 0);

            $balance = $balance + $debit - $credit;

            $transactions[$key]['balance'] = round($balance, 2);
        }

        return response()->json([
            'vendor' => $vendor,
            'opening_balance' => $opening,
            'transactions' => $transactions,
        ]);
    }

    /**
     * Calculate net vendor balance from all transactions strictly before start_date.
     */
    private function calculateVendorPriorBalance($vendorId, string $startDate): float
    {
        $net = 0.0;

        $net += (float) DB::table('purchases')
            ->where('vendor_id', $vendorId)
            ->where('purchase_date', '<', $startDate)
            ->sum('net_amount');

        $net -= (float) DB::table('purchase_returns')
            ->where('vendor_id', $vendorId)
            ->where('return_date', '<', $startDate)
            ->sum('net_amount');

        $net += (float) DB::table('vendor_payments')
            ->where('vendor_id', $vendorId)
            ->where('payment_date', '<', $startDate)
            ->selectRaw("COALESCE(SUM(CASE WHEN adjustment_type = 'plus' THEN amount ELSE -amount END), 0) as net")
            ->value('net');

        $priorTvs = DB::table('transfer_vouchers')
            ->where(function ($q) use ($vendorId) {
                $q->where('source_party_type', 'vendor')->where('source_party_id', $vendorId)
                    ->orWhere('destination_party_type', 'vendor')->where('destination_party_id', $vendorId)
                    ->orWhere('vendor_id', $vendorId);
            })
            ->where('transfer_date', '<', $startDate)
            ->get();

        foreach ($priorTvs as $tv) {
            $isSource = ($tv->source_party_type == 'vendor' && $tv->source_party_id == $vendorId);
            if (!$tv->source_party_type && $tv->vendor_id == $vendorId) {
                $isSource = false;
            }
            $net += $isSource ? (float) $tv->amount : -(float) $tv->amount;
        }

        $net -= (float) DB::table('other_incomes')
            ->where('party_type', 'vendor')
            ->where('vendor_id', $vendorId)
            ->where('date', '<', $startDate)
            ->sum('amount');

        return $net;
    }

    public function party_balance_report()
    {
        $customers = DB::table('customers')->select('id', 'customer_name')->get();
        $vendors = DB::table('vendors')->select('id', 'name')->get();
        return view('admin_panel.reporting.party_balance_report', compact('customers', 'vendors'));
    }

    public function fetch_party_balances(Request $request)
    {
        $type = $request->type; // customer, vendor, dual, all
        $partyId = $request->party_id; // specific ID or 'all'

        $results = [];

        // 1. Fetch Customers
        if ($type == 'customer' || $type == 'all' || $type == 'dual') {
            $query = DB::table('customers');
            if ($type == 'dual') {
                $query->where('customer_type', 'Dual Party');
            }
            if ($partyId != 'all' && ($type == 'customer' || $type == 'dual')) {
                $query->where('id', $partyId);
            }
            
            $customers = $query->get();
            foreach ($customers as $c) {
                $balance = $this->calculateCustomerBalance($c->id);
                
                // If it's dual, also fetch vendor side
                $vendorSide = 0;
                if ($c->customer_type == 'Dual Party') {
                    $v = DB::table('vendors')->where('name', $c->customer_name)->first();
                    if ($v) {
                        $vendorSide = $this->calculateVendorBalance($v->id);
                    }
                }

                $netBalance = $balance - $vendorSide;
                $results[] = [
                    'name' => $c->customer_name,
                    'type' => $c->customer_type == 'Dual Party' ? 'Dual Party' : 'Customer',
                    'mobile' => $c->mobile,
                    'address' => $c->address,
                    'balance' => $netBalance, // For dual party, balance is net (Receivable - Payable)
                    'side' => $netBalance >= 0 ? 'Dr' : 'Cr',
                ];
            }
        }

        // 2. Fetch Vendors (only if type is vendor or all, and NOT already added as dual)
        if ($type == 'vendor' || $type == 'all') {
            $query = DB::table('vendors');
            
            // Exclude vendors who are already part of a Dual Party (to avoid double counting)
            $dualNames = DB::table('customers')->where('customer_type', 'Dual Party')->pluck('customer_name')->toArray();
            $query->whereNotIn('name', $dualNames);

            if ($partyId != 'all' && $type == 'vendor') {
                $query->where('id', $partyId);
            }

            $vendors = $query->get();
            foreach ($vendors as $v) {
                $balance = $this->calculateVendorBalance($v->id);
                // Convention: Dr (receivable) is positive, Cr (payable) is negative
                $netVendorBalance = -$balance;
                $results[] = [
                    'name' => $v->name,
                    'type' => 'Vendor',
                    'mobile' => $v->phone,
                    'address' => $v->address,
                    'balance' => $netVendorBalance,
                    'side' => $netVendorBalance >= 0 ? 'Dr' : 'Cr',
                ];
            }
        }

        $sortedResults = collect($results)->sortByDesc('balance')->values()->all();

        return response()->json([
            'results' => $sortedResults,
            'total' => collect($sortedResults)->sum('balance'),
        ]);
    }

    private function calculateCustomerBalance($customerId)
    {
        $customer = DB::table('customers')->where('id', $customerId)->first();
        if (!$customer) return 0;

        $opening = (float)($customer->opening_balance ?? 0);

        // Sales (Debit increases, net of immediate cash/card received)
        $sales = DB::table('sales')
            ->where('customer', $customerId)
            ->get(['total_net', 'cash', 'card'])
            ->sum(function ($s) {
                return (float) ($s->total_net ?? 0) - ((float) ($s->cash ?? 0) + (float) ($s->card ?? 0));
            });

        // Payments In / Credit Adjustments (Credit decreases)
        $paymentsMinus = DB::table('customer_payments')
            ->where('customer_id', $customerId)
            ->where(function ($q) {
                $q->where('adjustment_type', 'minus')->orWhereNull('adjustment_type');
            })
            ->sum('amount');

        // Payments Out / Debit Adjustments (Debit increases)
        $paymentsPlus = DB::table('customer_payments')
            ->where('customer_id', $customerId)
            ->where('adjustment_type', 'plus')
            ->sum('amount');

        // Returns (Credit decreases, net of refund paid back)
        $returns = DB::table('sales_returns')
            ->where('customer', $customerId)
            ->get(['total_net', 'cash', 'card'])
            ->sum(function ($r) {
                return (float) ($r->total_net ?? 0) - ((float) ($r->cash ?? 0) + (float) ($r->card ?? 0));
            });

        // Receipt Vouchers (Credit decreases)
        $receiptVouchers = DB::table('receipts_vouchers')
            ->where('type', 'customer')
            ->where('party_id', $customerId)
            ->sum('total_amount');

        // Payment Vouchers (Debit increases)
        $paymentVouchers = DB::table('payment_vouchers')
            ->where('type', 'customer')
            ->where('party_id', $customerId)
            ->sum('total_amount');

        // Other Income Deposits (Debit increases)
        $otherIncomes = DB::table('other_incomes')
            ->where('party_type', 'customer')
            ->where('customer_id', $customerId)
            ->sum('amount');

        // Transfer Vouchers
        $tvs = DB::table('transfer_vouchers')
            ->where(function($q) use ($customerId) {
                $q->where('source_party_type', 'customer')->where('source_party_id', $customerId)
                  ->orWhere('destination_party_type', 'customer')->where('destination_party_id', $customerId)
                  ->orWhere('customer_id', $customerId);
            })->get();

        $tvImpact = 0;
        foreach($tvs as $tv) {
            $isSource = ($tv->source_party_type == 'customer' && $tv->source_party_id == $customerId) || ($tv->customer_id == $customerId && !$tv->source_party_type);
            if ($isSource) {
                $tvImpact -= $tv->amount; // Credit
            } else {
                $tvImpact += $tv->amount; // Debit
            }
        }

        return $opening + $sales - $paymentsMinus + $paymentsPlus - $returns - $receiptVouchers + $paymentVouchers + $otherIncomes + $tvImpact;
    }

    private function calculateVendorBalance($vendorId)
    {
        $vendor = DB::table('vendors')->where('id', $vendorId)->first();
        if (!$vendor) return 0;

        $opening = (float)($vendor->opening_balance ?? 0);

        // Purchases (Debit increases)
        $purchases = DB::table('purchases')->where('vendor_id', $vendorId)->sum('net_amount');
        
        // Payments (Payment Out reduces balance, Payment In increases balance)
        $paymentsOut = DB::table('vendor_payments')
            ->where('vendor_id', $vendorId)
            ->where(function($q) {
                $q->where('adjustment_type', 'minus')->orWhereNull('adjustment_type');
            })
            ->sum('amount');
            
        $paymentsIn = DB::table('vendor_payments')
            ->where('vendor_id', $vendorId)
            ->where('adjustment_type', 'plus')
            ->sum('amount');
            
        $netPayments = $paymentsOut - $paymentsIn;
        
        // Returns (Credit decreases)
        $returns = DB::table('purchase_returns')->where('vendor_id', $vendorId)->sum('net_amount');

        // Transfer Vouchers
        $tvs = DB::table('transfer_vouchers')
            ->where(function($q) use ($vendorId) {
                $q->where('source_party_type', 'vendor')->where('source_party_id', $vendorId)
                  ->orWhere('destination_party_type', 'vendor')->where('destination_party_id', $vendorId)
                  ->orWhere('vendor_id', $vendorId);
            })->get();

        $tvImpact = 0;
        foreach($tvs as $tv) {
            $isSource = ($tv->source_party_type == 'vendor' && $tv->source_party_id == $vendorId);
            if (!$tv->source_party_type && $tv->vendor_id == $vendorId) $isSource = false;

            if ($isSource) {
                $tvImpact += $tv->amount; // Debit (Increase liability)
            } else {
                $tvImpact -= $tv->amount; // Credit (Decrease liability)
            }
        }

        $otherIncomes = (float) DB::table('other_incomes')
            ->where('party_type', 'vendor')
            ->where('vendor_id', $vendorId)
            ->sum('amount');

        return $opening + $purchases - $netPayments - $returns + $tvImpact - $otherIncomes;
    }

    public function cashbook()
    {
        $today = Carbon::today()->toDateString();

        /* ================= RECEIPTS ================= */

        $receipts = [];

        // Walk-in Sales
        $walkinSales = Sale::whereDate('created_at', $today)
            ->where('customer', 'Walk-in Customer')
            ->get();

        foreach ($walkinSales as $sale) {
            $receipts[] = [
                'title'  => 'Walk-in Sale',
                'ref'    => 'Invoice #' . $sale->invoice_no,
                'amount' => $sale->total_net,
            ];
        }

        // Customer Recoveries (Cash)
        $customerRecoveries = CustomerPayment::with('customer')
            ->whereDate('payment_date', $today)
            ->where('payment_method', 'Cash')
            ->get();

        foreach ($customerRecoveries as $pay) {
            $receipts[] = [
                'title'  => 'Customer Recovery',
                'ref'    => $pay->customer->name ?? '-',
                'amount' => $pay->amount,
            ];
        }

        $totalReceipts = collect($receipts)->sum('amount');

        /* ================= PAYMENTS ================= */

        $payments = [];

        // Vendor Payments
        $vendorPayments = VendorPayment::with('vendor')
            ->whereDate('payment_date', $today)
            ->where('payment_method', 'Cash')
            ->get();

        foreach ($vendorPayments as $pay) {
            $payments[] = [
                'title'  => 'Vendor Payment',
                'ref'    => $pay->vendor->name ?? '-',
                'amount' => $pay->amount,
            ];
        }

        // Expense Vouchers
        $expenseVouchers = ExpenseVoucher::whereDate('entry_date', $today)->get();

        foreach ($expenseVouchers as $exp) {
            $payments[] = [
                'title'  => 'Expense',
                'ref'    => $exp->expense_title ?? 'Voucher #' . $exp->id,
                'amount' => $exp->total_amount,
            ];
        }

        $totalPayments = collect($payments)->sum('amount');

        /* ================= BALANCE ================= */

        $openingBalance = 0;
        $closingBalance = $openingBalance + $totalReceipts - $totalPayments;

        // IMPORTANT for blade loop
        $maxRows = max(count($receipts), count($payments));

        return view('admin_panel.reporting.CashBook', compact(
            'receipts',
            'payments',
            'maxRows',
            'totalReceipts',
            'totalPayments',
            'openingBalance',
            'closingBalance'
        ));
    }
    
    public function simple_cash_book(Request $request)
    {
        $selectedDate = $request->get('date', now()->toDateString());

        // 1. OPENING BALANCE (Previous closed day)
        $previousDay = DB::table('day_closings')
            ->where('date', '<', $selectedDate)
            ->where('is_closed', true)
            ->orderBy('date', 'desc')
            ->first();

        // If no previous day exists, check if there's an unclosed current record
        if (!$previousDay) {
            $opening = DB::table('day_closings')->where('date', $selectedDate)->value('opening_balance') ?? 0;
        } else {
            $opening = $previousDay->closing_balance;
        }

        // 2. RECEIPTS (Cash In)
        // A. Sales Cash (Actual cash paid during sale, not total bill)
        $salesReceipts = DB::table('sales')
            ->whereDate('created_at', $selectedDate)
            ->get(['cash', 'invoice_no', 'customer'])
            ->map(function($s) {
                return [
                    'title' => 'Sale Cash Receive',
                    'ref' => 'INV-' . ($s->invoice_no ?? $s->id),
                    'party' => $s->customer,
                    'amount' => (float) str_replace(',', '', $s->cash ?: 0)
                ];
            });

        // B. Customer Payments (Cash account only: Recoveries = minus, Refunds/Gave Cash = plus)
        $rawCustomerPayments = DB::table('customer_payments')
            ->whereDate('payment_date', $selectedDate)
            ->where(function ($q) {
                $q->where('customer_payments.account_id', 1)
                  ->orWhereNull('customer_payments.account_id');
            })
            ->leftJoin('customers', 'customer_payments.customer_id', '=', 'customers.id')
            ->get(['customer_payments.*', 'customers.customer_name']);

        // 1. Recoveries (Cash In: minus)
        $customerRecoveries = $rawCustomerPayments->where('adjustment_type', 'minus')->map(function($p) {
            return [
                'title' => 'Customer Recovery (Cash In)',
                'ref' => $p->note ?? 'Receipt',
                'party' => $p->customer_name,
                'amount' => (float) $p->amount
            ];
        });

        // 2. Refunds/Gave Cash (Cash Out: plus)
        $customerPaymentsToCustomer = $rawCustomerPayments->where('adjustment_type', 'plus')->map(function($p) {
            return [
                'title' => 'Cash Paid to Customer',
                'ref' => $p->note ?? 'Payment',
                'party' => $p->customer_name,
                'amount' => (float) $p->amount
            ];
        });

        // C. Receipt Vouchers
        $receiptVouchers = DB::table('receipts_vouchers')
            ->whereDate('receipt_date', $selectedDate)
            ->get(['total_amount', 'rvid', 'remarks'])
            ->map(function($rv) {
                return [
                    'title' => 'Receipt Voucher',
                    'ref' => $rv->rvid,
                    'party' => $rv->remarks ?? '-',
                    'amount' => (float) $rv->total_amount
                ];
            });

        // D. Sales Returns (Cash Refunds)
        $salesReturns = DB::table('sales_returns')
            ->leftJoin('sales', 'sales_returns.sale_id', '=', 'sales.id')
            ->whereDate('sales_returns.created_at', $selectedDate)
            ->get(['sales_returns.cash', 'sales_returns.return_note', 'sales.customer', 'sales_returns.id'])
            ->map(function($sr) {
                return [
                    'title' => 'Sale Return (Cash)',
                    'ref' => 'RET-' . ($sr->id ?? ''),
                    'party' => $sr->customer ?? '-',
                    'amount' => (float) str_replace(',', '', $sr->cash ?: 0)  // Positive because it will be in Payments section
                ];
            })
            ->filter(function($item) {
                return $item['amount'] != 0;  // Only show if there's actual cash refund
            });

        // E. Vendor Receipts (Cash account only: Cash In = plus)
        $vendorReceipts = DB::table('vendor_payments')
            ->whereDate('payment_date', $selectedDate)
            ->where('adjustment_type', 'plus')
            ->where(function ($q) {
                $q->where('vendor_payments.account_id', 1)
                  ->orWhereNull('vendor_payments.account_id');
            })
            ->leftJoin('vendors', 'vendor_payments.vendor_id', '=', 'vendors.id')
            ->get(['vendor_payments.amount', 'vendor_payments.note', 'vendors.name'])
            ->map(function($vp) {
                return [
                    'title' => 'Vendor Receipt (Cash In)',
                    'ref' => $vp->note ?? 'Receipt',
                    'party' => $vp->name,
                    'amount' => (float) $vp->amount
                ];
            });

        // F. Account Transfers into Cash (Bank -> Cash: Cash In)
        $bankToCashTransfers = DB::table('account_transfers')
            ->whereDate('transfer_date', $selectedDate)
            ->where('to_account_id', 1)
            ->leftJoin('accounts', 'account_transfers.from_account_id', '=', 'accounts.id')
            ->get(['account_transfers.amount', 'account_transfers.atvid', 'account_transfers.remarks', 'accounts.title as from_account'])
            ->map(function($tr) {
                return [
                    'title' => 'Transfer From ' . ($tr->from_account ?? 'Bank') . ' (Cash In)',
                    'ref' => $tr->atvid ?? 'Transfer',
                    'party' => $tr->remarks ?? '-',
                    'amount' => (float) $tr->amount
                ];
            });

        $allReceipts = $salesReceipts->merge($customerRecoveries)->merge($receiptVouchers)->merge($vendorReceipts)->merge($bankToCashTransfers);
        $totalIn = $allReceipts->sum('amount');

        // 3. PAYMENTS (Cash Out)
        // A. Vendor Payments (Cash account only: Cash Out = minus or null)
        $vendorPayments = DB::table('vendor_payments')
            ->whereDate('payment_date', $selectedDate)
            ->where(function($q) {
                $q->where('adjustment_type', 'minus')->orWhereNull('adjustment_type');
            })
            ->where(function ($q) {
                $q->where('vendor_payments.account_id', 1)
                  ->orWhereNull('vendor_payments.account_id');
            })
            ->leftJoin('vendors', 'vendor_payments.vendor_id', '=', 'vendors.id')
            ->get(['vendor_payments.amount', 'vendor_payments.note', 'vendors.name'])
            ->map(function($vp) {
                return [
                    'title' => 'Vendor Payment (Cash Out)',
                    'ref' => $vp->note ?? 'Payment',
                    'party' => $vp->name,
                    'amount' => (float) $vp->amount
                ];
            });

        // B. Expense Vouchers
        $expenseVouchers = DB::table('expense_vouchers')
            ->whereDate('entry_date', $selectedDate)
            ->get(['total_amount', 'evid', 'remarks'])
            ->map(function($ev) {
                return [
                    'title' => 'Expense',
                    'ref' => $ev->evid,
                    'party' => $ev->remarks ?? '-',
                    'amount' => (float) $ev->total_amount
                ];
            });

        // C. Payment Vouchers
        $paymentVouchers = DB::table('payment_vouchers')
            ->whereDate('receipt_date', $selectedDate)
            ->get(['total_amount', 'pvid', 'remarks'])
            ->map(function($pv) {
                return [
                    'title' => 'Payment Voucher',
                    'ref' => $pv->pvid,
                    'party' => $pv->remarks ?? '-',
                    'amount' => (float) $pv->total_amount
                ];
            });

        // D. Account Transfers out of Cash (Cash -> Bank Deposit: Cash Out)
        $cashToBankTransfers = DB::table('account_transfers')
            ->whereDate('transfer_date', $selectedDate)
            ->where('from_account_id', 1)
            ->leftJoin('accounts', 'account_transfers.to_account_id', '=', 'accounts.id')
            ->get(['account_transfers.amount', 'account_transfers.atvid', 'account_transfers.remarks', 'accounts.title as to_account'])
            ->map(function($tr) {
                return [
                    'title' => 'Transfer To ' . ($tr->to_account ?? 'Bank') . ' (Cash Out)',
                    'ref' => $tr->atvid ?? 'Transfer',
                    'party' => $tr->remarks ?? '-',
                    'amount' => (float) $tr->amount
                ];
            });

        $allPayments = $vendorPayments->merge($expenseVouchers)->merge($paymentVouchers)->merge($customerPaymentsToCustomer)->merge($salesReturns)->merge($cashToBankTransfers);
        $totalOut = $allPayments->sum('amount');

        // 4. CLOSING
        $closing = $opening + $totalIn - $totalOut;

        // Check if day is already closed
        $closedRecord = DB::table('day_closings')
            ->where('date', $selectedDate)
            ->where('is_closed', true)
            ->first();
        $dayClosed = (bool) $closedRecord;
        $savedClosing = $closedRecord ? (float) $closedRecord->closing_balance : null;

        return view('admin_panel.reporting.simple_cash_book', compact(
            'selectedDate',
            'opening',
            'allReceipts',
            'allPayments',
            'totalIn',
            'totalOut',
            'closing',
            'dayClosed',
            'savedClosing'
        ));
    }

    public function close_day_cash(Request $request)
    {
        $date = $request->date;
        $totalIn = (float) $request->total_in;
        $totalOut = (float) $request->total_out;
        $opening = (float) $request->opening;
        $closing = $opening + $totalIn - $totalOut;

        DB::beginTransaction();
        try {
            DB::table('day_closings')->updateOrInsert(
                ['date' => $date],
                [
                    'opening_balance' => $opening,
                    'total_in' => $totalIn,
                    'total_out' => $totalOut,
                    'closing_balance' => $closing,
                    'is_closed' => true,
                    'closed_by' => auth()->id(),
                    'created_at' => now(),
                    'updated_at' => now()
                ]
            );

            // Auto-open next day with this closing balance
            $nextDay = \Carbon\Carbon::parse($date)->addDay()->toDateString();
            $existingNext = DB::table('day_closings')->where('date', $nextDay)->first();
            if ($existingNext && $existingNext->is_closed) {
                // Cascade update subsequent days if they were already closed
                $carryOpening = $closing;
                $subsequentDays = DB::table('day_closings')
                    ->where('date', '>', $date)
                    ->orderBy('date', 'asc')
                    ->get();
                foreach ($subsequentDays as $subDay) {
                    $newSubClosing = $subDay->is_closed
                        ? ($carryOpening + (float) $subDay->total_in - (float) $subDay->total_out)
                        : (float) $subDay->closing_balance;
                    DB::table('day_closings')->where('id', $subDay->id)->update([
                        'opening_balance' => $carryOpening,
                        'closing_balance' => $newSubClosing,
                        'updated_at' => now(),
                    ]);
                    if (!$subDay->is_closed) {
                        break;
                    }
                    $carryOpening = $newSubClosing;
                }
            } else {
                DB::table('day_closings')->updateOrInsert(
                    ['date' => $nextDay],
                    [
                        'opening_balance' => $closing,
                        'is_closed' => false,
                        'updated_at' => now()
                    ]
                );
            }

            DB::commit();
            return back()->with('success', 'Day Closed Successfully! Closing Balance: Rs. ' . number_format($closing, 2));
        } catch (\Exception $e) {
            DB::rollBack();
            return back()->with('error', 'Error closing day: ' . $e->getMessage());
        }
    }

    public function profit_loss_report(Request $request)
    {
        $startDate = $request->start_date;
        $endDate   = $request->end_date;
        $filter    = $request->filter;

        if ($filter == 'daily') {
            $startDate = Carbon::today()->toDateString();
            $endDate   = Carbon::today()->toDateString();
        } elseif ($filter == 'weekly') {
            $startDate = Carbon::now()->startOfWeek()->toDateString();
            $endDate   = Carbon::now()->endOfWeek()->toDateString();
        } elseif (!$startDate || !$endDate) {
            $startDate = Carbon::now()->startOfMonth()->toDateString();
            $endDate   = Carbon::now()->endOfMonth()->toDateString();
        }

        // --- SALES PROFIT ---
        $sales = Sale::whereBetween(DB::raw('DATE(created_at)'), [$startDate, $endDate])
            ->orderBy('created_at', 'asc')
            ->orderBy('id', 'asc')
            ->get();
        $totalSalesProfit = 0;
        $totalSalesAmount = 0;
        $totalExtraDiscount = 0;
        $totalLabourCharges = 0;
        $productWiseProfit = [];

        foreach ($sales as $sale) {
            $totalSalesAmount += (float)$sale->total_bill_amount;
            $totalExtraDiscount += (float)$sale->total_extradiscount;
            $totalLabourCharges += (float)($sale->labour_charges ?? 0);

            $productIds = explode(',', $sale->product);
            $qtys       = explode(',', $sale->qty);
            $prices     = explode(',', $sale->per_price);

            foreach ($productIds as $index => $pid) {
                $qty   = (float)($qtys[$index] ?? 0);
                $price = (float)($prices[$index] ?? 0);
                if ($qty <= 0) continue;

                $product = Product::find($pid);
                
                // Fetch actual purchase price around the time of sale
                $latestPurchase = DB::table('purchase_items')
                    ->join('purchases', 'purchase_items.purchase_id', '=', 'purchases.id')
                    ->where('purchase_items.product_id', $pid)
                    ->whereDate('purchases.purchase_date', '<=', \Carbon\Carbon::parse($sale->created_at)->toDateString())
                    ->orderBy('purchases.purchase_date', 'desc')
                    ->orderBy('purchase_items.id', 'desc')
                    ->value('purchase_items.price');
                
                if ($latestPurchase) {
                    $purchaseCost = (float) $latestPurchase;
                } else {
                    $purchaseCost = 0;
                }

                $itemProfit = ($price - $purchaseCost) * $qty;
                $totalSalesProfit += $itemProfit;
                
                $productName = $product ? $product->item_name : 'Unknown Product (ID: '.$pid.')';
                if (!isset($productWiseProfit[$productName])) {
                    $productWiseProfit[$productName] = ['qty' => 0, 'profit' => 0];
                }
                $productWiseProfit[$productName]['qty'] += $qty;
                $productWiseProfit[$productName]['profit'] += $itemProfit;
            }
        }

        // --- RETURNS LOSS ---
        $returns = SalesReturn::whereBetween(DB::raw('DATE(created_at)'), [$startDate, $endDate])->get();
        $totalReturnLoss = 0;
        $totalReturnAmount = 0;

        foreach ($returns as $ret) {
            $totalReturnAmount += (float)$ret->total_bill_amount;
            $productNames = explode(',', $ret->product);
            $qtys         = explode(',', $ret->qty);
            $prices       = explode(',', $ret->per_price);

            foreach ($productNames as $index => $pname) {
                $qty   = (float)($qtys[$index] ?? 0);
                $price = (float)($prices[$index] ?? 0);
                if ($qty <= 0) continue;

                // Find by name since returns might store names
                $product = Product::where('item_name', $pname)->first();
                
                if ($product) {
                    $latestPurchase = DB::table('purchase_items')
                        ->join('purchases', 'purchase_items.purchase_id', '=', 'purchases.id')
                        ->where('purchase_items.product_id', $product->id)
                        ->whereDate('purchases.purchase_date', '<=', \Carbon\Carbon::parse($ret->created_at)->toDateString())
                        ->orderBy('purchases.purchase_date', 'desc')
                        ->orderBy('purchase_items.id', 'desc')
                        ->value('purchase_items.price');
                        
                    $cost = $latestPurchase ? (float) $latestPurchase : 0;
                } else {
                    $cost = 0;
                }

                $itemLoss = ($price - $cost) * $qty;
                $totalReturnLoss += $itemLoss;
                
                $pNameKey = $product ? $product->item_name : $pname;
                if (!isset($productWiseProfit[$pNameKey])) {
                    $productWiseProfit[$pNameKey] = ['qty' => 0, 'profit' => 0];
                }
                $productWiseProfit[$pNameKey]['qty'] -= $qty;
                $productWiseProfit[$pNameKey]['profit'] -= $itemLoss;
            }
        }

        $netSalesProfit = ($totalSalesProfit - $totalExtraDiscount + $totalLabourCharges) - $totalReturnLoss;

        // --- EXPENSES ---
        $expenses = ExpenseVoucher::whereBetween('entry_date', [$startDate, $endDate])->get();
        $totalExpenseAmount = 0;
        foreach ($expenses as $exp) {
            $amounts = ExpenseVoucher::decodeArrayField($exp->amount);
            $totalExpenseAmount += array_sum(array_map(static fn ($amt) => is_numeric($amt) ? (float) $amt : 0.0, $amounts));
        }

        $finalNetProfit = $netSalesProfit - $totalExpenseAmount;

        return view('admin_panel.reporting.profit_loss', compact(
            'startDate', 'endDate', 'filter',
            'totalSalesAmount', 'totalExtraDiscount', 'totalLabourCharges',
            'totalSalesProfit', 'totalReturnLoss', 'netSalesProfit', 
            'totalExpenseAmount', 'finalNetProfit', 'totalReturnAmount',
            'productWiseProfit'
        ));
    }

    public function customer_wise_profit(Request $request)
    {
        $startDate = $request->start_date;
        $endDate   = $request->end_date;

        if (!$startDate || !$endDate) {
            $startDate = Carbon::now()->startOfMonth()->toDateString();
            $endDate   = Carbon::now()->endOfMonth()->toDateString();
        }

        // --- SALES INFO ---
        $sales = Sale::whereBetween(DB::raw('DATE(created_at)'), [$startDate, $endDate])
            ->orderBy('created_at', 'asc')
            ->orderBy('id', 'asc')
            ->get();

        $customerWiseData = [];

        foreach ($sales as $sale) {
            $customerId = $sale->customer;
            $customerName = 'Unknown';
            if (is_numeric($customerId)) {
                $customer = \App\Models\Customer::find($customerId);
                $customerName = $customer ? $customer->customer_name : 'Walk-in / Unknown';
            } else {
                $customerName = $customerId ?: 'Walk-in';
            }

            if (!isset($customerWiseData[$customerName])) {
                $customerWiseData[$customerName] = [
                    'total_sales' => 0,
                    'total_profit' => 0,
                    'total_items_qty' => 0
                ];
            }

            // Calculate profit for this sale
            $saleProfit = 0;
            $saleQty = 0;

            $productIds = explode(',', $sale->product);
            $qtys       = explode(',', $sale->qty);
            $prices     = explode(',', $sale->per_price);

            foreach ($productIds as $index => $pid) {
                $qty   = (float)($qtys[$index] ?? 0);
                $price = (float)($prices[$index] ?? 0);
                if ($qty <= 0) continue;

                $saleQty += $qty;

                $product = Product::find($pid);
                
                // Fetch actual purchase price on or before the sale date
                $latestPurchase = DB::table('purchase_items')
                    ->join('purchases', 'purchase_items.purchase_id', '=', 'purchases.id')
                    ->where('purchase_items.product_id', $pid)
                    ->whereDate('purchases.purchase_date', '<=', \Carbon\Carbon::parse($sale->created_at)->toDateString())
                    ->orderBy('purchases.purchase_date', 'desc')
                    ->orderBy('purchase_items.id', 'desc')
                    ->value('purchase_items.price');
                
                $purchaseCost = $latestPurchase ? (float) $latestPurchase : 0;

                $itemProfit = ($price - $purchaseCost) * $qty;
                $saleProfit += $itemProfit;
            }

            // Apply global discounts/extra costs from the sale to the profit (simplified attribution)
            $extraDiscount = (float)$sale->total_extradiscount;
            $labourCharges = (float)($sale->labour_charges ?? 0);

            $netSaleProfit = $saleProfit - $extraDiscount + $labourCharges;

            $customerWiseData[$customerName]['total_sales'] += (float)$sale->total_bill_amount;
            $customerWiseData[$customerName]['total_profit'] += $netSaleProfit;
            $customerWiseData[$customerName]['total_items_qty'] += $saleQty;
        }

        // Consider returns to subtract from the profit and sales
        $returns = SalesReturn::whereBetween(DB::raw('DATE(created_at)'), [$startDate, $endDate])->get();

        foreach ($returns as $ret) {
            $customerId = $ret->customer;
            $customerName = 'Unknown';
            if (is_numeric($customerId)) {
                $customer = \App\Models\Customer::find($customerId);
                $customerName = $customer ? $customer->customer_name : 'Walk-in / Unknown';
            } else {
                $customerName = $customerId ?: 'Walk-in';
            }

            if (!isset($customerWiseData[$customerName])) {
                $customerWiseData[$customerName] = [
                    'total_sales' => 0,
                    'total_profit' => 0,
                    'total_items_qty' => 0
                ];
            }

            $returnLoss = 0;
            $returnQty = 0;

            $productNames = explode(',', $ret->product);
            $qtys         = explode(',', $ret->qty);
            $prices       = explode(',', $ret->per_price);

            foreach ($productNames as $index => $pname) {
                $qty   = (float)($qtys[$index] ?? 0);
                $price = (float)($prices[$index] ?? 0);
                if ($qty <= 0) continue;

                $returnQty += $qty;

                $product = Product::where('item_name', $pname)->first();
                
                if ($product) {
                    $latestPurchase = DB::table('purchase_items')
                        ->join('purchases', 'purchase_items.purchase_id', '=', 'purchases.id')
                        ->where('purchase_items.product_id', $product->id)
                        ->whereDate('purchases.purchase_date', '<=', \Carbon\Carbon::parse($ret->created_at)->toDateString())
                        ->orderBy('purchases.purchase_date', 'desc')
                        ->orderBy('purchase_items.id', 'desc')
                        ->value('purchase_items.price');
                        
                    $cost = $latestPurchase ? (float) $latestPurchase : 0;
                } else {
                    $cost = 0;
                }

                $itemLoss = ($price - $cost) * $qty;
                $returnLoss += $itemLoss;
            }

            $customerWiseData[$customerName]['total_sales'] -= (float)$ret->total_bill_amount;
            $customerWiseData[$customerName]['total_profit'] -= $returnLoss;
            $customerWiseData[$customerName]['total_items_qty'] -= $returnQty;
        }

        return view('admin_panel.reporting.customer_wise_profit', compact(
            'startDate', 'endDate', 'customerWiseData'
        ));
    }

    public function party_wise_sale(Request $request)
    {
        $startDate = $request->start_date;
        $endDate   = $request->end_date;
        $customerId = $request->customer_id;

        if (!$startDate || !$endDate) {
            $startDate = \Carbon\Carbon::now()->startOfMonth()->toDateString();
            $endDate   = \Carbon\Carbon::now()->endOfMonth()->toDateString();
        }

        $query = \App\Models\Sale::whereBetween(\Illuminate\Support\Facades\DB::raw('DATE(created_at)'), [$startDate, $endDate]);
        
        if ($customerId && $customerId !== 'all') {
            $query->where('customer', $customerId);
        }

        $sales = $query->orderBy('created_at', 'desc')->get();

        $reportData = [];

        foreach ($sales as $sale) {
            $cId = $sale->customer;
            $customerName = 'Unknown';
            if (is_numeric($cId)) {
                $customer = \App\Models\Customer::find($cId);
                $customerName = $customer ? $customer->customer_name : 'Walk-in / Unknown';
            } else {
                $customerName = $cId ?: 'Walk-in';
            }

            $productIds = explode(',', $sale->product);
            $qtys       = explode(',', $sale->qty);
            $prices     = explode(',', $sale->per_price);
            $totals     = explode(',', $sale->per_total);

            foreach ($productIds as $index => $pid) {
                $qty   = (float)($qtys[$index] ?? 0);
                if ($qty <= 0) continue;
                $price = (float)($prices[$index] ?? 0);
                $total = (float)($totals[$index] ?? 0);
                
                $product = \App\Models\Product::find($pid);
                $productName = $product ? $product->item_name : "Unknown Item (ID: $pid)";

                // Group by customer, then by product
                if (!isset($reportData[$customerName])) {
                    $reportData[$customerName] = [];
                }

                if (!isset($reportData[$customerName][$productName])) {
                    $reportData[$customerName][$productName] = [
                        'qty' => 0,
                        'total_amount' => 0
                    ];
                }

                $reportData[$customerName][$productName]['qty'] += $qty;
                $reportData[$customerName][$productName]['total_amount'] += $total;
            }
        }

        $allCustomers = \App\Models\Customer::all();

        return view('admin_panel.reporting.party_wise_sale', compact('startDate', 'endDate', 'customerId', 'allCustomers', 'reportData'));
    }

    public function expense_report(Request $request)
    {
        $start = $request->input('start_date') ?: date('Y-m-d');
        $end   = $request->input('end_date') ?: date('Y-m-d');

        $expenses = ExpenseVoucher::whereDate('entry_date', '>=', $start)
            ->whereDate('entry_date', '<=', $end)
            ->orderBy('id', 'desc')
            ->get();

        $categoryTitles = DB::table('expense_categories')->pluck('title', 'id');
        $accountTitles = DB::table('accounts')->pluck('title', 'id');
        $vendorNames = null;
        $customerNames = null;

        foreach ($expenses as $v) {
            $accounts = ExpenseVoucher::decodeArrayField($v->row_account_id);
            $amounts  = ExpenseVoucher::decodeArrayField($v->amount);

            $details = [];
            foreach ($accounts as $idx => $accId) {
                $category = (is_scalar($accId) && $accId !== '') ? ($categoryTitles[$accId] ?? null) : null;
                $rawAmt = $amounts[$idx] ?? 0;
                $amt = is_numeric($rawAmt) ? (float) $rawAmt : 0.0;
                $details[] = ($category ?? 'Unknown') . ': ' . number_format($amt, 2);
            }
            $v->category_details = implode(', ', $details);

            // Source Account
            if ($v->type === 'vendor') {
                $vendorNames ??= DB::table('vendors')->pluck('name', 'id');
                $v->source_account = (is_scalar($v->party_id) && $v->party_id !== '')
                    ? ($vendorNames[$v->party_id] ?? 'Unknown')
                    : 'Unknown';
            } elseif ($v->type === 'customer') {
                $customerNames ??= DB::table('customers')->pluck('customer_name', 'id');
                $v->source_account = (is_scalar($v->party_id) && $v->party_id !== '')
                    ? ($customerNames[$v->party_id] ?? 'Unknown')
                    : 'Unknown';
            } elseif ($v->type === 'walkin') {
                $v->source_account = 'Walkin Customer';
            } else {
                $v->source_account = (is_scalar($v->party_id) && $v->party_id !== '')
                    ? ($accountTitles[$v->party_id] ?? 'Unknown')
                    : 'Unknown';
            }
        }

        if ($request->ajax()) {
            return response()->json($expenses);
        }

        return view('admin_panel.reporting.expense_report', compact('expenses', 'start', 'end'));
    }
}
