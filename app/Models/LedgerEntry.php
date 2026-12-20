<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/** One row of the authors' money ledger. Rows are only ever added: a mistake is fixed by a new row. */
class LedgerEntry extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected $casts = [
        'amount_minor' => 'integer',
        'seq' => 'integer',
        'occurred_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Ledger entries cannot be changed. Add a correcting entry instead.'));
        static::deleting(fn () => throw new LogicException('Ledger entries cannot be deleted. Add a correcting entry instead.'));
    }
}
