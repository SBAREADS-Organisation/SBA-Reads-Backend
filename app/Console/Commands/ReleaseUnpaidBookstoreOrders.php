<?php

namespace App\Console\Commands;

use App\Services\Bookstore\BookstoreService;
use Illuminate\Console\Command;

class ReleaseUnpaidBookstoreOrders extends Command
{
    protected $signature = 'bookstore:release-unpaid';

    protected $description = 'Cancel SBA Reads Bookstore orders left unpaid and put their copies back on sale';

    public function handle(BookstoreService $bookstore): int
    {
        $count = $bookstore->releaseUnpaid();
        $this->info("Released {$count} unpaid bookstore order(s).");

        return self::SUCCESS;
    }
}
