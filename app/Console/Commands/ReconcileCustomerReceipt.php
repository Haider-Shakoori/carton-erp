<?php

namespace App\Console\Commands;

use App\Models\AccountingSetting;
use App\Models\FiscalPeriod;
use App\Models\JournalEntry;
use App\Models\Sale;
use App\Models\Transaction;
use App\Services\AccountingService;
use App\Services\CustomerReceiptAccounting;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class ReconcileCustomerReceipt extends Command
{
    protected $signature = 'accounting:reconcile-customer-receipt
                            {sale : Exact sale number}
                            {receipt : Original transaction ID}
                            {--business= : Business unit ID, required}
                            {--post : Post the missing journal; default is dry run}';

    protected $description = 'Reconcile one legacy customer receipt without editing its source or sale';

    public function handle(CustomerReceiptAccounting $receipts, AccountingService $accounting): int
    {
        $business = filter_var($this->option('business'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $id = filter_var($this->argument('receipt'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (! $business || ! $id || ! $accounting->enabled()) {
            $this->error('Require an explicit business unit, original receipt ID and enabled accounting.');

            return self::FAILURE;
        }

        try {
            return DB::transaction(function () use ($business, $id, $receipts) {
                $sale = Sale::forBusinessUnit($business)->with('currency')
                    ->where('sale_no', $this->argument('sale'))->lockForUpdate()->sole();
                $receipt = Transaction::forBusinessUnit($business)->lockForUpdate()->findOrFail($id);
                if (! in_array($sale->status, ['confirmed', 'delivered'], true)
                    || $receipt->table_name !== 'sales' || (int) $receipt->table_row_id !== $sale->id
                    || $receipt->type !== 'sale' || $receipt->transaction_type !== 'credit'
                    || $receipt->status !== 'active' || ! $receipt->is_cash || ! $receipt->is_visible
                    || (int) $receipt->account_id !== (int) $sale->customer_id
                    || (int) $receipt->currency_id !== (int) $sale->currency_id
                    || ! $sale->confirmed_at || ! $receipt->created_at
                    || ! $receipt->created_at->gt($sale->confirmed_at)) {
                    throw new RuntimeException('Not an active cash receipt recorded after confirmation of this sale.');
                }

                $journal = fn (string $key) => JournalEntry::forBusinessUnit($business)
                    ->where('source_root_key', $key);
                if ($journal($receipts->rootKey($id))->exists()) {
                    $this->info('Receipt journal already exists; no changes made.');

                    return self::SUCCESS;
                }

                // Deliberately refuse to infer ambiguous allocations. This tool handles
                // one unmapped legacy receipt with no confirmation advance.
                $credits = Transaction::forBusinessUnit($business)
                    ->where('table_name', 'sales')->where('table_row_id', $sale->id)
                    ->where('transaction_type', 'credit')->where('status', 'active')
                    ->lockForUpdate()->pluck('id');
                if ($receipt->usd_amount !== null || $credits->count() !== 1 || (int) $credits->first() !== $id
                    || $journal('sale_advance:'.$sale->id)->exists()) {
                    throw new RuntimeException('Existing receipts or advance postings require manual accounting review.');
                }

                $accounts = AccountingSetting::query()->firstOrFail();
                $invoice = $journal('sale_invoice:'.$sale->id)->where('status', 'posted')->sole();
                $principal = (float) $invoice->lines()
                    ->where('gl_account_id', $accounts->receivables_account_id)->sum('debit_usd');
                $rate = $receipts->exchangeRate($sale);
                $amount = (float) $receipt->amount;
                $usd = round($amount / $rate, 2);
                if ($usd <= 0 || $usd > $principal || round($principal, 2) !== (float) $sale->usd_grand_total
                    || $amount !== (float) $sale->advance_payment || $usd !== (float) $sale->usd_advance_payment
                    || round($principal - $usd, 2) !== (float) $sale->usd_due_amount
                    || round((float) $sale->grand_total - $amount, 2) !== (float) $sale->due_amount) {
                    throw new RuntimeException('Original receipt, customer balance and GL invoice do not reconcile.');
                }

                $date = $receipt->created_at->toDateString();
                $period = FiscalPeriod::query()->whereDate('starts_on', '<=', $date)
                    ->whereDate('ends_on', '>=', $date)->first();
                if (! $period || $period->status !== 'open') {
                    throw new RuntimeException('Original receipt period is not open; no changes made.');
                }

                $this->info(sprintf('%s receipt #%d: DR Cash / CR Receivables USD %.2f (%s).',
                    $this->option('post') ? 'Posting' : 'Dry run', $id, $usd, $date));

                if ($this->option('post')) {
                    $entry = $receipts->post($sale, $receipt, $usd, $rate);
                    if (! $entry) {
                        throw new RuntimeException('Accounting did not create the receipt journal.');
                    }
                    $this->info('Posted '.$entry->entry_no.'. Source records unchanged.');
                }

                return self::SUCCESS;
            });
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
    }
}
