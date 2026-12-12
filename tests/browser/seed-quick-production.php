<?php

declare(strict_types=1);

// Invoked only by the isolated GitHub Actions Chromium job.
require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

if (! $app->environment('testing') || Illuminate\Support\Facades\DB::connection()->getDatabaseName() !== 'carton_browser_ci') {
    throw new RuntimeException('This browser fixture only runs on the isolated CI database.');
}

$operator = App\Models\User::where('username', 'superadmin')->firstOrFail();
$bom = App\Models\BOM::query()
    ->where('code', 'like', 'BOM-CLIENT-%')
    ->whereHas('items', fn ($query) => $query->where('quantity', '>', 0))
    ->orderBy('id')
    ->firstOrFail();

$order = new App\Models\ProductionOrder([
    'order_number' => 'QA-CHROMIUM-FAST-FINISH',
    'product_id' => $bom->product_id,
    'bom_id' => $bom->id,
    'quantity_ordered' => 100,
    'quantity_planned' => 100,
    'status' => App\Models\ProductionOrder::STATUS_IN_PROGRESS,
    'created_by' => $operator->id,
    'approved_by' => $operator->id,
    'approved_at' => now(),
    'start_date' => today(),
]);

$order->forceFill(['business_unit_id' => $bom->business_unit_id])->save();

echo $order->id, PHP_EOL;
