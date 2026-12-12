<?php

namespace App\Services;

use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use Illuminate\Validation\ValidationException;

/**
 * A one-line production plan may reuse the confirmed sale's recipe, but may
 * never pick the first product or substitute a different BOM on its own.
 */
class ProductionSaleSelection
{
    public function line(Sale $sale): SaleItem
    {
        if ($sale->status !== 'confirmed' || $sale->is_produced || $sale->production_order_id
            || $sale->productionOrders()->where('status', '!=', 'cancelled')->exists()) {
            throw ValidationException::withMessages([
                'sale_id' => 'Choose a confirmed sale that does not already have a production order.',
            ]);
        }

        $sale->loadMissing(['items.product', 'items.bom']);

        if ($sale->items->count() !== 1) {
            throw ValidationException::withMessages([
                'sale_id' => 'This shortcut supports one sale line. Use the per-line production workflow for a multi-line sale.',
            ]);
        }

        $line = $sale->items->sole();
        $product = $line->product;
        $bom = $line->bom;

        if (! $product || $product->type !== Product::TYPE_FINISHED_GOOD || ! $product->is_active
            || ! $bom || ! $bom->is_effective || (int) $bom->product_id !== (int) $line->product_id
            || (float) $line->qty < 1) {
            throw ValidationException::withMessages([
                'bom_id' => 'The sale line needs a finished carton with its own currently approved BOM before you can plan production.',
            ]);
        }

        return $line;
    }
}
