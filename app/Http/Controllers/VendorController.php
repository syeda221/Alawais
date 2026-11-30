<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\Vendor;
use Illuminate\Support\Facades\Auth;
use App\Models\VendorLedger;
use App\Models\VendorPayment;
use App\Models\VendorBilty;
use App\Models\Purchase;
use App\Models\Customer;
use App\Models\CustomerLedger;
use Illuminate\Support\Facades\DB;

class VendorController extends Controller
{
    // Show all vendors
    public function index() {
        $dualPartyNames = DB::table('customers')
            ->where('customer_type', 'Dual Party')
            ->orWhere('customer_id', 'LIKE', 'VC-%')
            ->pluck('customer_name')->toArray();
            
        $vendors = Vendor::whereNotIn('name', $dualPartyNames)->get();
        return view('admin_panel.vendors.index', compact('vendors'));
    }

    // Store or update vendor information
    public function store(Request $request)
    {
        $newOpeningBalance = (float)($request->input('opening_balance') ?? 0);

        if ($request->id) {
            $vendor = Vendor::findOrFail($request->id);
            $oldOpeningBalance = (float)($vendor->opening_balance ?? 0);

            $vendor->update([
                'name'            => $request->name,
                'phone'           => $request->phone,
                'address'         => $request->address,
                'opening_balance' => $newOpeningBalance,
            ]);

            // If opening balance changed, update vendor ledger entries
            if ($oldOpeningBalance != $newOpeningBalance) {
                $difference = $newOpeningBalance - $oldOpeningBalance;
                $ledgers = VendorLedger::where('vendor_id', $vendor->id)->orderBy('id', 'asc')->get();

                if ($ledgers->isNotEmpty()) {
                    foreach ($ledgers as $index => $ledger) {
                        $updateData = [];
                        if ($index === 0) {
                            $updateData['opening_balance'] = $newOpeningBalance;
                            $updateData['closing_balance'] = (float)$ledger->closing_balance + $difference;
                        } else {
                            $updateData['previous_balance'] = (float)$ledger->previous_balance + $difference;
                            $updateData['closing_balance'] = (float)$ledger->closing_balance + $difference;
                        }
                        $ledger->update($updateData);
                    }
                } else {
                    VendorLedger::create([
                        'vendor_id'        => $vendor->id,
                        'admin_or_user_id' => Auth::id(),
                        'opening_balance'  => $newOpeningBalance,
                        'closing_balance'  => $newOpeningBalance,
                        'previous_balance' => 0,
                    ]);
                }
            }
        } else {
            // Create a new vendor and ledger entry
            $vendor = Vendor::create([
                'name'            => $request->name,
                'phone'           => $request->phone,
                'address'         => $request->address,
                'opening_balance' => $newOpeningBalance,
            ]);

            // Create ledger entry
            VendorLedger::create([
                'vendor_id'        => $vendor->id,
                'admin_or_user_id' => Auth::id(),
                'opening_balance'  => $newOpeningBalance,
                'closing_balance'  => $newOpeningBalance,
                'previous_balance' => $request->previous_balance ?? 0,
            ]);
        }

        return back()->with('success', 'Saved Successfully');
    }

    // Soft delete vendor and related ledger entry
    public function delete($id) {
    // Find the vendor by id, along with the related ledger entry using the 'ledger' relationship
    $vendor = Vendor::with('ledger')->findOrFail($id);

    // The vendor's ledger will be automatically deleted due to cascading delete
    $vendor->delete(); // Soft delete vendor

    return back()->with('success', 'Deleted Successfully');
}


    // Show vendor ledger for the authenticated user
    public function vendors_ledger()
    {
        if (Auth::check()) {
            $userId = Auth::id();
            $VendorLedgers = VendorLedger::with('vendor')->get();

            return view('admin_panel.vendors.vendors_ledger', compact('VendorLedgers'));
        } else {
            return redirect()->back();
        }
    }

    // Show all vendor payments
    public function vendor_payments()
    {
        $userId = Auth::id();
        $payments = VendorPayment::with('vendor')
            ->where('admin_or_user_id', $userId)
            ->orderByDesc('payment_date')
            ->get();

        $vendors = Vendor::all();
        return view('admin_panel.vendors.vendor_payments', compact('payments', 'vendors'));
    }

    // Store vendor payment and update ledger
    public function store_vendor_payment(Request $request)
    {
        $request->validate([
            'vendor_id' => 'required|exists:vendors,id',
            'payment_date' => 'required|date',
            'amount' => 'required|numeric|min:0',
            'payment_method' => 'nullable|string',
            'note' => 'nullable|string',
            'adjustment_type' => 'required|in:plus,minus',
        ]);

        // Save the vendor payment
        VendorPayment::create([
            'vendor_id' => $request->vendor_id,
            'admin_or_user_id' => Auth::id(),
            'payment_date' => $request->payment_date,
            'amount' => $request->amount,
            'payment_method' => $request->payment_method,
            'note' => $request->note,
        ]);

        // Update vendor ledger
        $ledger = VendorLedger::where('vendor_id', $request->vendor_id)->first();
        if ($ledger) {
            $ledger->closing_balance += ($request->adjustment_type === 'minus' ? -1 : 1) * $request->amount;
            $ledger->save();
        }

        return redirect()->back()->with('success', 'Vendor payment recorded.');
    }
    public function printReceipt($id)
    {
        $payment = VendorPayment::with('vendor')->findOrFail($id);
        return view('admin_panel.vendors.payment_receipt', compact('payment'));
    }
    // Show all vendor bilties
    public function vendor_bilties()
    {
        $bilties = VendorBilty::with(['vendor', 'purchase'])->orderByDesc('id')->get();
        $vendors = Vendor::all();
        $purchases = Purchase::all();
        return view('admin_panel.vendors.vendor_bilties', compact('bilties', 'vendors', 'purchases'));
    }

    // Store vendor bilty information
    public function store_vendor_bilty(Request $request)
    {
        $request->validate([
            'vendor_id' => 'required|exists:vendors,id',
            'purchase_id' => 'nullable|exists:purchases,id',
            'bilty_no' => 'nullable|string',
            'vehicle_no' => 'nullable|string',
            'transporter_name' => 'nullable|string',
            'delivery_date' => 'nullable|date',
            'note' => 'nullable|string',
        ]);

        VendorBilty::create($request->all());

        return back()->with('success', 'Vendor bilty saved successfully.');
    }

    // Get vendor balance by vendor id
    public function getVendorBalance($id)
    {
        $ledger = VendorLedger::where('vendor_id', $id)->first();
        return response()->json([
            'closing_balance' => $ledger ? $ledger->closing_balance : 0
        ]);
    }

    public function convertToDual($id)
    {
        $vendor = Vendor::findOrFail($id);
        $vendorName = trim($vendor->name);

        // Check if customer with this exact name already exists
        $customer = Customer::where('customer_name', $vendorName)->first();

        if ($customer) {
            // Already exists as customer, ensure customer_type is 'Dual Party'
            $customer->update([
                'customer_type' => 'Dual Party',
            ]);
        } else {
            // Generate next VC- ID
            $latestId = 'VC-' . str_pad((Customer::max('id') ?? 0) + 1, 3, '0', STR_PAD_LEFT);

            $customer = Customer::create([
                'customer_id'     => $latestId,
                'customer_name'   => $vendorName,
                'mobile'          => $vendor->phone,
                'address'         => $vendor->address,
                'opening_balance' => 0,
                'customer_type'   => 'Dual Party',
                'status'          => 'active',
            ]);

            CustomerLedger::create([
                'customer_id'      => $customer->id,
                'admin_or_user_id' => Auth::id(),
                'opening_balance'  => 0,
                'closing_balance'  => 0,
                'previous_balance' => 0,
            ]);
        }

        return redirect()->route('dual.party.create')->with('success', "Vendor '{$vendorName}' successfully converted to Dual Party (Customer & Vendor)!");
    }
}
