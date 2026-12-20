<?php

namespace App\Observers;

use App\Services\Ledger\Ledger;
use Illuminate\Contracts\Events\ShouldHandleEventsAfterCommit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;

/**
 * Keeps the shadow ledger in step with transactions and dollar requests. It runs only after the save is
 * committed and swallows every error: the ledger must never get in the way of a payment or a withdrawal.
 * Anything missed here (an error, or a bulk update that skips model events) is filled in by ledger:sync.
 */
class LedgerObserver implements ShouldHandleEventsAfterCommit
{
    public function saved(Model $model): void
    {
        if (! Ledger::enabled()) {
            return;
        }
        try {
            Ledger::sync($model);
        } catch (\Throwable $e) {
            Log::warning('Ledger: could not record a change; ledger:sync will fill it in', [
                'model' => $model::class, 'id' => $model->getKey(), 'error' => $e->getMessage(),
            ]);
        }
    }

    /** A deleted transaction or request no longer counts: its rows are cancelled by a new row. */
    public function deleted(Model $model): void
    {
        $this->saved($model);
    }
}
