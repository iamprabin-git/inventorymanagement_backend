<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\Sale;
use App\Models\Service;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SaleController extends Controller
{
    public function index(Request $request)
    {
        $q = Sale::query()->with('user:id,name')->withCount('items')->orderByDesc('sale_date')->orderByDesc('id');

        if ($request->filled('from')) {
            $q->whereDate('sale_date', '>=', $request->date('from'));
        }
        if ($request->filled('to')) {
            $q->whereDate('sale_date', '<=', $request->date('to'));
        }

        $perPage = min(100, max(1, (int) $request->get('per_page', 20)));

        return $q->paginate($perPage);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'customer_name' => ['nullable', 'string', 'max:255'],
            'customer_phone' => ['nullable', 'string', 'max:64'],
            'sale_date' => ['required', 'date'],
            'tax_amount' => ['numeric', 'min:0'],
            'notes' => ['nullable', 'string'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.type' => ['required', 'in:product,service'],
            'items.*.id' => ['required', 'integer', 'min:1'],
            'items.*.quantity' => ['required', 'integer', 'min:1'],
        ]);

        return DB::transaction(function () use ($data, $request) {
            $subtotal = 0;
            $lines = [];

            foreach ($data['items'] as $row) {
                if ($row['type'] === 'product') {
                    $product = Product::lockForUpdate()->findOrFail($row['id']);
                    if (! $product->is_active) {
                        throw ValidationException::withMessages([
                            'items' => ["Product {$product->name} is inactive."],
                        ]);
                    }
                    if ($product->stock_quantity < $row['quantity']) {
                        throw ValidationException::withMessages([
                            'items' => ["Insufficient stock for {$product->name}. Available: {$product->stock_quantity}."],
                        ]);
                    }
                    $unit = (float) $product->unit_price;
                    $lineTotal = round($unit * $row['quantity'], 2);
                    $costSnap = (float) $product->cost_price;
                    $subtotal += $lineTotal;
                    $lines[] = [
                        'product_id' => $product->id,
                        'service_id' => null,
                        'quantity' => $row['quantity'],
                        'unit_price' => $unit,
                        'line_total' => $lineTotal,
                        'unit_cost_snapshot' => $costSnap,
                    ];
                } else {
                    $service = Service::lockForUpdate()->findOrFail($row['id']);
                    if (! $service->is_active) {
                        throw ValidationException::withMessages([
                            'items' => ["Service {$service->name} is inactive."],
                        ]);
                    }
                    $unit = (float) $service->unit_price;
                    $lineTotal = round($unit * $row['quantity'], 2);
                    $subtotal += $lineTotal;
                    $lines[] = [
                        'product_id' => null,
                        'service_id' => $service->id,
                        'quantity' => $row['quantity'],
                        'unit_price' => $unit,
                        'line_total' => $lineTotal,
                        'unit_cost_snapshot' => null,
                    ];
                }
            }

            $tax = (float) ($data['tax_amount'] ?? 0);
            $total = round($subtotal + $tax, 2);

            $invoiceNo = $this->nextInvoiceNo();

            $sale = Sale::create([
                'invoice_no' => $invoiceNo,
                'customer_name' => $data['customer_name'] ?? null,
                'customer_phone' => $data['customer_phone'] ?? null,
                'sale_date' => $data['sale_date'],
                'subtotal' => $subtotal,
                'tax_amount' => $tax,
                'total' => $total,
                'notes' => $data['notes'] ?? null,
                'user_id' => $request->user()->id,
            ]);

            foreach ($lines as $line) {
                $item = $sale->items()->create($line);
                if ($item->product_id) {
                    Product::whereKey($item->product_id)->decrement('stock_quantity', $item->quantity);
                }
            }

            return response()->json($sale->load('items.product', 'items.service'), 201);
        });
    }

    public function show(Sale $sale)
    {
        return $sale->load(['items.product', 'items.service', 'user:id,name']);
    }

    private function nextInvoiceNo(): string
    {
        $prefix = 'INV-'.now()->format('Ymd').'-';
        $last = Sale::where('invoice_no', 'like', $prefix.'%')->orderByDesc('id')->value('invoice_no');
        $seq = 1;
        if ($last && preg_match('/-(\d+)$/', $last, $m)) {
            $seq = (int) $m[1] + 1;
        }

        return $prefix.str_pad((string) $seq, 4, '0', STR_PAD_LEFT);
    }
}
