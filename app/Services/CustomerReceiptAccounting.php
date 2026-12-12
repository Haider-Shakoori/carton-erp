<?php

namespace App\Services;

use App\Models\AccountingSetting;
use App\Models\JournalEntry;
use App\Models\Sale;
use App\Models\Transaction;
use RuntimeException;

class CustomerReceiptAccounting
{
    public function __construct(private readonly AccountingService $accounting) {}

    public function exchangeRate(Sale $sale): float
    {
        if ($sale->currency?->code === 'USD') {
            return 1.0;
        }

        $rate = (float) $sale->exchange_rate;
        if (! $sale->currency || $rate <= 0) {
            throw new RuntimeException('Sale receipt requires the recorded invoice exchange rate.');
        }

        return $rate;
    }

    public function rootKey(int $transactionId): string
    {
        return 'sale_receipt:'.$transactionId;
    }

    public function post(Sale $sale, Transaction $receipt, float $usdAmount, float $rate): ?JournalEntry
    {
        if (! $this->accounting->enabled() || $usdAmount <= 0) {
            return null;
        }

        $accounts = AccountingSetting::query()->firstOrFail();
        $original = [
            'currency_id' => $receipt->currency_id,
            'original_amount' => (float) $receipt->amount,
            'exchange_rate' => $rate,
        ];

        return $this->accounting->postOrReplace(
            rootKey: $this->rootKey($receipt->id),
            date: $receipt->created_at,
            sourceType: 'customer_payment',
            sourceId: $receipt->id,
            description: 'Customer receipt #'.$receipt->id.' / '.$sale->sale_no,
            businessUnitId: $sale->business_unit_id,
            lines: [
                $original + ['account_id' => $accounts->cash_account_id, 'debit' => $usdAmount],
                $original + ['account_id' => $accounts->receivables_account_id, 'credit' => $usdAmount],
            ],
        );
    }
}
