<?php

use App\Http\Controllers\Admin\TransactionsController;
use App\Models\Account;
use App\Models\AccountingSetting;
use App\Models\Currency;
use App\Models\FiscalPeriod;
use App\Models\JournalEntry;
use App\Models\Sale;
use App\Models\Transaction;
use App\Models\User;
use App\Services\AccountingService;
use App\Services\CustomerReceiptAccounting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

function customerReceiptSaleFixture(): Sale
{
    $user = User::factory()->create();
    auth()->login($user);
    $currency = Currency::query()->firstOrCreate(['code' => 'AFN'], [
        'name' => 'Afghan Afghani', 'symbol' => 'AFN', 'country' => 'Afghanistan',
        'exchange_rate' => 82, 'is_active' => true,
    ]);
    $customer = Account::create([
        'name' => 'Receipt QA customer', 'code' => 'QA-RECEIPT', 'account_type' => 'customer',
        'is_active' => true, 'created_by' => $user->id,
    ]);
    $sale = Sale::create([
        'sale_no' => 'QA-RECEIPT-1', 'customer_id' => $customer->id, 'currency_id' => $currency->id,
        'sale_date' => now()->toDateString(), 'confirmed_at' => now()->subMinute(), 'status' => 'confirmed',
        'exchange_rate' => 70, 'grand_total' => 9000, 'usd_grand_total' => 128.57,
        'due_amount' => 9000, 'usd_due_amount' => 128.57,
    ]);

    app(AccountingService::class)->postSaleInvoice($sale);

    return $sale;
}

function submitCustomerReceipt(Sale $sale, float $amount): \Illuminate\Http\JsonResponse
{
    $request = Request::create(route('admin.transactions.store'), 'POST', [
        'sale_id' => $sale->id, 'account_id' => $sale->customer_id, 'currency_id' => $sale->currency_id,
        'transaction_type' => 'credit', 'amount' => $amount,
    ], server: ['HTTP_ACCEPT' => 'application/json']);
    // The controller's validation uses the request's validation service.
    return app(TransactionsController::class)->store($request);
}

it('posts each linked receipt once by original transaction ID and settles rounding against the recorded invoice FX', function () {
    $sale = customerReceiptSaleFixture();
    $response = submitCustomerReceipt($sale, 3000);
    expect($response->getStatusCode())->toBe(200);
    $id = $response->getData()->transaction->id;
    $entry = JournalEntry::where('source_root_key', 'sale_receipt:'.$id)->with('lines')->sole();
    $accounts = AccountingSetting::query()->firstOrFail();
    $lines = $entry->lines->keyBy('gl_account_id');
    expect((int) $entry->source_id)->toBe((int) $id)
        ->and($entry->business_unit_id)->toBe($sale->business_unit_id)
        ->and((float) $lines[$accounts->cash_account_id]->debit_usd)->toBe(42.86)
        ->and((float) $lines[$accounts->receivables_account_id]->credit_usd)->toBe(42.86)
        ->and((float) $lines[$accounts->cash_account_id]->original_amount)->toBe(3000.0)
        ->and((float) $lines[$accounts->cash_account_id]->exchange_rate)->toBe(70.0)
        ->and((float) $sale->fresh()->due_amount)->toBe(6000.0)
        ->and((float) $sale->fresh()->usd_due_amount)->toBe(85.71);

    $same = app(CustomerReceiptAccounting::class)->post($sale, Transaction::findOrFail($id), 42.86, 70);
    expect($same->id)->toBe($entry->id);
    expect(submitCustomerReceipt($sale, 3000)->getStatusCode())->toBe(200);
    expect(submitCustomerReceipt($sale, 3000)->getStatusCode())->toBe(200);
    expect((float) $sale->fresh()->usd_due_amount)->toBe(0.0)
        ->and(JournalEntry::where('source_type', 'customer_payment')->count())->toBe(3);
    expect(round((float) DB::table('journal_lines')->where('gl_account_id', $accounts->cash_account_id)->sum('debit_usd'), 2))->toBe(128.57)
        ->and(round((float) DB::table('journal_lines')->where('gl_account_id', $accounts->receivables_account_id)->sum('credit_usd'), 2))->toBe(128.57);
});

it('rolls back receipt and subledger changes when the journal cannot post', function () {
    $sale = customerReceiptSaleFixture();
    FiscalPeriod::query()->whereDate('starts_on', '<=', today())->whereDate('ends_on', '>=', today())->update(['status' => 'closed']);

    expect(submitCustomerReceipt($sale, 3000)->getStatusCode())->toBe(500);
    expect(Transaction::where('table_name', 'sales')->where('table_row_id', $sale->id)->count())->toBe(0)
        ->and((float) $sale->fresh()->due_amount)->toBe(9000.0)
        ->and(JournalEntry::where('source_type', 'customer_payment')->count())->toBe(0);
});

it('dry runs and then repairs one traceable legacy receipt without altering or duplicating source transactions', function () {
    $sale = customerReceiptSaleFixture();
    $receipt = Transaction::create([
        'type' => 'sale', 'table_name' => 'sales', 'table_row_id' => $sale->id,
        'account_id' => $sale->customer_id, 'currency_id' => $sale->currency_id, 'amount' => 3000,
        'transaction_type' => 'credit', 'is_cash' => true, 'is_visible' => true,
        'status' => 'active', 'created_by' => auth()->id(),
    ]);
    $sale->update(['advance_payment' => 3000, 'usd_advance_payment' => 42.86, 'due_amount' => 6000, 'usd_due_amount' => 85.71]);
    $receiptBefore = $receipt->fresh()->getRawOriginal();
    $saleBefore = $sale->fresh()->getRawOriginal();
    $args = ['sale' => $sale->sale_no, 'receipt' => $receipt->id, '--business' => $sale->business_unit_id];
    $query = fn () => JournalEntry::where('source_root_key', 'sale_receipt:'.$receipt->id);

    $this->artisan('accounting:reconcile-customer-receipt', $args)->assertSuccessful();
    expect($query()->count())->toBe(0);
    $this->artisan('accounting:reconcile-customer-receipt', $args + ['--post' => true])->assertSuccessful();
    $this->artisan('accounting:reconcile-customer-receipt', $args + ['--post' => true])->assertSuccessful();
    expect($query()->count())->toBe(1)
        ->and((float) $query()->sole()->lines->sum('credit_usd'))->toBe(42.86)
        ->and($sale->fresh()->getRawOriginal())->toBe($saleBefore)
        ->and($receipt->fresh()->getRawOriginal())->toBe($receiptBefore);
});
