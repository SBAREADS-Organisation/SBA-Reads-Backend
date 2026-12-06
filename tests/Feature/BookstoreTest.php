<?php

namespace Tests\Feature;

use App\Models\Book;
use App\Models\BookstoreFormat;
use App\Models\Order;
use App\Models\User;
use App\Services\Bookstore\BookstoreService;
use App\Services\Payments\PaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** The SBA Reads Bookstore: printed books sold on the website only. */
class BookstoreTest extends TestCase
{
    use RefreshDatabase;

    private array $payments = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['admin', 'superadmin', 'manager', 'author', 'user'] as $role) {
            Role::findOrCreate($role, 'api');
        }
        Mail::fake();

        $payments = Mockery::mock(PaymentService::class);
        $payments->shouldReceive('createPayment')->andReturnUsing(function (array $data) {
            $this->payments[] = $data;

            return new \App\Models\Transaction(['payment_intent_id' => 'pi_test', 'payment_client_secret' => 'https://pay.example/checkout']);
        });
        $this->app->instance(PaymentService::class, $payments);
    }

    private function admin(): User
    {
        $admin = User::factory()->create(['account_type' => 'reader']);
        $admin->assignRole('admin');

        return $admin;
    }

    /** A visible bookstore book with a paperback (and optionally a hardback with a dollar price). */
    private function stocked(string $title = 'Atomic Habits', int $paperbacks = 5, ?float $hardbackUsd = null): Book
    {
        $formats = [['name' => 'Paperback', 'price_ngn' => 12000, 'price_usd' => null, 'stock_quantity' => $paperbacks]];
        if ($hardbackUsd) {
            $formats[] = ['name' => 'Hardback', 'price_ngn' => 20000, 'price_usd' => $hardbackUsd, 'stock_quantity' => 3];
        }

        return app(BookstoreService::class)->save(null, ['title' => $title, 'author' => 'James Clear', 'description' => 'Tiny changes.', 'categories' => ['Self-Help'], 'visible' => true, 'formats' => $formats]);
    }

    private function order(array $items, array $extra = []): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/bookstore/checkout', $extra + [
            'items' => $items, 'delivery_type' => 'pickup', 'currency' => 'NGN', 'contact_name' => 'Ada Obi', 'contact_phone' => '08012345678',
        ]);
    }

    #[Test]
    public function bookstore_books_never_appear_in_the_app_or_ebook_catalogue(): void
    {
        $printed = $this->stocked('Atomic Habits');
        $ebook = Book::factory()->create(['status' => 'approved', 'title' => 'An Ebook']);
        Sanctum::actingAs(User::factory()->create(['account_type' => 'reader']));

        $catalogue = $this->getJson('/api/books?items_per_page=100')->assertOk()->getContent();
        $this->assertStringNotContainsString('Atomic Habits', $catalogue);
        $this->assertStringNotContainsString('Atomic Habits', $this->getJson('/api/books?search=atomic')->getContent());
        $this->assertNotSame(200, $this->getJson("/api/books/{$printed->id}")->status());
        $this->assertNull(Book::find($printed->id));
        $this->assertNotNull(Book::find($ebook->id));

        $this->getJson('/api/bookstore/books')->assertOk()
            ->assertJsonPath('data.books.0.title', 'Atomic Habits')
            ->assertJsonPath('data.books.0.author', 'James Clear')
            ->assertJsonPath('data.books.0.formats.0.available', 5)
            ->assertJsonMissingPath('data.books.0.formats.0.stock_quantity');
        $this->getJson("/api/bookstore/books/{$printed->slug}")->assertOk()->assertJsonPath('data.book.id', $printed->id);
        $this->getJson("/api/bookstore/books/{$ebook->id}")->assertNotFound();
        $this->getJson('/api/bookstore/info')->assertOk()->assertJsonPath('data.categories.0', 'Self-Help')
            ->assertJsonPath('data.pickup_address', config('bookstore.pickup_address'));
    }

    #[Test]
    public function admins_add_edit_restock_and_hide_bookstore_books(): void
    {
        Sanctum::actingAs(User::factory()->create(['account_type' => 'reader']));
        $this->postJson('/api/admin/bookstore/books', [])->assertForbidden();

        Sanctum::actingAs($this->admin());
        $id = $this->postJson('/api/admin/bookstore/books', [
            'title' => 'Purpose in Crisis', 'author' => 'Dr. Samuel Ekundayo', 'categories' => ['Faith'],
            'formats' => [['name' => 'Paperback', 'price_ngn' => 5000, 'stock_quantity' => 4]],
        ])->assertCreated()->json('data.book.id');

        // The admin form sends editions as JSON alongside a file field.
        $format = BookstoreFormat::where('book_id', $id)->first();
        $this->post("/api/admin/bookstore/books/{$id}", [
            'title' => 'Purpose in Crisis', 'author' => 'Dr. Samuel Ekundayo', 'categories' => 'Faith, Self-Help', 'visible' => '1',
            'formats' => json_encode([
                ['id' => $format->id, 'name' => 'Paperback', 'price_ngn' => 5500, 'stock_quantity' => 10],
                ['name' => 'Hardback', 'price_ngn' => 9000, 'price_usd' => 15, 'stock_quantity' => 2],
            ]),
        ], ['Accept' => 'application/json'])->assertOk()
            ->assertJsonPath('data.book.formats.0.price_ngn', 5500)
            ->assertJsonPath('data.book.formats.1.name', 'Hardback')
            ->assertJsonPath('data.book.categories', ['Faith', 'Self-Help']);

        $this->postJson("/api/admin/bookstore/books/{$id}/quick", ['format_id' => $format->id, 'stock_quantity' => 7])->assertOk()
            ->assertJsonPath('data.book.formats.0.stock_quantity', 7);
        $this->postJson("/api/admin/bookstore/books/{$id}/quick", ['visible' => false])->assertOk()->assertJsonPath('data.book.visible', false);
        $this->getJson('/api/bookstore/books')->assertJsonCount(0, 'data.books');
        $this->getJson('/api/admin/bookstore/books?filter=hidden')->assertJsonPath('data.books.0.id', $id)->assertJsonPath('data.stats.copies', 9);

        $this->postJson('/api/admin/bookstore/books', ['title' => 'No price', 'formats' => [['name' => 'Paperback', 'price_ngn' => 0, 'stock_quantity' => 1]]])
            ->assertStatus(422)->assertJsonPath('error', 'The naira price must be at least ₦100.');
    }

    #[Test]
    public function the_sheet_imports_previews_and_reimports_without_losing_stock(): void
    {
        Sanctum::actingAs($this->admin());
        $csv = "\xEF\xBB\xBFref,title,author,categories,format,price_ngn,price_usd,stock,visible,cover_file,description\n"
            . "wc-1,Making it Big,Femi Otedola,Self-Help,Paperback,23000,,,yes,Making it Big.jpg,A story\n"
            . "wc-1,Making it Big,Femi Otedola,Self-Help,Hardback,33000,24.99,2,yes,Making it Big.jpg,A story\n"
            . "wc-2,Drift,Rev. Kayode Ijisesan,Faith; Self-Help,Paperback,7000,,,yes,,\n"
            . "wc-3,,Nobody,,Paperback,5000,,,yes,,\n";
        $file = fn () => UploadedFile::fake()->createWithContent('bookstore.csv', $csv);

        $this->post('/api/admin/bookstore/import', ['file' => $file(), 'default_stock' => 5, 'preview' => '1'], ['Accept' => 'application/json'])->assertOk()
            ->assertJsonPath('data.new_books', 2)->assertJsonPath('data.editions', 3)->assertJsonCount(1, 'data.skipped');
        $this->assertSame(0, Book::bookstore()->count(), 'a preview saves nothing');

        $this->post('/api/admin/bookstore/import', ['file' => $file(), 'default_stock' => 5], ['Accept' => 'application/json'])->assertOk()
            ->assertJsonPath('data.new_books', 2)->assertJsonCount(2, 'data.need_cover');
        $big = Book::bookstore()->where('bookstore_ref', 'wc-1')->first();
        $this->assertSame('Femi Otedola', $big->display_author);
        $this->assertSame([5, 2], $big->bookstoreFormats->pluck('stock_quantity')->all());
        $this->assertSame(24.99, $big->bookstoreFormats[1]->price_usd);
        $this->assertSame(['Faith', 'Self-Help'], Book::bookstore()->where('bookstore_ref', 'wc-2')->first()->genres);

        // Staff sold some and restocked; a re-import with new prices must not undo their counts.
        $big->bookstoreFormats[0]->update(['stock_quantity' => 11]);
        $this->post('/api/admin/bookstore/import', ['file' => UploadedFile::fake()->createWithContent('b.csv', str_replace('23000', '25000', $csv)), 'default_stock' => 5], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('data.updated_books', 2)->assertJsonPath('data.new_books', 0);
        $big->refresh()->load('bookstoreFormats');
        $this->assertSame(25000.0, $big->bookstoreFormats[0]->price_ngn);
        $this->assertSame(11, $big->bookstoreFormats[0]->stock_quantity);
        $this->assertSame(2, Book::bookstore()->count());
    }

    #[Test]
    public function big_sheets_import_in_batches(): void
    {
        Sanctum::actingAs($this->admin());
        $csv = "ref,title,author,format,price_ngn\n";
        foreach (range(1, 5) as $n) {
            $csv .= "b{$n},Book {$n},Writer,Paperback,5000\n";
        }
        $csv .= "b5,Book 5,Writer,Hardback,9000\n,,Nobody,Paperback,\n";
        $send = fn (int $offset, bool $preview = false) => $this->post('/api/admin/bookstore/import', [
            'file' => UploadedFile::fake()->createWithContent('s.csv', $csv), 'default_stock' => 2, 'offset' => $offset, 'limit' => 2, 'preview' => $preview ? '1' : '0',
        ], ['Accept' => 'application/json'])->assertOk();

        $send(0, true)->assertJsonPath('data.total_books', 5)->assertJsonPath('data.next_offset', 2)->assertJsonPath('data.books', 2);
        $this->assertSame(0, Book::bookstore()->count());

        $first = $send(0);
        $first->assertJsonPath('data.next_offset', 2)->assertJsonCount(1, 'data.skipped')->assertJsonPath('message', 'Importing…');
        $send(2)->assertJsonPath('data.next_offset', 4)->assertJsonCount(0, 'data.skipped');
        $send(4)->assertJsonPath('data.next_offset', null)->assertJsonPath('data.books', 1)->assertJsonPath('data.editions', 2)->assertJsonPath('message', 'Import finished.');
        $this->assertSame(5, Book::bookstore()->count());
        $this->assertSame(6, BookstoreFormat::count());
        $send(0)->assertJsonPath('data.updated_books', 2)->assertJsonPath('data.new_books', 0); // running again updates, never duplicates
        $this->assertSame(5, Book::bookstore()->count());
    }

    #[Test]
    public function an_order_holds_copies_and_payment_turns_them_into_sales_without_paying_an_author(): void
    {
        $book = $this->stocked('Atomic Habits', 3);
        $format = $book->bookstoreFormats[0];
        $buyer = User::factory()->create(['account_type' => 'reader']);
        Sanctum::actingAs($buyer);

        $this->order([['format_id' => $format->id, 'quantity' => 4]])->assertStatus(422)->assertJsonPath('error', 'Only 3 copies of "Atomic Habits" (Paperback) left.');

        $res = $this->order([['format_id' => $format->id, 'quantity' => 2]])->assertCreated()
            ->assertJsonPath('data.authorization_url', 'https://pay.example/checkout')->assertJsonPath('data.order.total', 24000);
        $this->assertSame('paystack', $this->payments[0]['payment_provider']);
        $this->assertSame(24000.0, (float) $this->payments[0]['amount']);
        $this->assertSame(2, $format->fresh()->stock_reserved);
        $this->assertSame(1, $format->fresh()->available());

        $order = Order::find($res->json('data.order.id'));
        $this->assertSame('bookstore', $order->channel);
        $this->assertStringContainsString('James Robertson Road', $order->deliveryAddress->address);

        // A second buyer can only get what is left.
        Sanctum::actingAs(User::factory()->create(['account_type' => 'reader']));
        $this->order([['format_id' => $format->id, 'quantity' => 2]])->assertStatus(422);

        $owner = $book->author;
        app(BookstoreService::class)->markPaid($order);
        app(BookstoreService::class)->markPaid($order); // a repeated webhook changes nothing
        $this->assertSame('paid', $order->fresh()->status);
        $this->assertSame(['stock_quantity' => 1, 'stock_reserved' => 0], $format->fresh()->only('stock_quantity', 'stock_reserved'));
        $this->assertEquals(0, (float) $owner->fresh()->wallet_balance);

        Sanctum::actingAs($buyer);
        $this->getJson('/api/order/my-orders')->assertOk()->assertJsonPath('data.0.items.0.format', 'Paperback')
            ->assertJsonPath('data.0.items.0.book.title', 'Atomic Habits');
    }

    #[Test]
    public function dollars_only_where_every_edition_has_a_dollar_price(): void
    {
        $book = $this->stocked('Making it Big', 5, 24.99);
        [$paper, $hard] = [$book->bookstoreFormats[0], $book->bookstoreFormats[1]];
        Sanctum::actingAs(User::factory()->create(['account_type' => 'reader']));

        $this->order([['format_id' => $paper->id, 'quantity' => 1]], ['currency' => 'USD'])->assertStatus(422);
        $this->order([['format_id' => $hard->id, 'quantity' => 2]], ['currency' => 'USD', 'delivery_type' => 'delivery',
            'delivery_address' => '1 Main St', 'delivery_state' => 'Texas', 'delivery_country' => 'United States'])->assertCreated();
        $this->assertSame('stripe', $this->payments[0]['payment_provider']);
        $this->assertSame(59.98, round((float) $this->payments[0]['amount'], 2)); // 2 x 24.99 + $10 US shipping
        $this->assertStringEndsWith('/orders?paid=1', $this->payments[0]['stripe_checkout']['success_url']);
    }

    #[Test]
    public function unpaid_orders_release_their_copies_and_cancelling_a_paid_order_restocks(): void
    {
        $format = $this->stocked('Drift', 4)->bookstoreFormats[0];
        Sanctum::actingAs(User::factory()->create(['account_type' => 'reader']));
        $stale = Order::find($this->order([['format_id' => $format->id, 'quantity' => 1]])->json('data.order.id'));
        $fresh = Order::find($this->order([['format_id' => $format->id, 'quantity' => 1]])->json('data.order.id'));
        $stale->forceFill(['created_at' => now()->subMinutes(config('bookstore.hold_minutes') + 5)])->save();

        $this->artisan('bookstore:release-unpaid')->assertSuccessful();
        $this->assertSame('cancelled', $stale->fresh()->status);
        $this->assertSame('pending', $fresh->fresh()->status);
        $this->assertSame(1, $format->fresh()->stock_reserved);

        // Paid late, after the hold ran out: still honoured, taken from stock.
        app(BookstoreService::class)->markPaid($stale);
        $this->assertSame('paid', $stale->fresh()->status);
        $this->assertSame(['stock_quantity' => 3, 'stock_reserved' => 1], $format->fresh()->only('stock_quantity', 'stock_reserved'));

        Sanctum::actingAs($this->admin());
        $this->putJson("/api/order/{$stale->tracking_number}/status-update", ['status' => 'cancelled'])->assertOk();
        $this->assertSame(4, $format->fresh()->stock_quantity);

        $this->getJson('/api/admin/bookstore/orders')->assertOk()->assertJsonPath('data.orders.1.items.0.format', 'Paperback');
    }

    #[Test]
    public function uploaded_covers_go_on_the_books_whose_sheet_named_them(): void
    {
        $uploads = [];
        $this->mock(\App\Services\Cloudinary\CloudinaryMediaUploadService::class)->shouldReceive('upload')
            ->andReturnUsing(function ($file) use (&$uploads) {
                $uploads[] = $file->getClientOriginalName();

                return ['url' => 'https://res.cloudinary.com/x/' . $file->getClientOriginalName(), 'public_id' => 'c/' . count($uploads), 'id' => count($uploads)];
            });
        $drift = $this->stocked('Drift');
        $drift->update(['cover_file' => 'Drift.jpeg']);
        $this->stocked('No Cover Named');

        Sanctum::actingAs($this->admin());
        $this->post('/api/admin/bookstore/covers', ['covers' => [
            UploadedFile::fake()->image('drift.JPEG'), UploadedFile::fake()->image('Unknown.jpg'),
        ]], ['Accept' => 'application/json'])->assertOk()
            ->assertJsonPath('data.matched', ['Drift'])->assertJsonPath('data.unmatched', ['Unknown.jpg']);

        $this->assertSame(['drift.JPEG'], $uploads);
        $this->assertSame('https://res.cloudinary.com/x/drift.JPEG', $drift->fresh()->cover_image['public_url']);
        $this->getJson('/api/admin/bookstore/books?filter=no_cover')->assertJsonPath('data.total', 1)->assertJsonPath('data.books.0.title', 'No Cover Named');
    }

    #[Test]
    public function visitors_outside_nigeria_see_dollar_prices_and_only_books_sold_abroad(): void
    {
        $both = $this->stocked('Making it Big', 5, 24.99); // Paperback ₦ only, Hardback ₦ and $
        $this->stocked('Lagos Only');

        // Nigeria: everything, in naira.
        $this->getJson('/api/bookstore/books')->assertJsonPath('data.total', 2);
        // Abroad: only books with a dollar price, and only their dollar editions.
        $this->getJson('/api/bookstore/books?region=intl')->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.books.0.title', 'Making it Big')
            ->assertJsonCount(1, 'data.books.0.formats')
            ->assertJsonPath('data.books.0.formats.0.name', 'Hardback')
            ->assertJsonPath('data.books.0.price_from_usd', 24.99);
        $this->getJson('/api/bookstore/books/lagos-only?region=intl')->assertNotFound();
        $this->getJson("/api/bookstore/books/{$both->slug}?region=intl")->assertOk()->assertJsonCount(1, 'data.book.formats');

        // No US pickup until staff add an address; then dollar pickups use it.
        $this->getJson('/api/bookstore/info?region=intl')->assertJsonPath('data.pickup_address', null);
        Sanctum::actingAs(User::factory()->create(['account_type' => 'reader']));
        $hard = $both->bookstoreFormats[1];
        $this->order([['format_id' => $hard->id, 'quantity' => 1]], ['currency' => 'USD'])->assertStatus(422)
            ->assertJsonPath('error', 'Pickup is not available for this order. Please choose delivery.');

        Sanctum::actingAs($this->admin());
        $this->postJson('/api/admin/bookstore/settings', ['pickup_ng' => 'SBA Reads Bookstore, 1 James Robertson Road, Surulere, Lagos', 'pickup_intl' => 'SBA Reads US, 10 Main St, Houston, TX'])
            ->assertOk()->assertJsonPath('data.pickup.intl', 'SBA Reads US, 10 Main St, Houston, TX');
        $this->getJson('/api/bookstore/info?region=intl')->assertJsonPath('data.pickup_address', 'SBA Reads US, 10 Main St, Houston, TX');

        Sanctum::actingAs(User::factory()->create(['account_type' => 'reader']));
        $id = $this->order([['format_id' => $hard->id, 'quantity' => 1]], ['currency' => 'USD'])->assertCreated()->json('data.order.id');
        $this->assertSame('SBA Reads US, 10 Main St, Houston, TX', Order::find($id)->deliveryAddress->address);
        $this->assertSame(24.99, round((float) $this->payments[0]['amount'], 2)); // pickup: no shipping
    }

    #[Test]
    public function a_price_only_sheet_changes_prices_and_nothing_else(): void
    {
        Sanctum::actingAs($this->admin());
        $full = "ref,title,author,categories,format,price_ngn,price_usd,stock,visible,description\n"
            . "u1,Drift,Rev. Kayode,Faith,Paperback,7000,,3,yes,A long description\n"
            . "u2,Hidden Gem,Someone,Fiction,Paperback,5000,,2,no,Words\n";
        $this->post('/api/admin/bookstore/import', ['file' => UploadedFile::fake()->createWithContent('a.csv', $full)], ['Accept' => 'application/json'])->assertOk();

        $prices = "ref,title,author,format,price_ngn,price_usd\nu1,Drift,Rev. Kayode,Paperback,7500,12.5\nu2,Hidden Gem,Someone,Paperback,5000,\n";
        $this->post('/api/admin/bookstore/import', ['file' => UploadedFile::fake()->createWithContent('b.csv', $prices)], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('data.updated_books', 2);

        $drift = Book::bookstore()->where('bookstore_ref', 'u1')->first();
        $this->assertSame('A long description', $drift->description);
        $this->assertSame(['Faith'], $drift->genres);
        $this->assertSame([7500.0, 12.5, 3], [$drift->bookstoreFormats[0]->price_ngn, $drift->bookstoreFormats[0]->price_usd, $drift->bookstoreFormats[0]->stock_quantity]);
        $this->assertTrue((bool) Book::bookstore()->where('bookstore_ref', 'u2')->value('archived'), 'a hidden book stays hidden');
    }
}
