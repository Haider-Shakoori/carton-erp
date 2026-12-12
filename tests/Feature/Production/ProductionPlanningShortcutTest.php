<?php

use App\Models\Account;
use App\Models\BOM;
use App\Models\Category;
use App\Models\Currency;
use App\Models\Product;
use App\Models\ProductionOrder;
use App\Models\Sale;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;

function productionShortcutFixture(bool $canViewSales = true): array
{
    $operator = User::factory()->create();
    $operator->givePermissionTo(Permission::findOrCreate('create production orders', 'web'));
    if ($canViewSales) {
        $operator->givePermissionTo(Permission::findOrCreate('view sales', 'web'));
    }

    $now = now();
    $currency = Currency::firstOrCreate(['code' => 'USD'], [
        'name' => 'US Dollar', 'symbol' => '$', 'country' => 'United States',
        'exchange_rate' => 1, 'is_default' => true, 'is_active' => true,
    ]);
    $customer = Account::create([
        'name' => 'QA shortcut customer', 'code' => 'QA-PROD-CUST', 'account_type' => 'customer',
        'is_active' => true, 'created_by' => $operator->id,
    ]);
    $category = Category::create(['name' => 'QA production planning', 'is_active' => true]);
    $carton = Product::create([
        'name' => 'QA shortcut carton', 'unit' => 'pcs', 'category_id' => $category->id,
        'type' => Product::TYPE_FINISHED_GOOD, 'is_active' => true,
    ]);
    $paper = Product::create([
        'name' => 'QA shortcut paper', 'unit' => 'kg', 'category_id' => $category->id,
        'type' => Product::TYPE_RAW_MATERIAL, 'is_active' => true,
    ]);
    $bom = BOM::create([
        'name' => 'QA shortcut recipe', 'code' => 'QA-PROD-BOM', 'product_id' => $carton->id,
        'status' => 'active', 'is_active' => true, 'created_by' => $operator->id,
    ]);
    DB::table('bom_items')->insert([
        'bom_id' => $bom->id, 'material_id' => $paper->id, 'quantity' => 1,
        'unit' => 'kg', 'wastage_percentage' => 0, 'cost_per_unit_usd' => 1,
        'stock_consumption_override' => 0.2, 'stock_consumption_unit' => 'kg',
        'created_at' => $now, 'updated_at' => $now,
    ]);

    $sale = Sale::create([
        'sale_no' => 'QA-PROD-001', 'customer_id' => $customer->id,
        'currency_id' => $currency->id, 'sale_date' => $now,
        'status' => 'confirmed', 'is_produced' => false, 'exchange_rate' => 1,
        'grand_total' => 100, 'usd_grand_total' => 100,
    ]);
    $lineValues = [
        'sale_id' => $sale->id, 'product_id' => $carton->id, 'bom_id' => $bom->id,
        'sale_currency_id' => $currency->id, 'qty' => 25, 'total' => 100,
        'created_at' => $now, 'updated_at' => $now,
    ];
    $line = DB::table('sale_items')->insertGetId($lineValues);

    return compact('operator', 'carton', 'bom', 'sale', 'line', 'lineValues');
}

it('prefills precisely the confirmed sale line and reviews stock without allocating it', function () {
    ['operator' => $operator, 'carton' => $carton, 'bom' => $bom, 'sale' => $sale] = productionShortcutFixture();
    $this->actingAs($operator)
        ->get(route('production-orders.create', ['sale_id' => $sale->id]))
        ->assertOk()
        ->assertViewHas('prefilledSaleId', $sale->id)
        ->assertSee('value="'.$sale->id.'" selected', false);
    $this->postJson(route('production-orders.materials'), [
        'sale_id' => $sale->id, 'production_plan' => true,
    ])->assertOk()
        ->assertJsonPath('plan.product_id', $carton->id)
        ->assertJsonPath('plan.bom_id', $bom->id)
        ->assertJsonPath('plan.quantity', 25)
        ->assertJsonPath('has_shortage', true);

    expect(ProductionOrder::query()->count())->toBe(0)
        ->and(DB::table('production_material_consumptions')->count())->toBe(0);
});

it('refuses a duplicate or multi-line sale and refuses to use a draft recipe', function () {
    ['operator' => $operator, 'carton' => $carton, 'bom' => $bom, 'sale' => $sale, 'line' => $line, 'lineValues' => $lineValues]
        = productionShortcutFixture();

    $this->actingAs($operator);
    $preview = ['sale_id' => $sale->id, 'production_plan' => true];
    $submit = [
        'sale_id' => $sale->id, 'bom_id' => $bom->id, 'product_id' => $carton->id, 'production_plan' => true,
        'quantity_ordered' => 25, 'start_date' => today()->toDateString(),
    ];

    $second = DB::table('sale_items')->insertGetId($lineValues);
    $this->postJson(route('production-orders.materials'), $preview)->assertUnprocessable()->assertJsonValidationErrors('sale_id');
    $this->post(route('production-orders.store'), $submit)->assertSessionHasErrors('sale_id');
    DB::table('sale_items')->where('id', $second)->delete();

    $this->post(route('production-orders.store'), array_replace($submit, ['quantity_ordered' => 26]))->assertSessionHasErrors('sale_id');
    $approvedCode = $bom->code;
    $bom->update(['code' => BOM::QUICK_DRAFT_PREFIX.'QA-PROD', 'status' => 'draft', 'is_active' => false]);
    $this->postJson(route('production-orders.materials'), $preview)->assertUnprocessable()->assertJsonValidationErrors('bom_id');
    $this->post(route('production-orders.store'), $submit)->assertSessionHasErrors('bom_id');
    $this->post(route('production-orders.store'), array_replace($submit, ['production_plan' => false, 'sale_id' => null]))
        ->assertSessionHasErrors('bom_id');
    $bom->update(['code' => $approvedCode, 'status' => 'active', 'is_active' => true]);

    $this->post(route('production-orders.store'), $submit)->assertRedirect();
    $order = ProductionOrder::query()->sole();
    expect($order->status)->toBe('pending')
        ->and((int) $order->sale_id)->toBe($sale->id)
        ->and((int) $order->sale_item_id)->toBe($line);

    $this->post(route('production-orders.store'), $submit)->assertSessionHasErrors('sale_id');
    expect(ProductionOrder::query()->count())->toBe(1)
        ->and(DB::table('production_material_consumptions')->count())->toBe(0);
});

it('preserves the separate permission to see sale details', function () {
    ['operator' => $operator, 'sale' => $sale] = productionShortcutFixture(false);
    $this->actingAs($operator)->postJson(route('production-orders.materials'), [
        'sale_id' => $sale->id,
        'production_plan' => true,
    ])->assertForbidden();
});

it('keeps completion read-only until the operator explicitly confirms the reviewed actuals', function () {
    $view = file_get_contents(resource_path('views/admin/production-orders/show.blade.php'));

    expect($view)
        ->toContain('id="productionMaterialDetails"')
        ->toContain('id="reviewProductionCompletion"')
        ->toContain('id="productionCompletionReview"')
        ->toContain('id="completeProductionSubmit" disabled hidden')
        ->toContain("event.submitter !== confirmButton")
        ->toContain("productionCompletionForm.addEventListener('input', resetReview)")
        ->toContain('const manufactured = validNumbers ? good + rejected : 0')
        ->toContain('reel.dataset.reelCode')
        ->toContain('different FIFO batches can change the final landed cost');
});
