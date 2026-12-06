<?php

namespace App\Services\Bookstore;

use App\Models\Address;
use App\Models\Book;
use App\Models\BookstoreFormat;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\User;
use App\Services\Cloudinary\CloudinaryMediaUploadService;
use App\Services\Orders\OrderService;
use App\Services\Payments\PaymentService;
use App\Support\WebCheckout;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * The SBA Reads Bookstore: printed books sold on the website only.
 *
 * Stock: placing an order holds copies (stock_reserved). Payment turns them into sales (both counts go down).
 * An order left unpaid for config('bookstore.hold_minutes') is cancelled and its copies go back on sale.
 * Bookstore sales belong to SBA Reads, so they never credit an author's wallet.
 */
class BookstoreService
{
    // ---------------------------------------------------------------- reading

    /**
     * Where a buyer shops. Visitors in Nigeria see naira prices; everyone else ("intl") sees the
     * dollar price, and only editions that have one, since the shop doesn't sell the others abroad.
     */
    public const NIGERIA = 'ng';
    public const INTERNATIONAL = 'intl';

    public static function region(?string $value): string
    {
        return $value === self::INTERNATIONAL ? self::INTERNATIONAL : self::NIGERIA;
    }

    /** Where pickup orders are collected, by region. Staff set these in the admin panel; null means no pickup there. */
    public function pickupAddress(string $region): ?string
    {
        return $region === self::INTERNATIONAL
            ? (\App\Models\AppSetting::get('bookstore_pickup_intl') ?: null)
            : (\App\Models\AppSetting::get('bookstore_pickup_ng') ?: config('bookstore.pickup_address'));
    }

    /** What a reader (or, with $staff, an admin) sees of a bookstore book. */
    public function present(Book $book, bool $staff = false, string $region = self::NIGERIA): array
    {
        $formats = $book->relationLoaded('bookstoreFormats') ? $book->bookstoreFormats : $book->bookstoreFormats()->get();
        if (! $staff && $region === self::INTERNATIONAL) {
            $formats = $formats->filter(fn (BookstoreFormat $f) => $f->price_usd > 0)->values();
        }
        $cover = is_array($book->cover_image) ? ($book->cover_image['public_url'] ?? null) : null;

        $data = [
            'id' => $book->id,
            'slug' => $book->slug,
            'title' => $book->title,
            'author' => $book->display_author,
            'description' => $book->description,
            'categories' => array_values($book->genres ?? []),
            'cover' => $cover,
            'price_from_ngn' => $formats->min('price_ngn'),
            'price_from_usd' => $formats->whereNotNull('price_usd')->min('price_usd'),
            'in_stock' => $formats->contains(fn (BookstoreFormat $f) => $f->available() > 0),
            'formats' => $formats->map(fn (BookstoreFormat $f) => [
                'id' => $f->id,
                'name' => $f->name,
                'price_ngn' => $f->price_ngn,
                'price_usd' => $f->price_usd,
                'available' => $f->available(),
            ] + ($staff ? ['stock_quantity' => $f->stock_quantity, 'stock_reserved' => $f->stock_reserved] : []))->values()->all(),
        ];

        if ($staff) {
            $data += [
                'visible' => ! $book->archived,
                'ref' => $book->bookstore_ref,
                'cover_file' => $book->cover_file,
                'updated_at' => $book->updated_at,
            ];
        }

        return $data;
    }

    /** Bookstore books a reader can see: not hidden, with an edition sold in their region. */
    public function shelf(string $region = self::NIGERIA)
    {
        return Book::bookstore()->where('books.archived', false)
            ->whereHas('bookstoreFormats', fn ($f) => $region === self::INTERNATIONAL ? $f->where('price_usd', '>', 0) : $f)
            ->with('bookstoreFormats');
    }

    /** Every category in use, for the Bookstore's filters. */
    public function categories(string $region = self::NIGERIA): array
    {
        return $this->shelf($region)->get(['books.id', 'books.genres'])
            ->flatMap(fn (Book $b) => $b->genres ?? [])
            ->countBy()->sortDesc()->keys()->values()->all();
    }

    // ---------------------------------------------------------------- buying

    /**
     * Places a bookstore order and starts its payment. Returns the order and the payment page link.
     *
     * @param array{items: array<int, array{format_id:int, quantity:int}>, delivery_type:string, currency:string,
     *              contact_name:string, contact_phone:string, delivery_address?:?string, delivery_state?:?string, delivery_country?:?string} $data
     */
    public function checkout(User $user, array $data): array
    {
        $currency = strtoupper($data['currency']);
        $pickup = $data['delivery_type'] === 'pickup';
        // Dollar orders are the international shop; naira orders the Lagos shop.
        $region = $currency === 'USD' ? self::INTERNATIONAL : self::NIGERIA;
        $pickupAddress = $pickup ? $this->pickupAddress($region) : null;
        if ($pickup && ! $pickupAddress) {
            throw new BookstoreException('Pickup is not available for this order. Please choose delivery.');
        }
        $country = $pickup ? ($region === self::INTERNATIONAL ? 'United States' : 'Nigeria') : trim((string) ($data['delivery_country'] ?? ''));

        // Merge repeated editions so one line can't sneak past the stock check.
        $wanted = [];
        foreach ($data['items'] as $item) {
            $wanted[(int) $item['format_id']] = ($wanted[(int) $item['format_id']] ?? 0) + (int) $item['quantity'];
        }
        ksort($wanted);

        return DB::transaction(function () use ($user, $data, $currency, $pickup, $pickupAddress, $country, $wanted) {
            // Lock the editions (in id order, so two buyers can't deadlock) before counting copies.
            $formats = BookstoreFormat::whereIn('id', array_keys($wanted))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $books = Book::bookstore()->whereIn('books.id', $formats->pluck('book_id'))->get()->keyBy('id');

            $lines = [];
            $subtotal = 0.0;
            foreach ($wanted as $formatId => $quantity) {
                $format = $formats[$formatId] ?? null;
                $book = $format ? ($books[$format->book_id] ?? null) : null;
                if (! $format || ! $book || $book->archived) {
                    throw new BookstoreException('One of the books in your cart is no longer available. Please remove it and try again.');
                }
                if ($quantity > config('bookstore.max_per_item')) {
                    throw new BookstoreException('You can order up to ' . config('bookstore.max_per_item') . " copies of \"{$book->title}\" at a time.");
                }
                $available = $format->available();
                if ($available < $quantity) {
                    throw new BookstoreException($available <= 0
                        ? "\"{$book->title}\" ({$format->name}) is out of stock."
                        : "Only {$available} " . ($available === 1 ? 'copy' : 'copies') . " of \"{$book->title}\" ({$format->name}) left.");
                }
                $unit = $currency === 'USD' ? $format->price_usd : $format->price_ngn;
                if ($currency === 'USD' && ! $unit) {
                    throw new BookstoreException("\"{$book->title}\" ({$format->name}) is only sold in Nigeria. Please remove it from your cart.");
                }
                $lines[] = [$format, $book, $quantity, (float) $unit];
                $subtotal += $unit * $quantity;
            }

            // Delivery within Nigeria is arranged and charged separately; abroad uses the usual rates.
            $shippingUsd = $pickup ? 0.0 : app(OrderService::class)->shippingCostUsd($country, 'delivery');
            $shipping = $currency === 'USD' || $shippingUsd == 0.0
                ? $shippingUsd
                : (float) app(\App\Services\Paystack\CurrencyConversionService::class)->convert($shippingUsd, 'USD', $currency);

            $address = Address::create([
                'user_id' => $user->id,
                'address' => $pickup ? $pickupAddress : trim((string) $data['delivery_address']),
                'city' => $pickup ? ($currency === 'USD' ? 'Pickup' : 'Lagos') : trim((string) ($data['delivery_state'] ?? '')),
                'country' => $country,
                'postal_code' => '00000',
                'is_default' => false,
            ]);

            $order = Order::create([
                'user_id' => $user->id,
                'channel' => 'bookstore',
                'delivery_address_id' => $address->id,
                'delivery_type' => $pickup ? 'pickup' : 'delivery',
                'contact_name' => trim($data['contact_name']),
                'contact_phone' => trim($data['contact_phone']),
                'delivery_state' => $pickup ? ($currency === 'USD' ? 'Pickup' : 'Lagos') : trim((string) ($data['delivery_state'] ?? '')),
                'delivery_country' => $country,
                'total_amount' => round($subtotal + $shipping, 2),
                'platform_fee_amount' => round($subtotal, 2),
                'shipping_cost' => round($shipping, 2),
                'shipping_cost_usd' => $shippingUsd,
                'status' => 'pending',
                'tracking_number' => Order::generateTrackingNumber(),
                'currency' => $currency,
            ]);

            foreach ($lines as [$format, $book, $quantity, $unit]) {
                $format->increment('stock_reserved', $quantity);
                OrderItem::create([
                    'order_id' => $order->id,
                    'book_id' => $book->id,
                    'author_id' => $book->author_id,
                    'bookstore_format_id' => $format->id,
                    'format_name' => $format->name,
                    'quantity' => $quantity,
                    'unit_price' => $unit,
                    'total_price' => round($unit * $quantity, 2),
                    'total_price_usd' => $currency === 'USD' ? round($unit * $quantity, 2) : null,
                    // The bookstore's own stock: SBA Reads keeps the sale and no author is paid.
                    'author_payout_amount' => 0,
                    'author_payout_amount_usd' => null,
                    'platform_fee_amount' => round($unit * $quantity, 2),
                    'payout_status' => 'completed',
                ]);
            }

            $provider = $currency === 'USD' ? 'stripe' : 'paystack';
            $transaction = app(PaymentService::class)->createPayment([
                'amount' => $order->total_amount,
                'currency' => $currency,
                'description' => 'SBA Reads Bookstore order ' . $order->tracking_number,
                'purpose' => 'order',
                'purpose_id' => $order->id,
                'payment_provider' => $provider,
                'stripe_checkout' => $provider === 'stripe' ? WebCheckout::urls('/orders') : null,
                'meta_data' => ['order_id' => $order->id, 'user_id' => $user->id, 'channel' => 'bookstore', 'currency' => $currency],
            ], $user);

            if ($transaction instanceof JsonResponse) {
                Log::warning('Bookstore payment could not start', ['order' => $order->id, 'response' => $transaction->getData(true)]);
                throw new BookstoreException('We could not start your payment. Please try again in a moment.');
            }
            $order->update(['transaction_id' => $transaction->id]);

            return ['order' => $order->fresh('items'), 'authorization_url' => $transaction->payment_client_secret, 'provider' => $provider];
        });
    }

    /**
     * Payment confirmed: copies held by the order become sales. Safe to call more than once.
     * A payment that arrives after the hold ran out still counts: the copies are taken from stock.
     */
    public function markPaid(Order $order): void
    {
        DB::transaction(function () use ($order) {
            $order = Order::whereKey($order->id)->lockForUpdate()->first();
            if (! $order || ! in_array($order->status, ['pending', 'cancelled'], true)) {
                return;
            }
            $wasHeld = $order->status === 'pending';
            foreach ($order->items()->whereNotNull('bookstore_format_id')->get() as $item) {
                $format = BookstoreFormat::whereKey($item->bookstore_format_id)->lockForUpdate()->first();
                if (! $format) {
                    continue;
                }
                $format->update([
                    'stock_reserved' => $wasHeld ? max(0, $format->stock_reserved - $item->quantity) : $format->stock_reserved,
                    'stock_quantity' => max(0, $format->stock_quantity - $item->quantity),
                ]);
            }
            $order->update(['status' => 'paid']);
            if (! $wasHeld) {
                Log::warning('Bookstore order paid after its hold expired; copies taken from stock', ['order' => $order->id]);
            }
        });
    }

    /** Staff changed an order's status: give copies back when an order is cancelled. */
    public function statusChanged(Order $order, string $from, string $to): void
    {
        if ($to !== 'cancelled' || $from === 'cancelled') {
            return;
        }
        DB::transaction(function () use ($order, $from) {
            foreach ($order->items()->whereNotNull('bookstore_format_id')->get() as $item) {
                $format = BookstoreFormat::whereKey($item->bookstore_format_id)->lockForUpdate()->first();
                if (! $format) {
                    continue;
                }
                $from === 'pending'
                    ? $format->update(['stock_reserved' => max(0, $format->stock_reserved - $item->quantity)])
                    : $format->increment('stock_quantity', $item->quantity); // paid then cancelled: the copies are back on the shelf
            }
        });
    }

    /** Cancels bookstore orders left unpaid past the hold, putting their copies back on sale. */
    public function releaseUnpaid(): int
    {
        $count = 0;
        Order::where('channel', 'bookstore')->where('status', 'pending')
            ->where('created_at', '<', now()->subMinutes(config('bookstore.hold_minutes')))
            ->orderBy('id')->each(function (Order $order) use (&$count) {
                DB::transaction(function () use ($order, &$count) {
                    $fresh = Order::whereKey($order->id)->lockForUpdate()->first();
                    if ($fresh?->status !== 'pending') {
                        return;
                    }
                    $this->statusChanged($fresh, 'pending', 'cancelled');
                    $fresh->update(['status' => 'cancelled']);
                    $count++;
                });
            });

        return $count;
    }

    // ---------------------------------------------------------------- managing

    /** The account that owns bookstore books. */
    public function owner(): User
    {
        $email = config('bookstore.owner_email');

        return User::where('email', $email)->first() ?? User::forceCreate([
            'name' => 'SBA Reads Bookstore',
            'email' => $email,
            'password' => Hash::make(Str::random(40)),
            'account_type' => 'reader',
            'default_login' => 'email',
            'email_verified_at' => now(),
        ]);
    }

    /**
     * Creates or updates a bookstore book from the admin form.
     *
     * @param array{title:string, author?:?string, description?:?string, categories?:array, visible?:bool,
     *              formats: array<int, array{id?:?int, name:string, price_ngn:float, price_usd?:?float, stock_quantity:int}>} $data
     */
    public function save(?Book $book, array $data, ?UploadedFile $cover = null): Book
    {
        return DB::transaction(function () use ($book, $data, $cover) {
            $fields = [
                'title' => trim($data['title']),
                'display_author' => trim((string) ($data['author'] ?? '')) ?: null,
                'description' => trim((string) ($data['description'] ?? '')),
                'genres' => array_values(array_unique(array_filter(array_map('trim', $data['categories'] ?? [])))),
                'archived' => ! ($data['visible'] ?? true),
            ];
            $book = $book ? tap($book)->update($fields) : $this->createBook($fields + ['bookstore_ref' => $data['ref'] ?? null]);

            $keep = [];
            foreach (array_values($data['formats']) as $i => $f) {
                $format = ! empty($f['id'])
                    ? $book->bookstoreFormats()->whereKey($f['id'])->first()
                    : $book->bookstoreFormats()->where('name', $f['name'])->first();
                $values = [
                    'name' => trim($f['name']),
                    'price_ngn' => $f['price_ngn'],
                    'price_usd' => ($f['price_usd'] ?? null) ?: null,
                    'stock_quantity' => (int) $f['stock_quantity'],
                    'position' => $i,
                ];
                $format = $format ? tap($format)->update($values) : $book->bookstoreFormats()->create($values);
                $keep[] = $format->id;
            }
            // Editions removed in the form go, unless an order still points at them (then they're hidden by zero stock).
            $book->bookstoreFormats()->whereNotIn('id', $keep)->get()->each(function (BookstoreFormat $f) {
                OrderItem::where('bookstore_format_id', $f->id)->exists() ? $f->update(['stock_quantity' => 0]) : $f->delete();
            });

            if ($cover) {
                $this->setCover($book, $cover);
            }

            return $book->fresh('bookstoreFormats');
        });
    }

    /** Uploads a cover image and puts it on the book. */
    public function setCover(Book $book, UploadedFile $file): void
    {
        $upload = app(CloudinaryMediaUploadService::class)->upload($file, 'book_cover');
        if ($upload instanceof JsonResponse) {
            throw new BookstoreException('The cover could not be uploaded: ' . ($upload->getData(true)['error'] ?? 'please try again.'));
        }
        $book->update(['cover_image' => ['public_url' => (string) $upload['url'], 'public_id' => $upload['public_id']]]);
    }

    protected function createBook(array $fields): Book
    {
        $slug = Str::slug($fields['title']) ?: 'book';
        $base = $slug;
        for ($n = 2; Book::withoutGlobalScopes()->withTrashed()->where('slug', $slug)->exists(); $n++) {
            $slug = "{$base}-{$n}";
        }

        $book = Book::create($fields + [
            'slug' => $slug,
            'author_id' => $this->owner()->id,
            'is_bookstore' => true,
            'has_physical' => true,
            'status' => 'approved',
            'approved_at' => now(),
            'currency' => 'NGN',
            'actual_price' => 0,
            'table_of_contents' => [],
            'ios_available' => false,
        ]);
        $book->update(['product_id' => "sbareads.bookstore.{$book->id}"]);

        return $book;
    }

    // ---------------------------------------------------------------- importing

    /**
     * Imports the bookstore sheet: one row per edition, grouped into books by "ref".
     * Re-importing updates titles, prices and descriptions; stock is changed only where the sheet gives a number,
     * and new editions without one start at $defaultStock. With $dryRun nothing is saved.
     *
     * Large sheets are imported in batches ($offset/$limit count books, not rows) so each request stays short;
     * the report says where the next batch starts (next_offset), or null when done.
     *
     * @param array<int, array<string, string>> $rows
     */
    public function import(array $rows, int $defaultStock, bool $dryRun, int $offset = 0, ?int $limit = null): array
    {
        $report = ['books' => 0, 'new_books' => 0, 'updated_books' => 0, 'editions' => 0, 'skipped' => [], 'need_cover' => [], 'total_books' => 0, 'next_offset' => null];
        $groups = [];
        foreach ($rows as $i => $row) {
            $row = array_change_key_case(array_map(fn ($v) => is_string($v) ? trim($v) : $v, $row), CASE_LOWER);
            $line = $i + 2; // the sheet's row number, after its header
            $price = $this->number($row['price_ngn'] ?? null);
            if (($row['title'] ?? '') === '' || ! $price) {
                $report['skipped'][] = "Row {$line}: " . (($row['title'] ?? '') === '' ? 'no title' : "no naira price for \"{$row['title']}\"");
                continue;
            }
            $ref = ($row['ref'] ?? '') !== '' ? $row['ref'] : 'sheet-' . Str::slug($row['title'] . ' ' . ($row['author'] ?? ''));
            $groups[$ref][] = $row;
        }

        $report['total_books'] = count($groups);
        if ($offset > 0) {
            $report['skipped'] = []; // reported once, with the first batch
        }
        if ($limit !== null) {
            $report['next_offset'] = $offset + $limit < count($groups) ? $offset + $limit : null;
            $groups = array_slice($groups, $offset, $limit, true);
        }

        $run = function () use ($groups, $defaultStock, &$report) {
            foreach ($groups as $ref => $editions) {
                $first = $editions[0];
                $book = Book::bookstore()->withTrashed()->where('bookstore_ref', $ref)->first();
                $book?->trashed() && $book->restore();
                $formats = [];
                foreach ($editions as $row) {
                    $name = $this->formatName($row['format'] ?? '');
                    $existing = $book?->bookstoreFormats()->where('name', $name)->first();
                    $stock = $this->number($row['stock'] ?? null);
                    $formats[] = [
                        'id' => $existing?->id,
                        'name' => $name,
                        'price_ngn' => $this->number($row['price_ngn']),
                        // A sheet without a price_usd column leaves dollar prices as they are; a blank cell removes one.
                        'price_usd' => array_key_exists('price_usd', $row) ? $this->number($row['price_usd']) : $existing?->price_usd,
                        'stock_quantity' => $stock !== null ? (int) $stock : ($existing ? $existing->stock_quantity : $defaultStock),
                    ];
                }
                // Keep any edition already on the book that this sheet doesn't mention.
                foreach ($book?->bookstoreFormats ?? [] as $kept) {
                    if (! collect($formats)->contains('id', $kept->id)) {
                        $formats[] = ['id' => $kept->id, 'name' => $kept->name, 'price_ngn' => $kept->price_ngn, 'price_usd' => $kept->price_usd, 'stock_quantity' => $kept->stock_quantity];
                    }
                }
                // Columns the sheet doesn't have keep the book's current values (e.g. a price-only sheet).
                $has = fn (string $column) => array_key_exists($column, $first);
                $visible = $has('visible')
                    ? ! in_array(strtolower((string) $first['visible']), ['no', 'n', '0', 'false', 'hidden'], true)
                    : ($book ? ! $book->archived : true);
                $saved = $this->save($book, [
                    'ref' => $ref,
                    'title' => $first['title'],
                    'author' => $has('author') ? $first['author'] : $book?->display_author,
                    'description' => $has('description') ? $first['description'] : ($book?->description ?? ''),
                    'categories' => $has('categories') ? (array_map('trim', preg_split('/[;,]/', (string) $first['categories'])) ?: []) : ($book?->genres ?? []),
                    'visible' => $visible,
                    'formats' => $formats,
                ]);
                if (($first['cover_file'] ?? '') !== '') {
                    $saved->update(['cover_file' => $first['cover_file']]);
                }
                $report[$book ? 'updated_books' : 'new_books']++;
                $report['books']++;
                $report['editions'] += count($editions);
                if (empty($saved->cover_image['public_url'] ?? null)) {
                    $report['need_cover'][] = $saved->title . ($saved->cover_file ? " (file: {$saved->cover_file})" : ' (no cover file named)');
                }
            }
        };

        if ($dryRun) {
            // Run everything, then undo it, so the preview is exactly what an import would do.
            DB::beginTransaction();
            try {
                $run();
            } finally {
                DB::rollBack();
            }
        } else {
            DB::transaction($run);
        }

        return $report;
    }

    /**
     * Puts uploaded cover images on the books whose sheet named that file. Returns what matched.
     *
     * @param UploadedFile[] $files
     */
    public function attachCovers(array $files): array
    {
        $result = ['matched' => [], 'unmatched' => []];
        foreach ($files as $file) {
            $name = $file->getClientOriginalName();
            $books = Book::bookstore()->whereRaw('LOWER(cover_file) = ?', [mb_strtolower($name)])->get();
            if ($books->isEmpty()) {
                $result['unmatched'][] = $name;
                continue;
            }
            foreach ($books as $book) {
                $this->setCover($book, $file);
                $result['matched'][] = $book->title;
            }
        }

        return $result;
    }

    /**
     * Reads a bookstore CSV (header row first) into rows keyed by lower-case column name.
     *
     * @return array<int, array<string, string>>|null null when it isn't a CSV with a header row
     */
    public static function readCsv(string $path): ?array
    {
        $handle = @fopen($path, 'r');
        if (! $handle) {
            return null;
        }
        $header = fgetcsv($handle);
        if (! $header || count($header) < 2) {
            fclose($handle);

            return null;
        }
        $header = array_map(fn ($h) => strtolower(trim(preg_replace('/^\xEF\xBB\xBF/', '', (string) $h))), $header);
        $rows = [];
        while (($line = fgetcsv($handle)) !== false) {
            if (count(array_filter($line, fn ($c) => trim((string) $c) !== '')) === 0) {
                continue;
            }
            $rows[] = array_combine($header, array_pad(array_slice($line, 0, count($header)), count($header), ''));
        }
        fclose($handle);

        return $rows;
    }

    protected function number($value): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }
        $n = (float) str_replace([',', '₦', '$', ' '], '', (string) $value);

        return $n > 0 ? round($n, 2) : ($n === 0.0 && is_numeric(str_replace(',', '', (string) $value)) ? 0.0 : null);
    }

    protected function formatName(string $value): string
    {
        $v = strtolower(preg_replace('/[^a-z]/i', '', $value));

        return match (true) {
            $v === '' || str_starts_with($v, 'paper') => 'Paperback',
            str_starts_with($v, 'hard') => 'Hardback',
            default => Str::title(trim($value)),
        };
    }
}
