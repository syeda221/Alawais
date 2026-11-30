<?php

namespace App\Http\Controllers;

use App\Models\Purchase;
use App\Models\Product;
use Illuminate\Http\Request;
use App\Models\Vendor;
use App\Models\Warehouse;
use App\Models\PurchaseItem;
use App\Models\Stock;
use Illuminate\Support\Facades\DB;
use App\Models\VendorLedger;
use App\Models\InwardGatepass;
use App\Models\PurchaseReturn;
use App\Models\WarehouseStock;
use Illuminate\Support\Facades\Auth;

class PurchaseController extends Controller
{
    public function index(Request $request)
    {
        /* ================= NORMAL PURCHASE ================= */
        $purchaseQuery = Purchase::with([
            'branch',
            'warehouse',
            'vendor',
            'items.product',
            'return.items'
        ]);

        if ($request->start_date && $request->end_date) {
            $purchaseQuery->whereBetween('purchase_date', [
                $request->start_date,
                $request->end_date
            ]);
        }

        $purchases = $purchaseQuery->get();

        /* ================= INWARD GATEPASS AS PURCHASE ================= */
        $inwardQuery = InwardGatepass::with([
            'branch',
            'warehouse',
            'vendor',
            'items.product'
        ])
            ->where('status', 'linked')
            ->where('bill_status', 'billed');

        if ($request->start_date && $request->end_date) {
            $inwardQuery->whereBetween('gatepass_date', [
                $request->start_date,
                $request->end_date
            ]);
        }

        $inwards = $inwardQuery->get();

        /* ================= MERGE ================= */
        $Purchase = $purchases->concat($inwards);

        /* ================= SORT BY DATE ================= */
        $Purchase = $Purchase->sortByDesc(function ($row) {
            return $row instanceof \App\Models\Purchase
                ? $row->purchase_date
                : $row->gatepass_date;
        });

        $vendors = Vendor::orderBy('name', 'asc')->get();
        $warehouses = Warehouse::orderBy('warehouse_name', 'asc')->get();

        return view('admin_panel.purchase.index', compact('Purchase', 'vendors', 'warehouses'))
            ->with([
                'start_date' => $request->start_date,
                'end_date'   => $request->end_date,
            ]);
    }


    public function addBill($gatepassId)
    {
        // Fetch the gatepass along with its related items and products
        $gatepass = InwardGatepass::with('items.product')->findOrFail($gatepassId);
        return view('admin_panel.inward.add_bill', compact('gatepass'));
    }

    public function add_purchase()
    {
        \App\Http\Controllers\CustomerController::syncDualPartyVendors();
        $Purchase = Purchase::get();
        $Vendor = Vendor::get();
        $Warehouse = Warehouse::get();
        return view('admin_panel.purchase.add_purchase', compact('Vendor', "Warehouse", 'Purchase'));
    }


    public function store(Request $request)
    {
        $validated = $request->validate([
            'vendor_id'       => 'nullable|exists:vendors,id',
            'purchase_date'   => 'nullable|date',
            'purchase_to'     => 'required|in:shop,warehouse',
            'warehouse_id'    => 'nullable|required_if:purchase_to,warehouse|exists:warehouses,id',

            'note'            => 'nullable|string',
            'job_description' => 'nullable|string',
            'discount'        => 'nullable|numeric|min:0',
            'extra_cost'      => 'nullable|numeric|min:0',

            'product_id'      => 'array',
            'product_id.*'    => 'nullable|exists:products,id',

            'qty'             => 'array',
            'qty.*'           => 'nullable|required_with:product_id.*|numeric|min:1',

            'price'           => 'array',
            'price.*'         => 'nullable|required_with:product_id.*|numeric|min:0',

            'unit'            => 'array',
            'unit.*'          => 'nullable|required_with:product_id.*|string',

            'item_discount'   => 'nullable|array',
            'item_discount.*' => 'nullable|numeric|min:0',

            'item_disc'       => 'nullable|array',
            'item_disc.*'     => 'nullable|numeric|min:0',

            'item_note'   => 'nullable|array',
            'item_note.*' => 'nullable|string',
        ]);

        DB::transaction(function () use ($validated, $request) {

            /* ================= PURCHASE MASTER ================= */

            $invoiceNo = Purchase::generateInvoiceNo();

            $purchase = Purchase::create([
                'branch_id'     => auth()->id(),
                'vendor_id'     => $validated['vendor_id'] ?? null,
                'purchase_date' => $validated['purchase_date'] ?? now(),
                'invoice_no'    => $invoiceNo,

                'purchase_to'   => $validated['purchase_to'], // 🔥 shop | warehouse
                'warehouse_id'  => $validated['purchase_to'] === 'warehouse'
                    ? $validated['warehouse_id']
                    : null,

                'note'          => $validated['note'] ?? null,
                'job_description' => $validated['job_description'] ?? null,

                'subtotal'      => 0,
                'discount'      => 0,
                'extra_cost'    => 0,
                'net_amount'    => 0,
                'paid_amount'   => 0,
                'due_amount'    => 0,
            ]);

            $subtotal = 0;

            // discount source (new or old)
            $itemDiscounts = $validated['item_discount'] ?? $request->input('item_disc', []);

            /* ================= ITEMS LOOP ================= */

            foreach (($validated['product_id'] ?? []) as $index => $productId) {

                $qty   = $validated['qty'][$index] ?? 0;
                $price = $validated['price'][$index] ?? 0;

                if (!$productId || !$qty || !is_numeric($price)) {
                    continue;
                }

                $discPerPiece = isset($itemDiscounts[$index])
                    ? floatval($itemDiscounts[$index])
                    : 0;

                $unitPriceAfterDisc = max(0, $price - $discPerPiece);
                $lineTotal = $unitPriceAfterDisc * $qty;

                PurchaseItem::create([
                    'purchase_id'   => $purchase->id,
                    'product_id'    => $productId,
                    'unit'          => $validated['unit'][$index] ?? null,
                    'price'         => $price,
                    'item_discount' => $discPerPiece,
                    'qty'           => $qty,
                    'note'          => $request->item_note[$index] ?? null, // ✅ NOTE
                    'line_total'    => $lineTotal,
                ]);


                $subtotal += $lineTotal;

                /* ================= STOCK UPDATE ================= */

                if ($validated['purchase_to'] === 'shop') {

                    // ➕ SHOP STOCK
                    $stock = Stock::where('branch_id', auth()->id())
                        ->where('product_id', $productId)
                        ->first();

                    if ($stock) {
                        $stock->qty += $qty;
                        $stock->save();
                    } else {
                        Stock::create([
                            'branch_id'  => auth()->id(),
                            'product_id' => $productId,
                            'qty'        => $qty,
                        ]);
                    }
                } else {

                    // ➕ WAREHOUSE STOCK
                    $warehouseId = $validated['warehouse_id'];

                    $warehouseStock = WarehouseStock::where('warehouse_id', $warehouseId)
                        ->where('product_id', $productId)
                        ->first();

                    if ($warehouseStock) {
                        $warehouseStock->quantity += $qty;
                        $warehouseStock->save();
                    } else {
                        WarehouseStock::create([
                            'warehouse_id' => $warehouseId,
                            'product_id'   => $productId,
                            'quantity'     => $qty,
                            'remarks'      => 'Purchase Entry',
                        ]);
                    }
                }
            }

            /* ================= TOTALS ================= */

            $discount  = $request->discount ?? 0;
            $extraCost = $request->extra_cost ?? 0;
            $netAmount = ($subtotal - $discount) + $extraCost;

            $purchase->update([
                'subtotal'   => $subtotal,
                'discount'   => $discount,
                'extra_cost' => $extraCost,
                'net_amount' => $netAmount,
                'due_amount' => $netAmount,
            ]);

            /* ================= VENDOR LEDGER ================= */

            $ledger = VendorLedger::where('vendor_id', $validated['vendor_id'] ?? null)->latest('id')->first();
            $vendor = Vendor::find($validated['vendor_id'] ?? null);
            $vendorOpening = (float)($vendor->opening_balance ?? 0);

            if ($ledger) {
                $prevBalance = (float)$ledger->closing_balance;
                $ledger->update([
                    'previous_balance' => $prevBalance,
                    'closing_balance'  => $prevBalance + $netAmount,
                ]);
            } else {
                VendorLedger::create([
                    'vendor_id'        => $validated['vendor_id'],
                    'admin_or_user_id' => auth()->id(),
                    'opening_balance'  => $vendorOpening,
                    'previous_balance' => $vendorOpening,
                    'closing_balance'  => $vendorOpening + $netAmount,
                ]);
            }
        });

        return redirect()
            ->route('Purchase.home')
            ->with('success', 'Purchase has been successfully added');
    }


    public function store_inwardbill(Request $request, $gatepassId)
    {
        $validated = $request->validate([
            'vendor_id'       => 'required|exists:vendors,id',
            'received_in'     => 'required|in:shop,warehouse',
            'warehouse_id'    => 'nullable|required_if:received_in,warehouse|exists:warehouses,id',
            'purchase_date'   => 'required|date',

            'discount'        => 'nullable|numeric|min:0',
            'extra_cost'      => 'nullable|numeric|min:0',
            'subtotal'        => 'nullable|numeric|min:0',
            'net_amount'      => 'nullable|numeric|min:0',

            'product_id'      => 'array',
            'product_id.*'    => 'nullable|exists:products,id',
            'qty'             => 'array',
            'qty.*'           => 'nullable|numeric|min:1',
            'price'           => 'array',
            'price.*'         => 'nullable|numeric|min:0',

            // ✅ ADD THESE
            'item_discount'           => 'nullable|array',
            'item_discount.*'         => 'nullable|numeric|min:0',
            'discount_type'           => 'nullable|array',
            'discount_type.*'         => 'nullable|in:pkr,percent',
        ]);


        DB::transaction(function () use ($validated, $gatepassId, $request) {

            // 🔹 Get existing gatepass
            $gatepass = InwardGatepass::findOrFail($gatepassId);

            // 🔹 Use the same invoice_no (no new number)
            $invoiceNo = $gatepass->invoice_no;

            // 🔹 Take totals directly from request
            $subtotal   = $request->subtotal ?? 0;
            $discount   = $request->discount ?? 0;
            $extraCost  = $request->extra_cost ?? 0;
            $netAmount  = $request->net_amount ?? 0;

            // 🔹 Update Gatepass record
            $gatepass->update([
                'receive_type'   => $validated['received_in'], // shop | warehouse
                'warehouse_id'  => $validated['received_in'] === 'warehouse'
                    ? $validated['warehouse_id']
                    : null,

                'subtotal'      => $subtotal,
                'discount'      => $discount,
                'extra_cost'    => $extraCost,
                'net_amount'    => $netAmount,
                'item_discount' => collect($request->item_discount)->sum() ?? 0,
                'paid_amount'   => 0,
                'due_amount'    => $netAmount,
                'bill_status'   => 'billed',
                'status'        => 'linked',
            ]);

            foreach ($gatepass->items as $item) {
                $discountValue = $request->item_discount[$item->id] ?? 0;
                $discountType  = $request->discount_type[$item->id] ?? 'pkr';
                $item->discount_value = $discountValue;
                $item->discount_type  = $discountType;
                $item->save();
            }
            $ledger = VendorLedger::where('vendor_id', $validated['vendor_id'])->latest('id')->first();

            if ($ledger) {
                $ledger->update([
                    'previous_balance' => $ledger->closing_balance,
                    'closing_balance'  => $ledger->closing_balance + (float)$netAmount,
                ]);
            } else {
                VendorLedger::create([
                    'vendor_id'         => $validated['vendor_id'],
                    'admin_or_user_id'  => auth()->id(),
                    'opening_balance'   => 0,
                    'previous_balance'  => $netAmount,
                    'closing_balance'   => $netAmount,
                ]);
            }
        });

        return redirect()->route('InwardGatepass.home')->with('success', 'Bill successfully added to the Inward Gatepass.');
    }




    // public function store_inwardbill(Request $request, $gatepassId = null)
    // {
    //     dd($request);
    //     if ($gatepassId) {
    //         $gatepass = InwardGatepass::with('purchase')->findOrFail($gatepassId);
    //         if ($gatepass->purchase) {
    //             return back()->with('error', 'This gatepass already has an associated bill.');
    //         }
    //     } else {
    //         $gatepass = null;
    //     }
    //     $validated = $request->validate([
    //         'invoice_no'      => 'nullable|string',
    //         'vendor_id'       => 'nullable|exists:vendors,id',
    //         'purchase_date'   => 'nullable|date',
    //         'warehouse_id'    => 'nullable|exists:warehouses,id',
    //         'note'            => 'nullable|string',
    //         'discount'        => 'nullable|numeric|min:0',
    //         'extra_cost'      => 'nullable|numeric|min:0',
    //         'product_id'      => 'array',
    //         'product_id.*'    => 'nullable|exists:products,id',
    //         'qty'             => 'array',
    //         'qty.*'           => 'nullable|required_with:product_id.*|numeric|min:1',
    //         'price'           => 'array',
    //         'price.*'         => 'nullable|required_with:product_id.*|numeric|min:0',
    //         'unit'            => 'array',
    //         'unit.*'          => 'nullable|required_with:product_id.*|string',
    //         'item_discount'   => 'nullable|array',
    //         'item_discount.*' => 'nullable|numeric|min:0',
    //     ]);
    //     DB::transaction(function () use ($validated, $request, $gatepass) {
    //         $lastInvoice = Purchase::latest()->value('invoice_no');
    //         $nextInvoice = $lastInvoice
    //             ? 'INV-' . str_pad(((int) filter_var($lastInvoice, FILTER_SANITIZE_NUMBER_INT)) + 1, 5, '0', STR_PAD_LEFT)
    //             : 'INV-00001';
    //         $purchase = Purchase::create([
    //             'branch_id'       => auth()->user()->id,
    //             'warehouse_id'    => $validated['warehouse_id'],
    //             'vendor_id'       => $validated['vendor_id'],
    //             'purchase_date'   => $validated['purchase_date'] ?? now(),
    //             'invoice_no'      => $validated['invoice_no'] ?? $nextInvoice,
    //             'note'             => $validated['note'] ?? null,
    //             'subtotal'        => 0,
    //             'discount'        => 0,
    //             'extra_cost'      => 0,
    //             'net_amount'      => 0,
    //             'paid_amount'     => 0,
    //             'due_amount'      => 0,
    //         ]);
    //         $subtotal = 0;
    //         foreach ($validated['product_id'] as $index => $productId) {
    //             $qty = $validated['qty'][$index] ?? 0;
    //             $price = $validated['price'][$index] ?? 0;
    //             if (empty($productId) || empty($qty) || empty($price)) {
    //                 continue;
    //             }
    //             $disc = $validated['item_discount'][$index] ?? 0;
    //             $unit = $validated['unit'][$index] ?? null;
    //             $lineTotal = ($price * $qty) - $disc;
    //             PurchaseItem::create([
    //                 'purchase_id'     => $purchase->id,
    //                 'product_id'      => $productId,
    //                 'unit'            => $unit,
    //                 'price'           => $price,
    //                 'item_discount'   => $disc,
    //                 'qty'             => $qty,
    //                 'line_total'      => $lineTotal,
    //             ]);
    //             $subtotal += $lineTotal;
    //             $stock = Stock::where('branch_id', auth()->user()->id)
    //                 ->where('warehouse_id', $validated['warehouse_id'])
    //                 ->where('product_id', $productId)
    //                 ->first();
    //             if ($stock) {
    //                 $stock->qty += $qty;
    //                 $stock->save();
    //             } else {
    //                 Stock::create([
    //                     'branch_id'       => auth()->user()->id,
    //                     'warehouse_id'    => $validated['warehouse_id'],
    //                     'product_id'      => $productId,
    //                     'qty'             => $qty,
    //                 ]);
    //             }
    //         }
    //         $discount = $request->discount ?? 0;
    //         $extraCost = $request->extra_cost ?? 0;
    //         $netAmount = ($subtotal - $discount) + $extraCost;
    //         $purchase->update([
    //             'subtotal'    => $subtotal,
    //             'discount'    => $discount,
    //             'extra_cost'  => $extraCost,
    //             'net_amount'  => $netAmount,
    //             'due_amount'  => $netAmount,
    //         ]);
    //         $previousLedger = VendorLedger::where('vendor_id', $validated['vendor_id'])
    //             ->latest('id')
    //             ->first();

    //         $openingBalance = $previousLedger ? $previousLedger->closing_balance : 0;
    //         $newClosingBalance = $openingBalance + (float)$netAmount;

    //         VendorLedger::create([
    //             'vendor_id'         => $validated['vendor_id'],
    //             'admin_or_user_id'  => auth()->id(),
    //             'opening_balance'   => $openingBalance,
    //             'previous_balance'  => $netAmount,
    //             'closing_balance'   => $newClosingBalance,
    //         ]);
    //         if ($gatepass) {
    //             $gatepass->purchase_id = $purchase->id;
    //             $gatepass->status = 'linked';
    //             $gatepass->save();
    //         }
    //     });
    //     return redirect()->route('InwardGatepass.home')->with('success', 'Purchase has been successfully added');
    // }

    public function edit($id)
    {
        $purchase   = Purchase::with('items.product')->findOrFail($id);
        $Vendor     = Vendor::all();
        $Warehouse  = Warehouse::all();

        return view('admin_panel.purchase.edit', compact('purchase', 'Vendor', 'Warehouse'));
    }


    public function update(Request $request, $id)
    {
        $validated = $request->validate([
            'invoice_no'      => 'nullable|string',
            'vendor_id'       => 'nullable|exists:vendors,id',
            'purchase_date'   => 'nullable|date',
            'purchase_to'     => 'nullable|in:shop,warehouse',
            'warehouse_id'    => 'nullable|exists:warehouses,id',
            'note'            => 'nullable|string',
            'job_description' => 'nullable|string',
            'discount'        => 'nullable|numeric|min:0',
            'extra_cost'      => 'nullable|numeric|min:0',

            'product_id'      => 'nullable|array',
            'product_id.*'    => 'nullable|exists:products,id',

            'qty'             => 'nullable|array',
            'qty.*'           => 'nullable|numeric|min:0',

            'price'           => 'nullable|array',
            'price.*'         => 'nullable|numeric|min:0',

            'unit'            => 'nullable|array',
            'unit.*'          => 'nullable|string',

            'item_disc'       => 'nullable|array',
            'item_disc.*'     => 'nullable|numeric|min:0',
        ]);

        DB::transaction(function () use ($validated, $request, $id) {
            $purchase = Purchase::with('items')->findOrFail($id);
            $oldVendorId = $purchase->vendor_id;
            $oldNetAmount = floatval($purchase->net_amount ?? 0);

            // Revert previous stock changes
            $oldPurchaseTo = $purchase->purchase_to;
            $oldWarehouseId = $purchase->warehouse_id;

            foreach ($purchase->items as $oldItem) {
                if ($oldPurchaseTo === 'shop') {
                    $stock = Stock::where('product_id', $oldItem->product_id)->first();
                    if ($stock) {
                        $stock->qty = max(0, $stock->qty - $oldItem->qty);
                        $stock->save();
                    }
                } elseif ($oldPurchaseTo === 'warehouse' && $oldWarehouseId) {
                    $whStock = WarehouseStock::where('warehouse_id', $oldWarehouseId)
                        ->where('product_id', $oldItem->product_id)
                        ->first();
                    if ($whStock) {
                        $whStock->quantity = max(0, $whStock->quantity - $oldItem->qty);
                        $whStock->save();
                    }
                }
            }

            // Purane items delete karenge
            $purchase->items()->delete();

            $subtotal = 0;
            $purchaseTo = $request->purchase_to ?? $purchase->purchase_to ?? 'shop';
            $warehouseId = ($purchaseTo === 'warehouse') ? ($request->warehouse_id ?? null) : null;

            // Naye items insert karna aur stock adjust karna
            if (!empty($request->product_id) && is_array($request->product_id)) {
                foreach ($request->product_id as $index => $productId) {
                    $qty   = isset($request->qty[$index]) ? floatval($request->qty[$index]) : 0;
                    $price = isset($request->price[$index]) ? floatval($request->price[$index]) : 0;

                    if (empty($productId) || $qty <= 0) {
                        continue;
                    }

                    $disc = isset($request->item_disc[$index]) ? floatval($request->item_disc[$index]) : 0;
                    $unit = $request->unit[$index] ?? null;
                    $lineTotal = ($price * $qty) - $disc;
                    if ($lineTotal < 0) $lineTotal = 0;

                    PurchaseItem::create([
                        'purchase_id'   => $purchase->id,
                        'product_id'    => $productId,
                        'unit'          => $unit,
                        'price'         => $price,
                        'item_discount' => $disc,
                        'qty'           => $qty,
                        'line_total'    => $lineTotal,
                    ]);

                    $subtotal += $lineTotal;

                    // Add new stock
                    if ($purchaseTo === 'shop') {
                        $stock = Stock::where('product_id', $productId)->first();
                        if ($stock) {
                            $stock->qty += $qty;
                            $stock->save();
                        } else {
                            Stock::create([
                                'branch_id'  => auth()->id() ?? 1,
                                'product_id' => $productId,
                                'qty'        => $qty,
                            ]);
                        }
                    } elseif ($purchaseTo === 'warehouse' && $warehouseId) {
                        $whStock = WarehouseStock::where('warehouse_id', $warehouseId)
                            ->where('product_id', $productId)
                            ->first();
                        if ($whStock) {
                            $whStock->quantity += $qty;
                            $whStock->save();
                        } else {
                            WarehouseStock::create([
                                'warehouse_id' => $warehouseId,
                                'product_id'   => $productId,
                                'quantity'     => $qty,
                                'remarks'      => 'Purchase Edit Entry',
                            ]);
                        }
                    }
                }
            }

            // Final calculations
            $discount   = floatval($request->discount ?? 0);
            $extraCost  = floatval($request->extra_cost ?? 0);
            $netAmount  = max(0, ($subtotal - $discount) + $extraCost);

            // Purchase table update
            $purchase->update([
                'vendor_id'       => $request->vendor_id ?? $purchase->vendor_id,
                'purchase_to'     => $purchaseTo,
                'warehouse_id'    => $warehouseId,
                'purchase_date'   => $request->purchase_date ?? $purchase->purchase_date,
                'invoice_no'      => $request->invoice_no ?? $purchase->invoice_no,
                'note'            => $request->note ?? $purchase->note,
                'job_description' => $request->job_description ?? $purchase->job_description,
                'subtotal'        => $subtotal,
                'discount'        => $discount,
                'extra_cost'      => $extraCost,
                'net_amount'      => $netAmount,
                'due_amount'      => $netAmount,
            ]);

            // Vendor Ledger Update
            $newVendorId = $request->vendor_id ?? $purchase->vendor_id;
            if ($oldVendorId == $newVendorId && $newVendorId) {
                $difference = $netAmount - $oldNetAmount;
                if ($difference != 0) {
                    $ledger = VendorLedger::where('vendor_id', $newVendorId)->latest('id')->first();
                    if ($ledger) {
                        $ledger->update([
                            'previous_balance' => $ledger->closing_balance,
                            'closing_balance'  => $ledger->closing_balance + $difference,
                        ]);
                    }
                }
            } elseif ($oldVendorId != $newVendorId) {
                if ($oldVendorId) {
                    $oldLedger = VendorLedger::where('vendor_id', $oldVendorId)->latest('id')->first();
                    if ($oldLedger) {
                        $oldLedger->update([
                            'previous_balance' => $oldLedger->closing_balance,
                            'closing_balance'  => $oldLedger->closing_balance - $oldNetAmount,
                        ]);
                    }
                }
                if ($newVendorId) {
                    $newLedger = VendorLedger::where('vendor_id', $newVendorId)->latest('id')->first();
                    if ($newLedger) {
                        $newLedger->update([
                            'previous_balance' => $newLedger->closing_balance,
                            'closing_balance'  => $newLedger->closing_balance + $netAmount,
                        ]);
                    } else {
                        $newVendor = Vendor::find($newVendorId);
                        $vOpening = (float)($newVendor->opening_balance ?? 0);
                        VendorLedger::create([
                            'vendor_id'        => $newVendorId,
                            'admin_or_user_id' => auth()->id(),
                            'opening_balance'  => $vOpening,
                            'previous_balance' => $vOpening,
                            'closing_balance'  => $vOpening + $netAmount,
                        ]);
                    }
                }
            }
        });

        return redirect()->route('Purchase.home')->with('success', 'Purchase updated successfully!');
    }

    public function Invoice($id)
    {
        $purchase = Purchase::with('items.product')->findOrFail($id);
        $Vendor = Vendor::all();
        $Warehouse = Warehouse::all();
        return view('admin_panel.purchase.Invoice', compact('purchase', 'Vendor', 'Warehouse'));
    }



    public function destroy($id)
    {
        $purchase = Purchase::findOrFail($id);
        $vendorId = $purchase->vendor_id;
        $netAmount = floatval($purchase->net_amount ?? 0);

        if ($vendorId && $netAmount > 0) {
            $ledger = VendorLedger::where('vendor_id', $vendorId)->latest('id')->first();
            if ($ledger) {
                $ledger->update([
                    'previous_balance' => $ledger->closing_balance,
                    'closing_balance'  => $ledger->closing_balance - $netAmount,
                ]);
            }
        }

        $purchase->delete();

        return redirect()->back()->with('success', 'Purchase deleted successfully.');
    }



    // purchase_reutun



    public function showReturnForm($id)
    {
        $purchase = Purchase::with(['vendor', 'warehouse', 'items.product'])->findOrFail($id);
        $Vendor = \App\Models\Vendor::all();
        $Warehouse = \App\Models\Warehouse::all();

        // compute already returned qty per product (for this purchase)
        foreach ($purchase->items as $item) {
            $returnedQty = \App\Models\PurchaseReturnItem::whereHas('purchaseReturn', function ($q) use ($purchase) {
                $q->where('purchase_id', $purchase->id);
            })->where('product_id', $item->product_id)->sum('qty');

            $item->available_qty = max(0, $item->qty - $returnedQty);
        }

        return view('admin_panel.purchase.purchase_return.create', compact('purchase', 'Vendor', 'Warehouse'));
    }


    // store return
    public function storeReturn(Request $request)
    {
        $validated = $request->validate([
            'purchase_id'  => 'required|exists:purchases,id',
            'vendor_id'    => 'required|exists:vendors,id',
            'return_date'  => 'required|date',

            // 🔥 CONDITIONAL warehouse
            'warehouse_id' => 'nullable|required_if:purchase_to,warehouse|exists:warehouses,id',

            'product_id'   => 'required|array',
            'product_id.*' => 'required|exists:products,id',

            'qty'          => 'required|array',
            'qty.*'        => 'required|numeric|min:1',

            'price'        => 'required|array',
            'price.*'      => 'required|numeric|min:0',

            'unit'         => 'required|array',
            'unit.*'       => 'required|string',

            'item_disc'    => 'nullable|array',
            'item_disc.*'  => 'nullable|numeric|min:0',

            'item_note'    => 'nullable|array',
            'item_note.*'  => 'nullable|string',

            'discount'     => 'nullable|numeric|min:0',
            'extra_cost'   => 'nullable|numeric|min:0',
        ]);

        DB::transaction(function () use ($validated, $request) {

            $last = \App\Models\PurchaseReturn::latest()->first();
            $invoice = 'RTN-' . str_pad(($last->id ?? 0) + 1, 5, '0', STR_PAD_LEFT);

            $return = \App\Models\PurchaseReturn::create([
                'purchase_id'    => $validated['purchase_id'],
                'vendor_id'      => $validated['vendor_id'],
                'warehouse_id'   => $validated['warehouse_id'] ?? null, // ✅ SAFE
                'return_invoice' => $invoice,
                'return_date'    => $validated['return_date'],
                'remarks'        => $request->remarks ?? null,
            ]);

            $subtotal           = 0;
            $totalItemDiscount  = 0;

            foreach ($validated['product_id'] as $i => $productId) {

                $qty        = $validated['qty'][$i];
                $price      = $validated['price'][$i];
                $discPerPc  = $validated['item_disc'][$i] ?? 0;
                $unit       = $validated['unit'][$i];

                // ✅ correct discount calculation
                $itemDiscTotal = $discPerPc * $qty;
                $lineTotal     = ($price * $qty) - $itemDiscTotal;

                \App\Models\PurchaseReturnItem::create([
                    'purchase_return_id' => $return->id,
                    'product_id'         => $productId,
                    'qty'                => $qty,
                    'price'              => $price,
                    'item_discount'      => $discPerPc,
                    'unit'               => $unit,
                    'note'               => $request->item_note[$i] ?? null, // ✅ NOTE
                    'line_total'         => $lineTotal,
                ]);


                $subtotal          += $lineTotal;
                $totalItemDiscount += $itemDiscTotal;

                // stock minus
                if ($request->purchase_to === 'warehouse') {

                    $stock = Stock::where('warehouse_id', $validated['warehouse_id'] ?? null)
                        ->where('product_id', $productId)
                        ->first();
                } else {

                    // SHOP stock
                    $stock = Stock::whereNull('warehouse_id')
                        ->where('product_id', $productId)
                        ->first();
                }


                if ($stock) {
                    $stock->qty -= $qty;
                    $stock->save();
                }
            }

            $overallDiscount = $validated['discount'] ?? 0;
            $extraCost       = $validated['extra_cost'] ?? 0;

            // ✅ final net
            $netAmount = ($subtotal - $overallDiscount) + $extraCost;

            $return->update([
                'bill_amount'    => $subtotal,
                'item_discount'  => $totalItemDiscount,
                'extra_discount' => $overallDiscount,
                'net_amount'     => $netAmount,
                'balance'        => $netAmount,
            ]);

            // Update original purchase due_amount
            $origPurchase = Purchase::find($validated['purchase_id']);
            if ($origPurchase) {
                $origPurchase->due_amount = max(0, floatval($origPurchase->due_amount) - $netAmount);
                $origPurchase->status_purchase = 'returned';
                $origPurchase->save();
            }

            // Vendor Ledger
            $ledger = \App\Models\VendorLedger::where('vendor_id', $validated['vendor_id'])->latest('id')->first();
            if ($ledger) {
                $prevBalance = (float)$ledger->closing_balance;
                $ledger->update([
                    'previous_balance' => $prevBalance,
                    'closing_balance'  => $prevBalance - $netAmount,
                ]);
            } else {
                $vendor = Vendor::find($validated['vendor_id']);
                $vendorOpening = (float)($vendor->opening_balance ?? 0);
                \App\Models\VendorLedger::create([
                    'vendor_id'        => $validated['vendor_id'],
                    'admin_or_user_id' => auth()->id(),
                    'opening_balance'  => $vendorOpening,
                    'previous_balance' => $vendorOpening,
                    'closing_balance'  => $vendorOpening - $netAmount,
                ]);
            }
        });

        return redirect()
            ->route('purchase.return.index')
            ->with('success', 'Purchase return successfully created');
    }

    public function purchaseReturnIndex()
    {
        $returns = \App\Models\PurchaseReturn::with(['vendor', 'warehouse', 'purchase', 'items.product'])
            ->latest()
            ->get();

        return view('admin_panel.purchase.purchase_return.index', compact('returns'));
    }


    public function ReturnInvoice($id)
    {
        $purchase_return = PurchaseReturn::with(['vendor', 'warehouse', 'items.product'])
            ->findOrFail($id);
        return view('admin_panel.purchase.purchase_return.return_Invoice', compact('purchase_return'));
    }
}
