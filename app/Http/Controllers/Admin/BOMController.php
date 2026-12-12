<?php
// app/Http/Controllers/Admin/BOMController.php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\BOM;
use App\Models\BOMItem;
use App\Models\Currency;
use App\Models\Product;
use App\Models\Category;
use App\Models\Setting;
use App\Models\PurchaseItem;
use App\Models\BoardProfile;
use App\Services\CartonSpecificationService;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class BOMController extends Controller
{
    /**
     * Display a listing of BOMs.
     */
    public function index(Request $request)
    {
        // Keep this page fully server-driven. Mixing DataTables client
        // pagination with Laravel pagination caused duplicated paging/search
        // behaviour and made the status cards reflect only the current page.
        $statsQuery = BOM::query();

        $stats = [
            'total' => (clone $statsQuery)->count(),
            'active' => (clone $statsQuery)->where('status', 'active')->count(),
            'draft' => (clone $statsQuery)->where('status', 'draft')->count(),
            'archived' => (clone $statsQuery)->where('status', 'archived')->count(),
            'locked' => (clone $statsQuery)->whereNotNull('locked_at')->count(),
        ];

        $query = BOM::query()
            ->with([
                'product:id,name,unit',
                'createdBy:id,name',
                'items.material:id,name',
            ]);

        $status = strtolower((string) $request->input('status', 'all'));
        if (in_array($status, ['draft', 'active', 'archived'], true)) {
            $query->where('status', $status);
        }

        $search = trim((string) $request->input('search', ''));
        if ($search !== '') {
            $query->where(function ($builder) use ($search) {
                $builder
                    ->where('code', 'like', '%' . $search . '%')
                    ->orWhere('name', 'like', '%' . $search . '%')
                    ->orWhereHas('product', function ($productQuery) use ($search) {
                        $productQuery->where('name', 'like', '%' . $search . '%');
                    });
            });
        }

        match ((string) $request->input('sort', 'latest')) {
            'oldest' => $query->oldest('created_at'),
            'name' => $query->orderBy('name')->orderByDesc('id'),
            'rate_high' => $query->orderByDesc('selling_price_afn')->orderByDesc('id'),
            'rate_low' => $query->orderBy('selling_price_afn')->orderByDesc('id'),
            default => $query->latest('updated_at'),
        };

        $perPage = (int) $request->input('per_page', 15);
        if (! in_array($perPage, [15, 30, 50], true)) {
            $perPage = 15;
        }

        $boms = $query
            ->paginate($perPage)
            ->withQueryString();

        return view('admin.bom.index', compact('boms', 'stats'));
    }
    /**
     * Show the form for creating a new BOM.
     */
    public function create()
    {
        $products = Product::finishedGoods()
            ->where('is_active', true)
            ->get();

        // ─── FIX: Get materials with purchase currency information ───
        $materials = Product::rawMaterials()
            ->where('is_active', true)
            ->with(['category'])
            ->get()
            ->map(function($material) {
                // Get the latest purchase for this material to determine currency
                $latestPurchaseItem = $material->purchaseItems()
                    ->whereHas('purchase', function($q) {
                        $q->where('status', 'arrived');
                    })
                    ->with(['purchase.currency'])
                    ->latest('id')
                    ->first();

                if ($latestPurchaseItem && $latestPurchaseItem->purchase) {
                    $material->purchase_currency = $latestPurchaseItem->purchase->currency->code ?? 'AFN';
                    $material->purchase_currency_id = $this->resolveCurrencyId(
                        $latestPurchaseItem->purchase->currency_id ?? null,
                        $material->purchase_currency
                    );
                } else {
                    // Default to AFN if no purchase exists
                    $material->purchase_currency = 'AFN';
                    $material->purchase_currency_id = null;
                }

                return $material;
            });

        $categories = Category::where('is_active', true)->get();

        // Quick BOM Builder reference data. The advanced editor below still
        // uses the same products/materials, while normal users only choose
        // dimensions + a reusable board profile + printing.
        $boardProfiles = BoardProfile::active()
            ->with('layers.material')
            ->orderBy('name')
            ->get();

        $simpleBomOptions = [
            'box_styles' => collect((array) config('carton.box_styles', []))
                ->map(fn ($option, $key) => [
                    'value' => (string) $key,
                    'label' => is_array($option) ? ($option['label'] ?? (string) $key) : (string) $option,
                ])->values(),
            'printing' => collect((array) config('carton.printing', []))
                ->map(fn ($option, $key) => [
                    'value' => (string) $key,
                    'label' => is_array($option) ? ($option['label'] ?? (string) $key) : (string) $option,
                    'print_cost_afn' => is_array($option) ? (float) ($option['print_cost_afn'] ?? 0) : 0,
                ])->values(),
            'units' => array_keys((array) config('carton.length_units', ['mm' => 1])),
            'default_box_style' => config('carton.default_box_style', 'RSC'),
            'default_wastage_percentage' => (float) config('carton.default_wastage_percentage', 5),
            'standard_work_percentage' => 40.0,
        ];

        // Get system currency
        $defaultCurrency = Currency::where('is_default', 1)->first();
        $afnCurrency = Currency::where('code', 'AFN')->first();
        $usdCurrency = Currency::where('code', 'USD')->first();

        $currencySymbol = $defaultCurrency ? $defaultCurrency->symbol : '؋';
        $exchangeRate = 1;

        if ($afnCurrency && $usdCurrency && $usdCurrency->exchange_rate > 0) {
            $exchangeRate = $afnCurrency->exchange_rate / $usdCurrency->exchange_rate;
        } else {
            $exchangeRate = 85; // Default fallback
        }

        return view('admin.bom.create', compact(
            'products',
            'materials',
            'categories',
            'boardProfiles',
            'simpleBomOptions',
            'currencySymbol',
            'exchangeRate',
            'defaultCurrency',
            'afnCurrency',
            'usdCurrency'
        ));
    }

    /**
     * Preview one or more simple carton sizes without persisting anything.
     */
    public function simplePreview(Request $request, CartonSpecificationService $specification)
    {
        $validated = $this->validateSimpleBomRequest($request);
        $exchangeRate = max((float) ($validated['exchange_rate'] ?? $this->getDefaultExchangeRate()), 0.000001);

        try {
            $previews = collect($validated['sizes'])->map(function (array $size) use ($validated, $specification, $exchangeRate) {
                $result = $specification->calculate($this->simpleSpecPayload($validated, $size), $exchangeRate);

                return $this->simplePreviewPayload($result, $size);
            })->values();

            return response()->json([
                'success' => true,
                'data' => [
                    'previews' => $previews,
                    'count' => $previews->count(),
                ],
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * Create one technical BOM per submitted size using the canonical carton
     * specification engine. This is the normal/client-facing BOM workflow.
     */
    public function simpleStore(Request $request, CartonSpecificationService $specification)
    {
        $validated = $this->validateSimpleBomRequest($request);
        $exchangeRate = max((float) ($validated['exchange_rate'] ?? $this->getDefaultExchangeRate()), 0.000001);

        try {
            $created = DB::transaction(function () use ($validated, $exchangeRate, $specification) {
                return collect($validated['sizes'])->map(function (array $size) use ($validated, $exchangeRate, $specification) {
                    $result = $specification->calculate($this->simpleSpecPayload($validated, $size), $exchangeRate);

                    if ((bool) ($result['physical']['has_missing_landed_cost'] ?? false)) {
                        throw new \RuntimeException(
                            'One or more board/adhesive materials do not have a valid arrived landed cost. '
                            . 'Add the material to inventory before saving this BOM.'
                        );
                    }

                    $bom = $specification->persistTechnicalBom(
                        $result,
                        (int) $validated['product_id'],
                        Auth::id(),
                        asDraft: true
                    );

                    if (! empty($size['name'])) {
                        $bom->forceFill(['name' => trim((string) $size['name'])])->saveQuietly();
                    }

                    return [
                        'id' => (int) $bom->id,
                        'code' => $bom->code,
                        'name' => $bom->name,
                        'status' => $bom->status,
                        'url' => route('bom.show', $bom),
                        'selling_price_afn' => round((float) $result['commercial']['selling_price_afn_per_unit'], 2),
                    ];
                })->values()->all();
            });

            if ($request->expectsJson() || $request->ajax()) {
                return response()->json([
                    'success' => true,
                    'message' => count($created) === 1
                        ? 'BOM draft saved. Review and approve it before use.'
                        : count($created) . ' BOM drafts saved. Review and approve them before use.',
                    'data' => ['boms' => $created],
                ]);
            }

            return redirect()
                ->route(count($created) === 1 ? 'bom.show' : 'bom.index', count($created) === 1 ? [$created[0]['id']] : [])
                ->with('success', count($created) === 1
                    ? 'BOM draft saved. Review and approve it before use.'
                    : count($created) . ' BOM drafts saved. Review and approve them before use.');
        } catch (\Throwable $e) {
            Log::error('Simple BOM builder failed', [
                'user_id' => Auth::id(),
                'error' => $e->getMessage(),
            ]);

            if ($request->expectsJson() || $request->ajax()) {
                return response()->json([
                    'success' => false,
                    'message' => $e->getMessage(),
                ], 422);
            }

            return back()->withInput()->with('error', $e->getMessage());
        }
    }

    private function validateSimpleBomRequest(Request $request): array
    {
        $validated = $request->validate([
            'product_id' => 'required|exists:products,id',
            'ply' => 'nullable|integer|min:1|max:20',
            'board_profile_id' => 'required|exists:board_profiles,id',
            'box_style' => 'required|string|max:20',
            'dimension_unit' => 'required|string|in:inch,in,cm,mm',
            'printing_option' => 'required|string|max:40',
            'print_cost_afn' => 'nullable|numeric|min:0',
            'wastage_percentage' => 'nullable|numeric|min:0|max:100',
            'work_percentage' => 'nullable|numeric|min:0|max:100',
            'profit_margin_percentage' => 'nullable|numeric|min:0|max:1000',
            'exchange_rate' => 'nullable|numeric|min:0.0001',
            'sizes' => 'required|array|min:1|max:25',
            'sizes.*.name' => 'nullable|string|max:255',
            'sizes.*.length' => 'required|numeric|gt:0',
            'sizes.*.width' => 'required|numeric|gt:0',
            'sizes.*.height' => 'required|numeric|gt:0',
        ]);

        if (! Product::finishedGoods()->where('is_active', true)->whereKey($validated['product_id'])->exists()) {
            throw ValidationException::withMessages(['product_id' => 'Select an active finished product.']);
        }
        if (isset($validated['ply']) && ! BoardProfile::active()->whereKey($validated['board_profile_id'])->where('ply', $validated['ply'])->exists()) {
            throw ValidationException::withMessages(['board_profile_id' => 'Select a board preset that matches the chosen ply.']);
        }

        return $validated;
    }

    private function simpleSpecPayload(array $validated, array $size): array
    {
        return [
            'box_style' => $validated['box_style'],
            'length' => $size['length'],
            'width' => $size['width'],
            'height' => $size['height'],
            'dimension_unit' => $validated['dimension_unit'],
            'board_profile_id' => $validated['board_profile_id'],
            'printing_option' => $validated['printing_option'],
            'print_cost_afn' => $validated['print_cost_afn'] ?? null,
            'quantity' => 1,
            'wastage_percentage' => $validated['wastage_percentage'] ?? null,
            'work_percentage' => $validated['work_percentage'] ?? 40,
            'profit_margin_percentage' => $validated['profit_margin_percentage'] ?? 0,
        ];
    }

    private function simplePreviewPayload(array $result, array $size): array
    {
        return [
            'name' => $size['name'] ?? null,
            'dimensions' => [
                'length' => (float) $result['spec']['length'],
                'width' => (float) $result['spec']['width'],
                'height' => (float) $result['spec']['height'],
                'unit' => $result['spec']['dimension_unit'],
                'reel_length_inch' => (float) $result['spec']['reel_length_inch'],
                'reel_height_inch' => (float) $result['spec']['reel_height_inch'],
            ],
            'profile' => [
                'name' => $result['profile']['name'] ?? null,
                'ply' => (int) $result['spec']['ply'],
                'flute_type' => $result['spec']['flute_type'],
            ],
            'material_kg_per_unit' => round((float) $result['paper']['physical_kg_per_unit'], 6),
            'adhesive_kg_per_unit' => round((float) $result['adhesive']['kg_per_unit'], 6),
            'physical_material_cost_afn' => round((float) $result['physical']['material_cost_afn_per_unit'], 2),
            'paper_basis_afn' => round((float) $result['commercial']['paper_basis_afn_per_unit'], 2),
            'standard_work_profit_afn' => round((float) $result['commercial']['work_profit_afn_per_unit'], 2),
            'print_cost_afn' => round((float) $result['commercial']['print_cost_afn_per_unit'], 2),
            'standard_rate_afn' => round((float) $result['commercial']['selling_price_afn_per_unit'], 2),
            'work_percentage' => round((float) $result['commercial']['work_percentage'], 2),
            'has_missing_landed_cost' => (bool) $result['physical']['has_missing_landed_cost'],
            'has_shortage' => (bool) $result['shortages']['has_shortage'],
            'rows' => collect($result['rows'])->map(fn (array $row) => [
                'material_name' => $row['material_name'],
                'component_type' => $row['component_type'],
                'gsm' => $row['paper_gsm'],
                'kg_per_unit' => round((float) $row['kg_with_wastage'], 6),
                'landed_cost_afn' => round((float) $row['cost_per_unit_afn'], 4),
            ])->values(),
        ];
    }

    /**
     * Display the existing BOM cost calculator.
     */
    public function calculator()
    {
        $boms = BOM::with('product')->latest()->get();
        $defaultCurrency = Currency::where('is_default', 1)->first();
        $currencySymbol = $defaultCurrency?->symbol ?? '؋';
        $currencyCode = $defaultCurrency?->code ?? 'AFN';

        return view('admin.bom.calculator', compact('boms', 'currencySymbol', 'currencyCode'));
    }

    /**
     * Get material cost and batch breakdown with currency info
     */

    // app/Http/Controllers/Admin/BOMController.php

    /**
     * Calculate BOM costs (AJAX endpoint for the calculate button)
     */
    public function calculate(Request $request)
    {
        try {
            $bom = BOM::with(['items.material.category'])->findOrFail($request->bom_id);
            $quantity = max((float) ($request->quantity ?? 1), 0.000001);
            $exchangeRate = max(
                (float) ($request->exchange_rate ?? $bom->exchange_rate ?? $this->getDefaultExchangeRate()),
                0.000001
            );

            $requirements = [];
            $rowNetRates = [];
            $hasShortage = false;

            $baseMaterialUsd = 0.0;
            $physicalMaterialUsd = 0.0;
            $standardWorkAfn = 0.0;
            $printAfn = 0.0;

            foreach ($bom->items as $item) {
                $basePerUnit = $item->calculateStockRequirement(1, false);
                $withWastePerUnit = $item->calculateStockRequirement(1, true);
                $totalRequired = $withWastePerUnit * $quantity;

                $costPerUnitUsd = (float) ($item->cost_per_unit_usd ?? 0);
                if ($costPerUnitUsd <= 0) {
                    $latest = app(\App\Services\BOMCostingService::class)
                        ->latestInventoryCost((int) $item->material_id, $exchangeRate, true);
                    $costPerUnitUsd = (float) ($latest['cost_usd'] ?? 0);
                }

                $lineBaseUsdPerUnit = $basePerUnit * $costPerUnitUsd;
                $linePhysicalUsdPerUnit = $withWastePerUnit * $costPerUnitUsd;
                $workPercentage = (float) ($item->work_percentage ?? $bom->work_percentage ?? 40);
                // Adhesive/mixing rows are physical material cost only: no
                // commercial Standard Work / Profit and no print component.
                // Explicit apply_work_percentage flags on technical rows take
                // precedence over the legacy inference.
                $lineWorkAfnPerUnit = $item->appliesWorkProfit()
                    ? ($lineBaseUsdPerUnit * $exchangeRate) * ($workPercentage / 100)
                    : 0.0;
                $printCostAfnPerUnit = $item->isAdhesiveComponent() ? 0.0 : (float) ($item->print ?? 0);
                $rowNetRate = ($lineBaseUsdPerUnit * $exchangeRate)
                    + $lineWorkAfnPerUnit
                    + $printCostAfnPerUnit;

                $baseMaterialUsd += $lineBaseUsdPerUnit * $quantity;
                $physicalMaterialUsd += $linePhysicalUsdPerUnit * $quantity;
                $standardWorkAfn += $lineWorkAfnPerUnit * $quantity;
                $printAfn += $printCostAfnPerUnit * $quantity;

                $materialIsRoll = (bool) ($item->material?->is_roll_based ?? false);
                $availableStock = $materialIsRoll
                    ? (float) ($item->material?->current_stock_kg ?? 0)
                    : (float) ($item->material?->current_stock ?? 0);
                $shortage = max(0, $totalRequired - $availableStock);
                $hasShortage = $hasShortage || $shortage > 0.000001;

                $reelLength = null;
                $reelHeight = null;
                if ($item->formula_type === 'carton_3d') {
                    $length = (float) ($item->length_inch ?? 0);
                    $width = (float) ($item->width_inch ?? 0);
                    $height = (float) ($item->height_inch ?? 0);
                    $reelLength = (($length + $width) * 2) + 4;
                    $reelHeight = $width + $height + 1;
                }

                $rowNetRates[] = [
                    'material_name' => $item->material?->name ?? 'Unknown',
                    'reel_length' => $reelLength,
                    'reel_height' => $reelHeight,
                    'paper_rate' => $lineBaseUsdPerUnit * $exchangeRate,
                    'paper_rate_by_layers' => $lineBaseUsdPerUnit * $exchangeRate,
                    'work_amount' => $lineWorkAfnPerUnit,
                    'row_net_rate' => $rowNetRate,
                    'gsm' => (float) ($item->paper_gsm ?? 0),
                    'per_gram_rate' => $costPerUnitUsd * $exchangeRate,
                    'multiplication_layer' => (float) ($item->multiplication_layer ?? 1),
                    'print_cost' => $printCostAfnPerUnit,
                    'constant' => (float) ($item->formula_constant ?? 1550000),
                    'work_percentage' => $workPercentage,
                ];

                $requirements[] = [
                    'material_id' => $item->material_id,
                    'material_name' => $item->material?->name ?? 'Unknown',
                    'category' => $item->material?->category?->name ?? 'Uncategorized',
                    'total_required' => $totalRequired,
                    'unit' => $materialIsRoll ? 'kg' : ($item->unit ?? 'unit'),
                    'cost_per_unit_usd' => $costPerUnitUsd,
                    'cost_per_unit_afn' => $costPerUnitUsd * $exchangeRate,
                    'total_cost_usd' => $linePhysicalUsdPerUnit * $quantity,
                    'total_cost_afn' => $linePhysicalUsdPerUnit * $quantity * $exchangeRate,
                    'available_stock' => $availableStock,
                    'shortage' => $shortage,
                    'is_available' => $shortage <= 0.000001,
                    'purchase_currency' => $item->purchase_currency ?? 'USD',
                    'row_net_rate' => $rowNetRate,
                ];
            }

            $physicalMaterialAfn = $physicalMaterialUsd * $exchangeRate;
            $commercialBaseAfn = ($baseMaterialUsd * $exchangeRate) + $standardWorkAfn + $printAfn;
            $profitMargin = max((float) ($bom->profit_margin_percentage ?? 0), 0);
            $sellingPriceAfn = $commercialBaseAfn * (1 + ($profitMargin / 100));
            $sellingPriceUsd = $sellingPriceAfn / $exchangeRate;
            $profitAfn = $sellingPriceAfn - $physicalMaterialAfn;

            return response()->json([
                'success' => true,
                'requirements' => $requirements,
                'has_shortage' => $hasShortage,
                'row_net_rates' => $rowNetRates,
                'total_carton_net_rate' => $commercialBaseAfn / $quantity,
                'reel_length' => $rowNetRates[0]['reel_length'] ?? null,
                'reel_height' => $rowNetRates[0]['reel_height'] ?? null,
                'summary' => [
                    'material_cost_usd' => $physicalMaterialUsd,
                    'material_cost_afn' => $physicalMaterialAfn,
                    'base_material_cost_usd' => $baseMaterialUsd,
                    'base_material_cost_afn' => $baseMaterialUsd * $exchangeRate,
                    'wastage_cost_usd' => max($physicalMaterialUsd - $baseMaterialUsd, 0),
                    'wastage_cost_afn' => max(($physicalMaterialUsd - $baseMaterialUsd) * $exchangeRate, 0),
                    'work_cost_usd' => $standardWorkAfn / $exchangeRate,
                    'work_cost_afn' => $standardWorkAfn,
                    'print_cost_afn' => $printAfn,
                    'commercial_base_afn' => $commercialBaseAfn,
                    'total_cost_usd' => $physicalMaterialUsd,
                    'total_cost_afn' => $physicalMaterialAfn,
                    'selling_price_usd' => $sellingPriceUsd,
                    'selling_price_afn' => $sellingPriceAfn,
                    'profit_usd' => $profitAfn / $exchangeRate,
                    'profit_afn' => $profitAfn,
                    'profit_margin_percentage' => $profitMargin,
                    'work_percentage' => $bom->work_percentage ?? 40,
                    'exchange_rate' => $exchangeRate,
                    'cost_per_unit_usd' => $physicalMaterialUsd / $quantity,
                    'cost_per_unit_afn' => $physicalMaterialAfn / $quantity,
                    'carton_net_rate' => $commercialBaseAfn / $quantity,
                    'row_count' => count($rowNetRates),
                ],
            ]);
        } catch (\Throwable $e) {
            Log::error('BOM calculation failed', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
                'request' => $request->all(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Error calculating BOM: ' . $e->getMessage(),
            ], 500);
        }
    }

    public function getMaterialCost($materialId)
    {
        try {
            $material = Product::with('category')->find($materialId);

            if (! $material) {
                return response()->json([
                    'success' => false,
                    'message' => 'Material not found',
                ], 404);
            }

            if (! $material->isRawMaterial()) {
                return response()->json([
                    'success' => false,
                    'message' => 'This product is not a raw material',
                ], 422);
            }

            $exchangeRate = $this->getDefaultExchangeRate();
            $costing = app(\App\Services\BOMCostingService::class);

            $purchaseItems = PurchaseItem::query()
                ->where('product_id', $material->id)
                ->whereHas('purchase', fn ($q) => $q->where('status', 'arrived'))
                ->with(['purchase.currency'])
                ->get()
                ->filter(fn (PurchaseItem $item) => $item->availableInventoryQuantity() > 0)
                ->sortByDesc(function (PurchaseItem $item) {
                    $date = $item->purchase?->arrival_date
                        ?? $item->purchase?->purchase_date
                        ?? $item->created_at;

                    return sprintf(
                        '%010d-%020d',
                        $date ? $date->getTimestamp() : 0,
                        (int) $item->id
                    );
                })
                ->values();

            $latest = $costing->latestInventoryCost((int) $material->id, $exchangeRate, false);
            $latestCostUsd = (float) ($latest['cost_usd'] ?? 0);
            $latestCostAfn = (float) ($latest['cost_afn'] ?? 0);
            $basisUnit = $latest['basis_unit']
                ?? ($material->is_roll_based ? 'kg' : ($material->unit ?: 'unit'));

            $batchDetails = [];
            $totalCostUsd = 0.0;
            $totalBasisQty = 0.0;

            foreach ($purchaseItems as $item) {
                $basisQty = $item->availableInventoryQuantity();
                $costUsd = $item->landedCostPerInventoryUnitUsd();

                $totalBasisQty += $basisQty;
                $totalCostUsd += $basisQty * $costUsd;

                $batchDetails[] = [
                    'id' => $item->id,
                    'batch_no' => $item->batch_no ?? 'N/A',
                    'purchase_no' => $item->purchase?->purchase_no ?? 'N/A',
                    'purchase_date' => $item->purchase?->arrival_date
                        ?? $item->purchase?->purchase_date
                        ?? $item->created_at,
                    'qty_available' => $basisQty,
                    'stock_qty_available' => (float) ($item->qty_available ?? 0),
                    'cost_basis_unit' => $item->inventoryCostBasisUnit(),
                    'cost_per_unit' => $costUsd,
                    'cost_per_unit_usd' => $costUsd,
                    'cost_per_unit_afn' => $costUsd * $exchangeRate,
                    'total_cost' => $basisQty * $costUsd,
                    'currency' => 'USD',
                    'purchase_currency' => $item->purchase?->currency?->code ?? 'USD',
                    'is_latest' => (int) $item->id === (int) ($latest['purchase_item_id'] ?? 0),
                ];
            }

            $weightedAvgCost = $totalBasisQty > 0
                ? $totalCostUsd / $totalBasisQty
                : 0.0;

            $purchaseCurrency = $latest['purchase_currency'] ?? 'AFN';
            $currencySymbol = Setting::first()?->currency ?? '؋';

            return response()->json([
                'success' => true,
                'data' => [
                    'id' => $material->id,
                    'name' => $material->name,
                    'unit' => $basisUnit,
                    'stock_unit' => $material->unit,
                    'cost_basis_unit' => $basisUnit,
                    'current_stock' => $material->is_roll_based
                        ? (float) $material->current_stock_kg
                        : (float) $material->current_stock,
                    'latest_cost' => $latestCostUsd,
                    'latest_cost_usd' => $latestCostUsd,
                    'latest_cost_afn' => $latestCostAfn,
                    'weighted_avg_cost' => $weightedAvgCost,
                    'purchase_currency' => $purchaseCurrency,
                    'purchase_currency_id' => $this->resolveCurrencyId(
                        $latest['purchase_currency_id'] ?? null,
                        $purchaseCurrency
                    ),
                    'exchange_rate' => $exchangeRate,
                    'batch_breakdown' => [
                        'batches' => $batchDetails,
                        'total_qty' => $totalBasisQty,
                        'total_cost' => $totalCostUsd,
                        'weighted_avg' => $weightedAvgCost,
                        'latest_cost' => $latestCostUsd,
                        'latest_cost_usd' => $latestCostUsd,
                        'latest_cost_afn' => $latestCostAfn,
                        'purchase_currency' => $purchaseCurrency,
                        'cost_basis_unit' => $basisUnit,
                    ],
                    'suggested_cost' => $latestCostUsd > 0 ? $latestCostUsd : $weightedAvgCost,
                    'category' => $material->category?->name ?? 'Uncategorized',
                    'currency_symbol' => $currencySymbol,
                    'latest_batch_date' => $latest['purchase_date'] ?? null,
                    'latest_batch_no' => $latest['batch_no'] ?? null,
                ],
            ]);
        } catch (\Throwable $e) {
            Log::error('Error in getMaterialCost', [
                'material_id' => $materialId,
                'message' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Error fetching material cost: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Store a newly created BOM in storage.
     */
    public function store(Request $request)
    {
        Log::info('BOM Store - Request Data', [
            'all' => $request->all(),
            'items_count' => count($request->items ?? []),
            'has_items' => $request->has('items'),
        ]);

        // Legacy purchases may reference currency ids that no longer exist after
        // the currencies table was re-seeded. Normalise those references to the
        // current row for the submitted currency code before validating.
        $this->normalizeItemCurrencyReferences($request);

        $request->validate([
            'name' => 'required|string|max:255',
            'product_id' => 'required|exists:products,id',
            'description' => 'nullable|string',
            'work_percentage' => 'nullable|numeric|min:0',
            'profit_margin_percentage' => 'nullable|numeric|min:0|max:100',
            'exchange_rate' => 'nullable|numeric|min:0.0001',
            'items' => 'required|array|min:1',
            'items.*.material_id' => 'required|exists:products,id',
            'items.*.quantity' => 'required|numeric|min:0.0001',
            'items.*.unit' => 'nullable|string|max:50',
            'items.*.wastage_percentage' => 'nullable|numeric|min:0|max:100',
            'items.*.cost_per_unit_usd' => 'nullable|numeric|min:0',
            'items.*.cost_per_unit_afn' => 'nullable|numeric|min:0',
            'items.*.purchase_currency' => 'nullable|string|in:USD,AFN',
            'items.*.purchase_currency_id' => 'nullable|exists:currencies,id',
            'items.*.roll_weight' => 'nullable|numeric|min:0',
            'items.*.notes' => 'nullable|string',
            'items.*.formula_type' => 'nullable|string|in:fixed,carton_3d,cut_roll,fixed_percentage,fixed_rate,adhesive_mix',
            'items.*.is_formula_based' => 'nullable|boolean',
            // 3D Carton fields
            'items.*.length_inch' => 'nullable|numeric|min:0',
            'items.*.width_inch' => 'nullable|numeric|min:0',
            'items.*.height_inch' => 'nullable|numeric|min:0',
            'items.*.reel_length_inch' => 'nullable|numeric|min:0',
            'items.*.reel_height_inch' => 'nullable|numeric|min:0',
            'items.*.paper_gsm' => 'nullable|integer|min:0',
            'items.*.layers' => 'nullable|integer|min:0',
            'items.*.division_factor' => 'nullable|numeric|min:0',
            // Cut/Roll fields
            'items.*.cut_length_inch' => 'nullable|numeric|min:0',
            'items.*.cut_width_inch' => 'nullable|numeric|min:0',
            'items.*.grh' => 'nullable|integer|min:0',
            'items.*.ply' => 'nullable|integer|min:0',
            'items.*.print' => 'nullable|numeric|min:0',
            // Common fields
            'items.*.per_gram_rate' => 'nullable|numeric|min:0',
            'items.*.multiplication_layer' => 'nullable|integer|min:0',
            'items.*.formula_constant' => 'nullable|numeric|min:0.00000001',
            'items.*.work_percentage' => 'nullable|numeric|min:0',
            'items.*.multiplication_method' => 'nullable|string|in:multiply,divide',
            // Fixed Percentage fields
            'items.*.base_material_id' => 'nullable|exists:products,id',
            'items.*.percentage_of_base' => 'nullable|numeric|min:0',
            // Fixed Rate fields
            'items.*.rate_per_unit' => 'nullable|numeric|min:0',
            'items.*.rate_base_units' => 'nullable|integer|min:1',
            // Adhesive mix (dimension driven)
            'items.*.glue_lines' => 'nullable|numeric|min:0',
            'items.*.dry_glue_gsm_per_line' => 'nullable|numeric|min:0',
            'items.*.glue_wastage_percentage' => 'nullable|numeric|min:0|max:100',
            'items.*.adhesive_solids_percentage' => 'nullable|numeric|min:0|max:100',
            'items.*.recipe_percentage' => 'nullable|numeric|min:0',
            'items.*.recipe_key' => 'nullable|string|max:50',
            // Component classification
            'items.*.component_type' => 'nullable|string|in:paper,adhesive,printing,auxiliary',
            'items.*.apply_work_percentage' => 'nullable|boolean',
        ]);

        Log::info('BOM Store - Validation Passed');

        try {
            DB::beginTransaction();
            Log::info('BOM Store - Transaction Started');

            $exchangeRate = $request->exchange_rate ?? $this->getDefaultExchangeRate();
            Log::info('BOM Store - Exchange Rate', ['exchange_rate' => $exchangeRate]);

            // ─── CREATE BOM ───
            $bomData = [
                'name' => $request->name,
                'product_id' => $request->product_id,
                'version' => '1.0',
                'status' => $request->status ?? 'draft',
                'description' => $request->description,
                'profit_margin_percentage' => $request->profit_margin_percentage ?? 0,
                'work_percentage' => $request->work_percentage ?? 40,
                'exchange_rate' => $exchangeRate,
                'exchange_rate_updated_at' => now(),
                'is_active' => $request->has('is_active'),
                'created_by' => Auth::id(),
                'total_material_cost_usd' => 0,
            ];

            Log::info('BOM Store - Creating BOM', $bomData);

            $bom = BOM::create($bomData);

            if (!$bom) {
                throw new \Exception('Failed to create BOM record');
            }

            Log::info('BOM Store - BOM Created', ['bom_id' => $bom->id, 'bom_code' => $bom->code]);

            $totalMaterialCostUsd = 0;
            $itemCount = 0;

            // ─── CREATE BOM ITEMS WITH ALL FORMULA FIELDS ───
            foreach ($request->items as $index => $itemData) {
                $itemCount++;
                Log::info("BOM Store - Processing Item #{$itemCount}", [
                    'index' => $index,
                    'material_id' => $itemData['material_id'] ?? null,
                    'quantity' => $itemData['quantity'] ?? null,
                    'formula_type' => $itemData['formula_type'] ?? 'fixed',
                ]);

                try {
                    $material = Product::find($itemData['material_id']);

                    if (!$material) {
                        throw new \Exception("Material not found for ID: {$itemData['material_id']}");
                    }

                    Log::info("BOM Store - Material Found", [
                        'material_id' => $material->id,
                        'material_name' => $material->name,
                        'unit' => $material->unit,
                    ]);

                    // ─── Handle currency-aware cost ───
                    $purchaseCurrency = $itemData['purchase_currency'] ?? 'AFN';
                    $purchaseCurrencyId = $itemData['purchase_currency_id'] ?? null;
                    $costPerUnitUsd = 0;
                    $costPerUnitAfn = 0;

                    Log::info("BOM Store - Currency Processing", [
                        'purchase_currency' => $purchaseCurrency,
                        'purchase_currency_id' => $purchaseCurrencyId,
                        'exchange_rate' => $exchangeRate,
                    ]);

                    $costPerUnitUsd = (float) ($itemData['cost_per_unit_usd'] ?? 0);
                    $costPerUnitAfn = (float) ($itemData['cost_per_unit_afn'] ?? 0);

                    if ($costPerUnitUsd <= 0 && $costPerUnitAfn > 0) {
                        $costPerUnitUsd = $costPerUnitAfn / max($exchangeRate, 0.000001);
                    }
                    if ($costPerUnitUsd <= 0) {
                        $costPerUnitUsd = (float) ($material->weighted_avg_cost ?? 0);
                    }
                    $costPerUnitAfn = $costPerUnitUsd * $exchangeRate;

                    Log::info("BOM Store - Costs Calculated", [
                        'cost_per_unit_usd' => $costPerUnitUsd,
                        'cost_per_unit_afn' => $costPerUnitAfn,
                    ]);

                    $quantity = floatval($itemData['quantity'] ?? 0);
                    $isAdhesiveMix = (isset($itemData['is_formula_based']) && $itemData['is_formula_based'])
                        && ($itemData['formula_type'] ?? 'fixed') === 'adhesive_mix';
                    // Glue wastage is applied inside the adhesive formula, so a
                    // row-level wastage would be double counted.
                    $wastage = $isAdhesiveMix ? 0.0 : floatval($itemData['wastage_percentage'] ?? 5);
                    $quantityWithWastage = $quantity * (1 + ($wastage / 100));
                    $totalCostUsd = $quantityWithWastage * floatval($costPerUnitUsd);
                    $totalCostAfn = $quantityWithWastage * floatval($costPerUnitAfn);

                    Log::info("BOM Store - Item Costs", [
                        'quantity' => $quantity,
                        'wastage' => $wastage,
                        'quantity_with_wastage' => $quantityWithWastage,
                        'total_cost_usd' => $totalCostUsd,
                        'total_cost_afn' => $totalCostAfn,
                    ]);

                    $totalMaterialCostUsd += $totalCostUsd;

                    // ─── Check if formula-based ───
                    $isFormulaBased = isset($itemData['is_formula_based']) && $itemData['is_formula_based'];
                    $formulaType = $isFormulaBased ? ($itemData['formula_type'] ?? 'fixed') : 'fixed';

                    // The per-gram/per-kg paper rate is purchase-driven. Do not
                    // persist a manually typed or stale template value for paper.
                    if ($isFormulaBased && in_array($formulaType, ['carton_3d', 'cut_roll'], true)) {
                        $latestPurchaseCost = app(\App\Services\BOMCostingService::class)
                            ->latestInventoryCost((int) $material->id, $exchangeRate, false);

                        if (($latestPurchaseCost['found'] ?? false)
                            && ($latestPurchaseCost['basis_unit'] ?? null) === 'kg'
                            && (float) ($latestPurchaseCost['cost_afn'] ?? 0) > 0) {
                            $itemData['per_gram_rate'] = (float) $latestPurchaseCost['cost_afn'];
                        }
                    }

                    Log::info("BOM Store - Formula Check", [
                        'is_formula_based' => $isFormulaBased,
                        'formula_type' => $formulaType,
                        'per_gram_rate_from_purchase' => $itemData['per_gram_rate'] ?? null,
                    ]);

                    // ─── Calculate roll weight based on formula type ───
                    $rollWeight = $this->calculateRollWeight($itemData, $formulaType, $quantity);
                    Log::info("BOM Store - Roll Weight Calculated", ['roll_weight' => $rollWeight]);

                    // ─── Prepare formula data based on type ───
                    $formulaData = $isFormulaBased ? $this->prepareFormulaData($itemData, $formulaType) : null;
                    Log::info("BOM Store - Formula Data", ['formula_data' => $formulaData]);

                    // ─── CREATE BOM ITEM ───
                    $bomItemData = [
                        'bom_id' => $bom->id,
                        'material_id' => $itemData['material_id'],
                        'quantity' => $itemData['quantity'],
                        'unit' => $itemData['unit'] ?? ($material->unit ?? 'Unit'),
                        'component_type' => $itemData['component_type']
                            ?? ($formulaType === 'adhesive_mix' ? 'adhesive' : null),
                        'apply_work_percentage' => array_key_exists('apply_work_percentage', $itemData)
                            && $itemData['apply_work_percentage'] !== null
                                ? (bool) $itemData['apply_work_percentage']
                                : ($formulaType === 'adhesive_mix' ? false : null),
                        'wastage_percentage' => $wastage,
                        'cost_per_unit_usd' => $costPerUnitUsd,
                        'cost_per_unit_afn' => $costPerUnitAfn,
                        'total_cost_usd' => $totalCostUsd,
                        'total_cost_afn' => $totalCostAfn,
                        'purchase_currency' => $purchaseCurrency,
                        'purchase_currency_id' => $purchaseCurrencyId,
                        'roll_weight' => $rollWeight,
                        'notes' => $itemData['notes'] ?? null,
                        'sort_order' => $index,
                        // ─── Formula fields ───
                        'is_formula_based' => $isFormulaBased,
                        'formula_type' => $formulaType,
                        'formula_data' => $formulaData,
                        // ─── 3D Carton ───
                        'length_inch' => $itemData['length_inch'] ?? null,
                        'width_inch' => $itemData['width_inch'] ?? null,
                        'height_inch' => $itemData['height_inch'] ?? null,
                        'reel_length_inch' => $itemData['reel_length_inch'] ?? null,
                        'reel_height_inch' => $itemData['reel_height_inch'] ?? null,
                        'paper_gsm' => $itemData['paper_gsm'] ?? null,
                        'layers' => $itemData['layers'] ?? null,
                        'division_factor' => $itemData['division_factor'] ?? null,
                        // ─── Cut/Roll ───
                        'cut_length_inch' => $itemData['cut_length_inch'] ?? null,
                        'cut_width_inch' => $itemData['cut_width_inch'] ?? null,
                        'grh' => $itemData['grh'] ?? null,
                        'ply' => $itemData['ply'] ?? null,
                        'print' => $itemData['print'] ?? null,
                        // ─── Common ───
                        'per_gram_rate' => $itemData['per_gram_rate'] ?? null,
                        'multiplication_layer' => $itemData['multiplication_layer'] ?? null,
                        'formula_constant' => $itemData['formula_constant'] ?? null,
                        'work_percentage' => $itemData['work_percentage'] ?? ($request->work_percentage ?? 40),
                        'multiplication_method' => $itemData['multiplication_method'] ?? 'multiply',
                        // ─── Fixed Percentage ───
                        'base_material_id' => $itemData['base_material_id'] ?? null,
                        'percentage_of_base' => $itemData['percentage_of_base'] ?? null,
                        // ─── Fixed Rate ───
                        'rate_per_unit' => $itemData['rate_per_unit'] ?? null,
                        'rate_base_units' => $itemData['rate_base_units'] ?? 100,
                    ];

                    Log::info("BOM Store - Creating BOM Item", [
                        'bom_item_data' => array_merge($bomItemData, ['formula_data' => '...']), // Hide formula_data content for readability
                    ]);

                    $bomItem = BOMItem::create($bomItemData);

                    if (!$bomItem) {
                        throw new \Exception("Failed to create BOM item for material ID: {$itemData['material_id']}");
                    }

                    Log::info("BOM Store - BOM Item Created", [
                        'item_id' => $bomItem->id,
                        'material_id' => $bomItem->material_id,
                        'quantity' => $bomItem->quantity,
                    ]);

                    // ─── Log formula details ───
                    if ($isFormulaBased) {
                        Log::info('BOM Store - Formula Item Created', [
                            'item_id' => $bomItem->id,
                            'formula_type' => $formulaType,
                            'formula_data' => $formulaData,
                        ]);
                    }

                } catch (\Exception $e) {
                    Log::error("BOM Store - Error Processing Item #{$itemCount}", [
                        'error' => $e->getMessage(),
                        'trace' => $e->getTraceAsString(),
                        'item_data' => $itemData,
                    ]);
                    throw $e;
                }
            }

            Log::info("BOM Store - All Items Processed", [
                'total_items' => $itemCount,
                'total_material_cost_usd' => $totalMaterialCostUsd,
            ]);

            // Reprice from the authoritative latest arrived inventory cost.
            // Formula rows are converted to physical stock requirements first,
            // so roll paper is costed in landed USD/kg, never USD/roll.
            $bom = app(\App\Services\BOMCostingService::class)
                ->refreshBomMaterialCosts($bom);

            Log::info("BOM Store - Canonical Costs Calculated", [
                'total_material_cost_usd' => $bom->total_material_cost_usd,
                'total_material_cost_afn' => $bom->total_material_cost_afn,
                'physical_production_cost_afn' => $bom->total_cost_afn,
                'selling_price_afn' => $bom->selling_price_afn,
            ]);

            // An editor cannot publish an unverified recipe by setting the
            // status/is_active fields on the legacy create/update forms.
            if ($bom->status === 'active' || $bom->is_active) {
                app(\App\Services\BOMGovernanceService::class)->assertPublishable($bom);
            }

            DB::commit();
            Log::info("BOM Store - Transaction Committed Successfully", [
                'bom_id' => $bom->id,
                'bom_code' => $bom->code,
                'items_count' => $bom->items->count(),
            ]);

            return redirect()->route('bom.index')
                ->with('success', 'BOM created successfully!');

        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('BOM Store - Transaction Failed', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
                'request_data' => $request->all(),
            ]);
            return back()->with('error', 'Failed to create BOM: ' . $e->getMessage())->withInput();
        }
    }
    /**
     * Calculate roll weight based on formula type
     */
    private function calculateRollWeight($itemData, $formulaType, $quantity)
    {
        if ($formulaType === 'carton_3d') {
            $length = (float) ($itemData['length_inch'] ?? 0);
            $width = (float) ($itemData['width_inch'] ?? 0);
            $height = (float) ($itemData['height_inch'] ?? 0);
            $gsm = (float) ($itemData['paper_gsm'] ?? 0);
            $layers = max((float) ($itemData['multiplication_layer'] ?? $itemData['layers'] ?? 1), 1);

            if ($length > 0 && $width > 0 && $height > 0 && $gsm > 0) {
                $reelLength = (($length + $width) * 2) + 4;
                $reelHeight = $width + $height + 1;

                $constant = max((float) ($itemData['formula_constant'] ?? 1550000), 0.000001);
                return $reelLength * $reelHeight * $gsm * $layers / $constant;
            }
        }

        if ($formulaType === 'cut_roll') {
            $cutLength = (float) ($itemData['cut_length_inch'] ?? 0);
            $cutWidth = (float) ($itemData['cut_width_inch'] ?? 0);
            $grh = (float) ($itemData['grh'] ?? 0);
            $ply = max((float) ($itemData['ply'] ?? 1), 1);
            $layers = max((float) ($itemData['multiplication_layer'] ?? 1), 1);

            if ($cutLength > 0 && $cutWidth > 0 && $grh > 0) {
                $constant = max((float) ($itemData['formula_constant'] ?? 1550000), 0.000001);
                return $cutLength * $cutWidth * $grh * $ply * $layers / $constant;
            }
        }

        return (float) $quantity;
    }

    /**
     * Prepare formula data based on formula type
     */
    private function prepareFormulaData($itemData, $formulaType)
    {
        $data = [];

        switch ($formulaType) {
            case 'carton_3d':
                $data = [
                    'length_inch' => $itemData['length_inch'] ?? null,
                    'width_inch' => $itemData['width_inch'] ?? null,
                    'height_inch' => $itemData['height_inch'] ?? null,
                    'reel_length_inch' => $itemData['reel_length_inch'] ?? null,
                    'reel_height_inch' => $itemData['reel_height_inch'] ?? null,
                    'paper_gsm' => $itemData['paper_gsm'] ?? null,
                    'layers' => $itemData['layers'] ?? null,
                    'division_factor' => $itemData['division_factor'] ?? null,
                    'per_gram_rate' => $itemData['per_gram_rate'] ?? null,
                    'multiplication_layer' => $itemData['multiplication_layer'] ?? null,
                    'formula_constant' => $itemData['formula_constant'] ?? null,
                    'work_percentage' => $itemData['work_percentage'] ?? null,
                ];
                break;

            case 'cut_roll':
                $data = [
                    'cut_length_inch' => $itemData['cut_length_inch'] ?? null,
                    'cut_width_inch' => $itemData['cut_width_inch'] ?? null,
                    'grh' => $itemData['grh'] ?? null,
                    'ply' => $itemData['ply'] ?? null,
                    'print' => $itemData['print'] ?? null,
                    'per_gram_rate' => $itemData['per_gram_rate'] ?? null,
                    'multiplication_layer' => $itemData['multiplication_layer'] ?? null,
                    'formula_constant' => $itemData['formula_constant'] ?? null,
                    'work_percentage' => $itemData['work_percentage'] ?? null,
                    'multiplication_method' => $itemData['multiplication_method'] ?? null,
                ];
                break;

            case 'fixed_percentage':
                $data = [
                    'base_material_id' => $itemData['base_material_id'] ?? null,
                    'percentage_of_base' => $itemData['percentage_of_base'] ?? null,
                ];
                break;

            case 'fixed_rate':
                $data = [
                    'rate_per_unit' => $itemData['rate_per_unit'] ?? null,
                    'rate_base_units' => $itemData['rate_base_units'] ?? null,
                ];
                break;

            case 'adhesive_mix':
                $calculator = app(\App\Services\AdhesiveMixCalculator::class);
                $material = !empty($itemData['material_id']) ? Product::find($itemData['material_id']) : null;
                $recipeKey = $itemData['recipe_key'] ?? $calculator->resolveRecipeKey($material?->name);
                $overrides = [
                    'sq_inch_to_m2' => $itemData['sq_inch_to_m2'] ?? config('carton.sq_inch_to_m2'),
                    'glue_lines' => $itemData['glue_lines'] ?? null,
                    'dry_glue_gsm_per_line' => $itemData['dry_glue_gsm_per_line'] ?? null,
                    'glue_wastage_percentage' => $itemData['glue_wastage_percentage'] ?? null,
                    'adhesive_solids_percentage' => $itemData['adhesive_solids_percentage'] ?? null,
                    'recipe_percentage' => $itemData['recipe_percentage'] ?? null,
                ];
                $parameters = $calculator->parameters($overrides);
                $hasRecipeOverride = $overrides['recipe_percentage'] !== null && $overrides['recipe_percentage'] !== '';

                // Snapshot the EFFECTIVE values so a later change to
                // config/carton.php does not silently alter this BOM row.
                $data = [
                    'recipe_key' => $recipeKey,
                    'recipe_percentage' => ($hasRecipeOverride || $recipeKey !== null)
                        ? $calculator->recipeFraction($recipeKey, $overrides)
                        : null,
                    'glue_lines' => $parameters['glue_lines'],
                    'dry_glue_gsm_per_line' => $parameters['dry_glue_gsm_per_line'],
                    'glue_wastage_percentage' => $parameters['glue_wastage_percentage'],
                    'adhesive_solids_percentage' => $parameters['adhesive_solids_percentage'],
                    'sq_inch_to_m2' => $parameters['sq_inch_to_m2'],
                    'length_inch' => $itemData['length_inch'] ?? null,
                    'width_inch' => $itemData['width_inch'] ?? null,
                    'height_inch' => $itemData['height_inch'] ?? null,
                ];
                break;

            default:
                $data = ['quantity' => $itemData['quantity'] ?? 0];
        }

        return $data;
    }

    /**
     * Resolve a currency reference to an existing currency row.
     */
    private function resolveCurrencyId($currencyId, $currencyCode = null)
    {
        if ($currencyId && Currency::whereKey($currencyId)->exists()) {
            return (int) $currencyId;
        }

        $id = Currency::where('code', $currencyCode ?: 'AFN')->value('id');

        return $id ? (int) $id : null;
    }

    /**
     * Normalise stale item currency references to the current currency row for
     * the submitted currency code (legacy purchases may point at re-seeded ids).
     */
    private function normalizeItemCurrencyReferences(Request $request): void
    {
        $request->merge([
            'items' => collect($request->input('items', []))
                ->map(function ($item) {
                    if (is_array($item)
                        && !empty($item['purchase_currency_id'])
                        && !Currency::whereKey($item['purchase_currency_id'])->exists()) {
                        $item['purchase_currency_id'] = $this->resolveCurrencyId(
                            null,
                            $item['purchase_currency'] ?? 'AFN'
                        );
                    }

                    return $item;
                })
                ->all(),
        ]);
    }

    /**
     * Get default exchange rate
     */
    private function getDefaultExchangeRate()
    {
        $afn = Currency::where('code', 'AFN')->first();
        $usd = Currency::where('code', 'USD')->first();

        if ($afn && $usd && $usd->exchange_rate > 0) {
            return $afn->exchange_rate / $usd->exchange_rate;
        }

        // Fallback to settings
        $setting = Setting::first();
        return $setting->default_exchange_rate ?? 85;
    }

    /**
     * Display the specified BOM.
     */
    public function show(BOM $bom)
    {
        $bom->load(['product', 'items.material', 'createdBy', 'updatedBy', 'approvedBy', 'lockedBy', 'supersedes']);

        // Approved/effective BOM revisions are immutable. Historical totals
        // must remain exactly as approved instead of being recalculated from
        // today's inventory rates when the record is merely viewed.
        if (! $bom->locked_at) {
            $bom->calculateTotals();
            $bom->saveQuietly();
            $bom->refresh()->load(['product', 'items.material', 'createdBy', 'updatedBy']);
        }

        return view('admin.bom.show', compact('bom'));
    }

    /**
     * Show the form for editing the specified BOM.
     */
    public function edit(BOM $bom)
    {
        if ($bom->locked_at) {
            return redirect()
                ->route('bom.show', $bom)
                ->with('error', 'Approved BOM revisions are locked. Create a new revision to make changes.');
        }

        $bom->load('items');

        $products = Product::finishedGoods()
            ->where('is_active', true)
            ->get();

        // ─── Get materials with purchase currency information ───
        $materials = Product::rawMaterials()
            ->where('is_active', true)
            ->with(['category'])
            ->get()
            ->map(function($material) {
                $latestPurchaseItem = $material->purchaseItems()
                    ->whereHas('purchase', function($q) {
                        $q->where('status', 'arrived');
                    })
                    ->with(['purchase.currency'])
                    ->latest('id')
                    ->first();

                if ($latestPurchaseItem && $latestPurchaseItem->purchase) {
                    $material->purchase_currency = $latestPurchaseItem->purchase->currency->code ?? 'AFN';
                    $material->purchase_currency_id = $this->resolveCurrencyId(
                        $latestPurchaseItem->purchase->currency_id ?? null,
                        $material->purchase_currency
                    );
                } else {
                    $material->purchase_currency = 'AFN';
                    $material->purchase_currency_id = null;
                }

                return $material;
            });

        $categories = Category::where('is_active', true)->get();

        $defaultCurrency = Currency::where('is_default', 1)->first();
        $afnCurrency = Currency::where('code', 'AFN')->first();
        $usdCurrency = Currency::where('code', 'USD')->first();

        $currencySymbol = $defaultCurrency ? $defaultCurrency->symbol : '؋';
        $defaultExchangeRate = 1;

        if ($afnCurrency && $usdCurrency && $usdCurrency->exchange_rate > 0) {
            $defaultExchangeRate = $afnCurrency->exchange_rate / $usdCurrency->exchange_rate;
        } else {
            $defaultExchangeRate = 85;
        }

        return view('admin.bom.edit', compact(
            'bom',
            'products',
            'materials',
            'categories',
            'currencySymbol',
            'defaultExchangeRate',
            'defaultCurrency',
            'afnCurrency',
            'usdCurrency'
        ));
    }

    /**
     * Update the specified BOM in storage.
     */
    public function update(Request $request, BOM $bom)
    {
        if ($bom->locked_at) {
            return redirect()
                ->route('bom.show', $bom)
                ->with('error', 'Approved BOM revisions are immutable. Create a new revision instead of editing history.');
        }

        // Existing BOM rows may hold legacy currency ids; normalise them the
        // same way as the store flow before validating.
        $this->normalizeItemCurrencyReferences($request);

        $request->validate([
            'name' => 'required|string|max:255',
            'product_id' => 'required|exists:products,id',
            'description' => 'nullable|string',
            'work_percentage' => 'nullable|numeric|min:0',
            'profit_margin_percentage' => 'nullable|numeric|min:0|max:100',
            'exchange_rate' => 'nullable|numeric|min:0.0001',
            'items' => 'required|array|min:1',
            'items.*.id' => 'nullable|exists:bom_items,id',
            'items.*.material_id' => 'required|exists:products,id',
            'items.*.quantity' => 'required|numeric|min:0.0001',
            'items.*.unit' => 'nullable|string|max:50',
            'items.*.wastage_percentage' => 'nullable|numeric|min:0|max:100',
            'items.*.cost_per_unit_usd' => 'nullable|numeric|min:0',
            'items.*.cost_per_unit_afn' => 'nullable|numeric|min:0',
            'items.*.purchase_currency' => 'nullable|string|in:USD,AFN',
            'items.*.purchase_currency_id' => 'nullable|exists:currencies,id',
            'items.*.roll_weight' => 'nullable|numeric|min:0',
            'items.*.notes' => 'nullable|string',
            'items.*.formula_type' => 'nullable|string|in:fixed,carton_3d,cut_roll,fixed_percentage,fixed_rate,adhesive_mix',
            'items.*.is_formula_based' => 'nullable|boolean',
            'items.*.length_inch' => 'nullable|numeric|min:0',
            'items.*.width_inch' => 'nullable|numeric|min:0',
            'items.*.height_inch' => 'nullable|numeric|min:0',
            'items.*.reel_length_inch' => 'nullable|numeric|min:0',
            'items.*.reel_height_inch' => 'nullable|numeric|min:0',
            'items.*.paper_gsm' => 'nullable|integer|min:0',
            'items.*.layers' => 'nullable|integer|min:0',
            'items.*.division_factor' => 'nullable|numeric|min:0',
            'items.*.cut_length_inch' => 'nullable|numeric|min:0',
            'items.*.cut_width_inch' => 'nullable|numeric|min:0',
            'items.*.grh' => 'nullable|integer|min:0',
            'items.*.ply' => 'nullable|integer|min:0',
            'items.*.print' => 'nullable|numeric|min:0',
            'items.*.per_gram_rate' => 'nullable|numeric|min:0',
            'items.*.multiplication_layer' => 'nullable|integer|min:0',
            'items.*.formula_constant' => 'nullable|numeric|min:0.00000001',
            'items.*.work_percentage' => 'nullable|numeric|min:0',
            'items.*.multiplication_method' => 'nullable|string|in:multiply,divide',
            'items.*.base_material_id' => 'nullable|exists:products,id',
            'items.*.percentage_of_base' => 'nullable|numeric|min:0',
            'items.*.rate_per_unit' => 'nullable|numeric|min:0',
            'items.*.rate_base_units' => 'nullable|integer|min:1',
            // Adhesive mix (dimension driven)
            'items.*.glue_lines' => 'nullable|numeric|min:0',
            'items.*.dry_glue_gsm_per_line' => 'nullable|numeric|min:0',
            'items.*.glue_wastage_percentage' => 'nullable|numeric|min:0|max:100',
            'items.*.adhesive_solids_percentage' => 'nullable|numeric|min:0|max:100',
            'items.*.recipe_percentage' => 'nullable|numeric|min:0',
            'items.*.recipe_key' => 'nullable|string|max:50',
            // Component classification
            'items.*.component_type' => 'nullable|string|in:paper,adhesive,printing,auxiliary',
            'items.*.apply_work_percentage' => 'nullable|boolean',
        ]);

        try {
            DB::beginTransaction();

            $exchangeRate = $request->exchange_rate ?? $bom->exchange_rate ?? $this->getDefaultExchangeRate();

            $bom->update([
                'name' => $request->name,
                'product_id' => $request->product_id,
                'description' => $request->description,
                'profit_margin_percentage' => $request->profit_margin_percentage ?? 0,
                'work_percentage' => $request->work_percentage ?? 40,
                'exchange_rate' => $exchangeRate,
                'exchange_rate_updated_at' => now(),
                'is_active' => ! $bom->requiresQuickDraftApproval() && $request->has('is_active'),
                'updated_by' => Auth::id()
            ]);

            $existingItemIds = $bom->items->pluck('id')->toArray();
            $updatedItemIds = [];
            $totalMaterialCostUsd = 0;

            foreach ($request->items as $index => $itemData) {
                $material = Product::find($itemData['material_id']);

                // ─── Handle currency-aware cost ───
                $purchaseCurrency = $itemData['purchase_currency'] ?? 'AFN';
                $purchaseCurrencyId = $itemData['purchase_currency_id'] ?? null;
                $costPerUnitUsd = 0;
                $costPerUnitAfn = 0;

                $costPerUnitUsd = (float) ($itemData['cost_per_unit_usd'] ?? 0);
                $costPerUnitAfn = (float) ($itemData['cost_per_unit_afn'] ?? 0);

                if ($costPerUnitUsd <= 0 && $costPerUnitAfn > 0) {
                    $costPerUnitUsd = $costPerUnitAfn / max($exchangeRate, 0.000001);
                }
                if ($costPerUnitUsd <= 0) {
                    $costPerUnitUsd = (float) ($material->weighted_avg_cost ?? 0);
                }
                $costPerUnitAfn = $costPerUnitUsd * $exchangeRate;

                $quantity = floatval($itemData['quantity']);
                $isAdhesiveMix = (isset($itemData['is_formula_based']) && $itemData['is_formula_based'])
                    && ($itemData['formula_type'] ?? 'fixed') === 'adhesive_mix';
                // Glue wastage is applied inside the adhesive formula, so a
                // row-level wastage would be double counted.
                $wastage = $isAdhesiveMix ? 0.0 : floatval($itemData['wastage_percentage'] ?? 5);
                $quantityWithWastage = $quantity * (1 + ($wastage / 100));
                $totalCostUsd = $quantityWithWastage * floatval($costPerUnitUsd);
                $totalCostAfn = $quantityWithWastage * floatval($costPerUnitAfn);

                $isFormulaBased = isset($itemData['is_formula_based']) && $itemData['is_formula_based'];
                $formulaType = $isFormulaBased ? ($itemData['formula_type'] ?? 'fixed') : 'fixed';
                $formulaData = $isFormulaBased ? $this->prepareFormulaData($itemData, $formulaType) : null;

                if ($isFormulaBased && in_array($formulaType, ['carton_3d', 'cut_roll'], true)) {
                    $latestPurchaseCost = app(\App\Services\BOMCostingService::class)
                        ->latestInventoryCost((int) $material->id, $exchangeRate, false);

                    if (($latestPurchaseCost['found'] ?? false)
                        && ($latestPurchaseCost['basis_unit'] ?? null) === 'kg'
                        && (float) ($latestPurchaseCost['cost_afn'] ?? 0) > 0) {
                        $itemData['per_gram_rate'] = (float) $latestPurchaseCost['cost_afn'];
                    }
                }

                $rollWeight = $this->calculateRollWeight($itemData, $formulaType, $quantity);

                if (isset($itemData['id']) && in_array($itemData['id'], $existingItemIds)) {
                    // Update existing item
                    $item = BOMItem::find($itemData['id']);
                    if ($item) {
                        $item->update([
                            'material_id' => $itemData['material_id'],
                            'quantity' => $itemData['quantity'],
                            'unit' => $itemData['unit'] ?? null,
                            'component_type' => $itemData['component_type'] ?? $item->component_type,
                            'apply_work_percentage' => array_key_exists('apply_work_percentage', $itemData)
                                && $itemData['apply_work_percentage'] !== null
                                    ? (bool) $itemData['apply_work_percentage']
                                    : $item->apply_work_percentage,
                            'wastage_percentage' => $wastage,
                            'cost_per_unit_usd' => $costPerUnitUsd,
                            'cost_per_unit_afn' => $costPerUnitAfn,
                            'total_cost_usd' => $totalCostUsd,
                            'total_cost_afn' => $totalCostAfn,
                            'purchase_currency' => $purchaseCurrency,
                            'purchase_currency_id' => $purchaseCurrencyId,
                            'roll_weight' => $rollWeight,
                            'notes' => $itemData['notes'] ?? null,
                            'sort_order' => $index,
                            'is_formula_based' => $isFormulaBased,
                            'formula_type' => $formulaType,
                            'formula_data' => $isAdhesiveMix ? $formulaData : $item->formula_data,
                            // 3D Carton
                            'length_inch' => $itemData['length_inch'] ?? null,
                            'width_inch' => $itemData['width_inch'] ?? null,
                            'height_inch' => $itemData['height_inch'] ?? null,
                            'reel_length_inch' => $itemData['reel_length_inch'] ?? null,
                            'reel_height_inch' => $itemData['reel_height_inch'] ?? null,
                            'paper_gsm' => $itemData['paper_gsm'] ?? null,
                            'layers' => $itemData['layers'] ?? null,
                            'division_factor' => $itemData['division_factor'] ?? null,
                            // Cut/Roll
                            'cut_length_inch' => $itemData['cut_length_inch'] ?? null,
                            'cut_width_inch' => $itemData['cut_width_inch'] ?? null,
                            'grh' => $itemData['grh'] ?? null,
                            'ply' => $itemData['ply'] ?? null,
                            'print' => $itemData['print'] ?? null,
                            // Common
                            'per_gram_rate' => $itemData['per_gram_rate'] ?? null,
                            'multiplication_layer' => $itemData['multiplication_layer'] ?? null,
                            'formula_constant' => $itemData['formula_constant'] ?? null,
                            'work_percentage' => $itemData['work_percentage'] ?? ($request->work_percentage ?? 40),
                            'multiplication_method' => $itemData['multiplication_method'] ?? 'multiply',
                            // Fixed Percentage
                            'base_material_id' => $itemData['base_material_id'] ?? null,
                            'percentage_of_base' => $itemData['percentage_of_base'] ?? null,
                            // Fixed Rate
                            'rate_per_unit' => $itemData['rate_per_unit'] ?? null,
                            'rate_base_units' => $itemData['rate_base_units'] ?? 100,
                        ]);
                        $updatedItemIds[] = $item->id;
                    }
                } else {
                    // Create new item
                    $item = BOMItem::create([
                        'bom_id' => $bom->id,
                        'material_id' => $itemData['material_id'],
                        'quantity' => $itemData['quantity'],
                        'unit' => $itemData['unit'] ?? null,
                        'component_type' => $itemData['component_type']
                            ?? ($formulaType === 'adhesive_mix' ? 'adhesive' : null),
                        'apply_work_percentage' => array_key_exists('apply_work_percentage', $itemData)
                            && $itemData['apply_work_percentage'] !== null
                                ? (bool) $itemData['apply_work_percentage']
                                : ($formulaType === 'adhesive_mix' ? false : null),
                        'wastage_percentage' => $wastage,
                        'cost_per_unit_usd' => $costPerUnitUsd,
                        'cost_per_unit_afn' => $costPerUnitAfn,
                        'total_cost_usd' => $totalCostUsd,
                        'total_cost_afn' => $totalCostAfn,
                        'purchase_currency' => $purchaseCurrency,
                        'purchase_currency_id' => $purchaseCurrencyId,
                        'roll_weight' => $rollWeight,
                        'notes' => $itemData['notes'] ?? null,
                        'sort_order' => $index,
                        'is_formula_based' => $isFormulaBased,
                        'formula_type' => $formulaType,
                        'formula_data' => $formulaData,
                        'length_inch' => $itemData['length_inch'] ?? null,
                        'width_inch' => $itemData['width_inch'] ?? null,
                        'height_inch' => $itemData['height_inch'] ?? null,
                        'reel_length_inch' => $itemData['reel_length_inch'] ?? null,
                        'reel_height_inch' => $itemData['reel_height_inch'] ?? null,
                        'paper_gsm' => $itemData['paper_gsm'] ?? null,
                        'layers' => $itemData['layers'] ?? null,
                        'division_factor' => $itemData['division_factor'] ?? null,
                        'cut_length_inch' => $itemData['cut_length_inch'] ?? null,
                        'cut_width_inch' => $itemData['cut_width_inch'] ?? null,
                        'grh' => $itemData['grh'] ?? null,
                        'ply' => $itemData['ply'] ?? null,
                        'print' => $itemData['print'] ?? null,
                        'per_gram_rate' => $itemData['per_gram_rate'] ?? null,
                        'multiplication_layer' => $itemData['multiplication_layer'] ?? null,
                        'formula_constant' => $itemData['formula_constant'] ?? null,
                        'work_percentage' => $itemData['work_percentage'] ?? ($request->work_percentage ?? 40),
                        'multiplication_method' => $itemData['multiplication_method'] ?? 'multiply',
                        'base_material_id' => $itemData['base_material_id'] ?? null,
                        'percentage_of_base' => $itemData['percentage_of_base'] ?? null,
                        'rate_per_unit' => $itemData['rate_per_unit'] ?? null,
                        'rate_base_units' => $itemData['rate_base_units'] ?? 100,
                    ]);
                    $updatedItemIds[] = $item->id;
                }

                $totalMaterialCostUsd += $totalCostUsd;
            }

            // Delete removed items
            $itemsToDelete = array_diff($existingItemIds, $updatedItemIds);
            if (!empty($itemsToDelete)) {
                BOMItem::whereIn('id', $itemsToDelete)->delete();
            }

            $bom = app(\App\Services\BOMCostingService::class)
                ->refreshBomMaterialCosts($bom);

            // An editor cannot publish an unverified recipe by setting the
            // status/is_active fields on the legacy create/update forms.
            if ($bom->status === 'active' || $bom->is_active) {
                app(\App\Services\BOMGovernanceService::class)->assertPublishable($bom);
            }

            DB::commit();

            return redirect()->route('bom.index')
                ->with('success', 'BOM updated successfully!');

        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('BOM update failed', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);
            return back()->with('error', 'Failed to update BOM: ' . $e->getMessage())->withInput();
        }
    }

    /**
     * Remove the specified BOM from storage.
     */
    public function destroy(BOM $bom)
    {
        try {
            // Check if BOM is used in production orders
            if ($bom->productionOrders()->exists()) {
                return back()->with('error', 'Cannot delete BOM as it is used in production orders.');
            }

            $bom->delete();
            return redirect()->route('bom.index')
                ->with('success', 'BOM deleted successfully!');
        } catch (\Exception $e) {
            Log::error('BOM deletion failed', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);
            return back()->with('error', 'Failed to delete BOM: ' . $e->getMessage());
        }
    }

    /**
     * Clone an existing BOM.
     */
    public function clone(BOM $bom)
    {
        try {
            DB::beginTransaction();

            $newBom = $bom->replicate();
            $newBom->name = $bom->name . ' (Copy)';
            $newBom->code = 'BOM-' . strtoupper(uniqid());
            $newBom->status = 'draft';
            $newBom->is_active = false;
            $newBom->created_by = Auth::id();
            $newBom->save();

            foreach ($bom->items as $item) {
                $newItem = $item->replicate();
                $newItem->bom_id = $newBom->id;
                $newItem->save();
            }

            DB::commit();

            return redirect()->route('bom.edit', $newBom)
                ->with('success', 'BOM cloned successfully!');

        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('BOM clone failed', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);
            return back()->with('error', 'Failed to clone BOM: ' . $e->getMessage());
        }
    }

    /**
     * Activate/Deactivate BOM.
     */
    public function toggleStatus(BOM $bom)
    {
        try {
            if ($bom->requiresQuickDraftApproval()) {
                return back()->with('error', 'Review this BOM and use Approve & Lock before it can be used.');
            }

            if ($bom->status !== 'active') {
                // The legacy toggle endpoint must respect the same release
                // gate as governed BOM approvals. Existing client placeholders
                // are always drafts with zero quantities and cannot be used.
                app(\App\Services\BOMGovernanceService::class)->assertPublishable($bom);
            }

            $bom->update([
                'status' => $bom->status === 'active' ? 'archived' : 'active',
                'is_active' => $bom->status === 'active' ? false : true,
                'updated_by' => Auth::id()
            ]);

            $status = $bom->status === 'active' ? 'activated' : 'archived';
            return back()->with('success', "BOM {$status} successfully!");

        } catch (\Exception $e) {
            Log::error('BOM toggle status failed', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);
            return back()->with('error', 'Failed to toggle BOM status: ' . $e->getMessage());
        }
    }

    /**
     * Get BOMs for a specific product (for AJAX)
     */
    public function getByProduct(Request $request)
    {
        $productId = $request->product_id;

        $boms = BOM::where('product_id', $productId)
            ->where('status', 'active')
            ->where('is_active', true)
            ->get()
            ->map(function($bom) {
                return [
                    'id' => $bom->id,
                    'code' => $bom->code,
                    'name' => $bom->name,
                    'version' => $bom->version,
                ];
            });

        return response()->json([
            'success' => true,
            'boms' => $boms,
            'bom_id' => $boms->first()->id ?? null,
        ]);
    }

    /**
     * Get BOM by product ID (for sale order)
     */
    public function getBOMByProduct(Request $request)
    {
        $productId = $request->product_id;

        $bom = BOM::where('product_id', $productId)
            ->where('status', 'active')
            ->where('is_active', true)
            ->with('items.material')
            ->first();

        if (!$bom) {
            return response()->json([
                'success' => false,
                'message' => 'No active BOM found for this product'
            ]);
        }

        $materials = [];
        foreach ($bom->items as $item) {
            $materials[] = [
                'material_name' => $item->material->name ?? 'Unknown',
                'quantity' => $item->quantity,
                'unit' => $item->unit,
                'wastage_percentage' => $item->wastage_percentage,
            ];
        }

        return response()->json([
            'success' => true,
            'materials' => $materials,
            'work_percentage' => $bom->work_percentage,
            'profit_margin_percentage' => $bom->profit_margin_percentage,
        ]);
    }
}
