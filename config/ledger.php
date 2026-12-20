<?php

return [
    // Shadow mode: record every money change in the ledger alongside the existing wallet, without
    // using it for balances or payouts yet. LEDGER_SHADOW=false stops the recording instantly.
    'shadow' => filter_var(env('LEDGER_SHADOW', true), FILTER_VALIDATE_BOOLEAN),
];
