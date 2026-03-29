<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\Sale;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ReportController extends Controller
{
    public function summary(Request $request)
    {
        $from = $request->date('from') ?? now()->startOfMonth();
        $to = $request->date('to') ?? now()->endOfDay();

        $salesCount = Sale::whereBetween('sale_date', [$from, $to])->count();
        $salesTotal = (float) Sale::whereBetween('sale_date', [$from, $to])->sum('total');

        $purchaseCount = Purchase::whereBetween('purchase_date', [$from, $to])->count();
        $purchaseTotal = (float) Purchase::whereBetween('purchase_date', [$from, $to])->sum('total');

        $productCount = Product::where('is_active', true)->count();
        $lowStock = Product::whereColumn('stock_quantity', '<=', 'low_stock_threshold')
            ->where('is_active', true)
            ->orderBy('stock_quantity')
            ->limit(10)
            ->get(['id', 'sku', 'name', 'stock_quantity', 'low_stock_threshold']);

        return response()->json([
            'period' => ['from' => $from->toDateString(), 'to' => $to->toDateString()],
            'sales' => ['count' => $salesCount, 'total' => $salesTotal],
            'purchases' => ['count' => $purchaseCount, 'total' => $purchaseTotal],
            'inventory' => [
                'active_products' => $productCount,
                'low_stock_items' => $lowStock,
            ],
        ]);
    }

    public function financial(Request $request)
    {
        $from = $request->date('from') ?? now()->startOfMonth();
        $to = $request->date('to') ?? now()->endOfDay();

        $revenue = (float) Sale::whereBetween('sale_date', [$from, $to])->sum('total');

        $purchaseSpend = (float) Purchase::whereBetween('purchase_date', [$from, $to])->sum('total');

        $cogs = (float) DB::table('sale_items')
            ->join('sales', 'sale_items.sale_id', '=', 'sales.id')
            ->whereBetween('sales.sale_date', [$from->toDateString(), $to->toDateString()])
            ->whereNotNull('sale_items.product_id')
            ->sum(DB::raw('sale_items.quantity * COALESCE(sale_items.unit_cost_snapshot, 0)'));

        $grossProfit = round($revenue - $cogs, 2);
        $netAfterPurchases = round($revenue - $purchaseSpend, 2);

        return response()->json([
            'period' => ['from' => $from->toDateString(), 'to' => $to->toDateString()],
            'revenue' => $revenue,
            'cost_of_goods_sold' => round($cogs, 2),
            'gross_profit' => $grossProfit,
            'purchase_spend' => $purchaseSpend,
            'revenue_minus_purchase_spend' => $netAfterPurchases,
        ]);
    }

    public function inventoryValuation()
    {
        $rows = Product::where('is_active', true)->get(['id', 'sku', 'name', 'stock_quantity', 'cost_price']);
        $total = 0;
        foreach ($rows as $p) {
            $total += (float) $p->cost_price * (int) $p->stock_quantity;
        }

        return response()->json([
            'total_valuation' => round($total, 2),
            'lines' => $rows->map(fn ($p) => [
                'product_id' => $p->id,
                'sku' => $p->sku,
                'name' => $p->name,
                'quantity' => $p->stock_quantity,
                'cost_price' => (float) $p->cost_price,
                'line_value' => round((float) $p->cost_price * (int) $p->stock_quantity, 2),
            ]),
        ]);
    }
}
