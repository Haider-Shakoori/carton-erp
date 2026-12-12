<?php

use App\Http\Middleware\CheckPermissionWithFeedback;
use App\Models\Account;
use App\Models\Category;
use App\Models\Currency;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('renders mixed-currency purchase totals and proportionally valued remaining stock', function () {
    $user = User::factory()->create();
    $this->withoutMiddleware(CheckPermissionWithFeedback::class)->actingAs($user);

    $usd = Currency::firstOrCreate(['code' => 'USD'], [
        'name' => 'US Dollar', 'symbol' => '$', 'country' => 'United States',
        'exchange_rate' => 1, 'is_default' => true, 'is_active' => true,
    ]);
    $afn = Currency::firstOrCreate(['code' => 'AFN'], [
        'name' => 'Afghan Afghani', 'symbol' => '؋', 'country' => 'Afghanistan',
        'exchange_rate' => 70, 'is_default' => false, 'is_active' => true,
    ]);
    $agent = Account::create([
        'name' => 'QA Freight Agent', 'code' => 'QA-FREIGHT-UI', 'account_type' => 'agent',
        'is_active' => true, 'created_by' => $user->id,
    ]);
    $supplier = Account::create([
        'name' => 'QA Roll Supplier', 'code' => 'QA-ROLL-UI', 'account_type' => 'supplier',
        'is_active' => true, 'created_by' => $user->id,
    ]);
    $category = Category::create(['name' => 'QA Valuation Materials', 'is_active' => true]);
    $product = fn (string $name, string $unit) => Product::create([
        'name' => $name, 'unit' => $unit, 'category_id' => $category->id,
        'type' => Product::TYPE_RAW_MATERIAL, 'is_active' => true,
    ]);
    $fluting = $product('QA Valuation Fluting', 'roll');
    $kraft = $product('QA Valuation Kraft', 'roll');
    $purchase = Purchase::create([
        'purchase_no' => 'PO-QA-VALUATION-001', 'currency_id' => $usd->id, 'supplier_id' => $supplier->id,
        'exchange_rate' => 1, 'status' => 'arrived', 'purchase_date' => now(),
    ]);
    $addItem = fn (Purchase $order, Product $sku, float $qty, float $price, ?int $kg) => $order->items()->create([
        'product_id' => $sku->id, 'purchase_currency_id' => $usd->id,
        'qty' => $qty, 'unit' => $sku->unit, 'kg_per_roll' => $kg,
        'unit_price' => $price, 'total' => $qty * $price, 'rate' => 1,
        'usd_unit_price' => $price, 'usd_total' => $qty * $price,
    ]);
    $flutingBatch = $addItem($purchase, $fluting, 1, 450, 500);
    $addItem($purchase, $kraft, 1, 500, 500);
    $purchase->expenses()->create([
        'agent_id' => $agent->id, 'currency_id' => $afn->id,
        'description' => 'QA freight', 'amount' => 3500, 'usd_amount' => 50, 'rate' => 70,
    ]);
    $purchase->distributeExpenses();
    $purchase->recalculateTotals();

    $this->get(route('admin.purchase-orders.show', $purchase))
        ->assertOk()
        ->assertSeeInOrder([
            '(Order Currency)', '$ '.formatNumber(950), '$ '.formatNumber(50),
            '$ '.formatNumber(1000), __('ui.in_usd_system'),
        ])
        ->assertDontSee('$ '.formatNumber(4450));

    $stock = $this->get(route('admin.stock.index'))->assertOk();
    $byId = $stock->viewData('stocks')->getCollection()->keyBy('id');
    expect(round((float) $byId[$fluting->id]->total_stock_value, 2))->toBe(473.68)
        ->and(round((float) $byId[$kraft->id]->total_stock_value, 2))->toBe(526.32)
        ->and(round((float) $stock->viewData('globalStats')['total_stock_value_with_expenses'], 2))->toBe(1000.0);
    $stock->assertSee('$473.68')->assertSee('$526.32');

    $flutingBatch->refresh()->update(['qty_kg_used' => 100]);
    $nativeSku = $product('QA Valuation Native Units', 'pcs');
    $nativeOrder = Purchase::create([
        'purchase_no' => 'PO-QA-VALUATION-002', 'currency_id' => $usd->id, 'supplier_id' => $supplier->id,
        'exchange_rate' => 1, 'status' => 'arrived', 'purchase_date' => now(),
    ]);
    $addItem($nativeOrder, $nativeSku, 4, 10, null)->update(['qty_used' => 1]);
    $nativeOrder->expenses()->create([
        'agent_id' => $agent->id, 'currency_id' => $afn->id,
        'description' => 'QA native freight', 'amount' => 700, 'usd_amount' => 10, 'rate' => 70,
    ]);
    $nativeOrder->distributeExpenses();
    $nativeOrder->recalculateTotals();
    expect($flutingBatch->fresh()->availableInventoryQuantity())->toBe(400.0);

    $stockIn = $this->get(route('admin.stock.stock-in', $fluting))->assertOk();
    expect(round((float) $stockIn->viewData('totalCostWithExpenses'), 2))->toBe(473.68);

    $remaining = $this->get(route('admin.stock.index'))->assertOk();
    $remainingById = $remaining->viewData('stocks')->getCollection()->keyBy('id');
    expect(round((float) $remainingById[$fluting->id]->total_stock_value, 2))->toBe(378.95)
        ->and(round((float) $remainingById[$kraft->id]->total_stock_value, 2))->toBe(526.32)
        ->and(round((float) $remainingById[$nativeSku->id]->total_stock_value, 2))->toBe(37.50)
        ->and(round((float) $remaining->viewData('globalStats')['total_stock_value_with_expenses'], 2))->toBe(942.76);
    $remaining->assertSee('$378.95')->assertSee('$37.50');
});
