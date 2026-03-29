<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\Purchase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PurchaseController extends Controller
{
    public function index(Request $request)
    {
        $q = Purchase::query()->with('user:id,name')->withCount('items')->orderByDesc('purchase_date')->orderByDesc('id');

        if ($request->filled('from')) {
            $q->whereDate('purchase_date', '>=', $request->date('from'));
        }
        if ($request->filled('to')) {
            $q->whereDate('purchase_date', '<=', $request->date('to'));
        }

        $perPage = min(100, max(1, (int) $request->get('per_page', 20)));

        return $q->paginate($perPage);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'supplier_name' => ['required', 'string', 'max:255'],
            'reference' => ['nullable', 'string', 'max:64'],
            'purchase_date' => ['required', 'date'],
            'notes' => ['nullable', 'string'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', 'integer', 'exists:products,id'],
            'items.*.quantity' => ['required', 'integer', 'min:1'],
            'items.*.unit_cost' => ['required', 'numeric', 'min:0'],
        ]);

        return DB::transaction(function () use ($data, $request) {
            $subtotal = 0;
            $lines = [];

            foreach ($data['items'] as $row) {
                $product = Product::lockForUpdate()->findOrFail($row['product_id']);
                $lineTotal = round((float) $row['unit_cost'] * $row['quantity'], 2);
                $subtotal += $lineTotal;
                $lines[] = [
                    'product_id' => $product->id,
                    'quantity' => $row['quantity'],
                    'unit_cost' => $row['unit_cost'],
                    'line_total' => $lineTotal,
                ];
            }

            $total = round($subtotal, 2);

            $purchase = Purchase::create([
                'reference' => $data['reference'] ?? null,
                'supplier_name' => $data['supplier_name'],
                'purchase_date' => $data['purchase_date'],
                'subtotal' => $subtotal,
                'total' => $total,
                'notes' => $data['notes'] ?? null,
                'user_id' => $request->user()->id,
            ]);

            foreach ($lines as $line) {
                $purchase->items()->create($line);
                Product::whereKey($line['product_id'])->increment('stock_quantity', $line['quantity']);
                Product::whereKey($line['product_id'])->update([
                    'cost_price' => $line['unit_cost'],
                ]);
            }

            return response()->json($purchase->load('items.product'), 201);
        });
    }

    public function show(Purchase $purchase)
    {
        return $purchase->load(['items.product', 'user:id,name']);
    }
}
