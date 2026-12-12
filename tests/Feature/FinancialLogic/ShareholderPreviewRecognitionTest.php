<?php

use App\Models\Account;
use App\Models\Currency;
use App\Models\ProfitDistribution;
use App\Models\ProfitDistributionItem;
use App\Models\Sale;
use App\Models\Shareholder;
use App\Models\Transaction;
use App\Models\User;
use App\Services\SaleProfitService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('recognizes delivered invoices on the sale date in the read-only shareholder preview', function () {
    $this->seed(DatabaseSeeder::class);
    $operator = User::query()->where('username', 'superadmin')->firstOrFail();
    $customer = Account::query()->where('account_type', 'customer')->firstOrFail();
    $currency = Currency::query()->where('code', 'AFN')->firstOrFail();

    Shareholder::query()->where('is_active', true)->update(['is_active' => false]);
    foreach ([60, 40] as $percentage) {
        Shareholder::create([
            'name' => 'QA Preview Owner '.$percentage, 'code' => 'QA-PREVIEW-'.$percentage,
            'share_percentage' => $percentage, 'is_active' => true, 'created_by' => $operator->id,
        ]);
    }

    $insertSale = fn (string $number, string $status, string $saleDate, ?string $deliveryDate = null) => Sale::create([
        'sale_no' => $number, 'customer_id' => $customer->id, 'currency_id' => $currency->id,
        'sale_date' => $saleDate, 'delivery_date' => $deliveryDate, 'status' => $status,
        'exchange_rate' => 70, 'grand_total' => 9000, 'usd_grand_total' => 128.57,
    ]);
    $delivered = $insertSale('QA-PREVIEW-DELIVERED', 'delivered', '2026-12-12', '2026-12-13');
    $insertSale('QA-PREVIEW-DRAFT', 'draft', '2026-12-12');
    $insertSale('QA-PREVIEW-OUTSIDE', 'delivered', '2026-12-11', '2026-12-12');

    // Isolate recognition from FIFO; production costing has its own regression suite.
    $this->mock(SaleProfitService::class, function ($mock) use ($delivered) {
        $mock->shouldReceive('calculate')->once()
            ->withArgs(fn (Sale $sale) => $sale->is($delivered))
            ->andReturn([
                'gross_sales_usd' => 128.57, 'gross_sales_usd_precise' => 128.57,
                'actual_available' => true,
                'actual_production_cost_usd' => 96.95,
                'actual_production_cost_usd_precise' => 96.945,
            ]);
    });
    $entryCount = Transaction::query()->count();
    $this->actingAs($operator)->getJson(route('admin.profit-distributions.calculate', [
        'period_start' => '2026-12-12', 'period_end' => '2026-12-12',
    ]))->assertOk()->assertJsonPath('success', true)
        ->assertJsonPath('data.currency_code', 'USD')
        ->assertJsonPath('data.sales_count', 1)
        ->assertJsonPath('data.actual_sales_count', 1)
        ->assertJsonPath('data.estimated_sales_count', 0)
        ->assertJsonPath('data.total_profit', 31.63)
        ->assertJsonPath('data.shareholders.0.amount', 18.98)
        ->assertJsonPath('data.shareholders.1.amount', 12.65);

    expect(ProfitDistribution::query()->count())->toBe(0)
        ->and(ProfitDistributionItem::query()->count())->toBe(0)
        ->and(Transaction::query()->count())->toBe($entryCount);
});
