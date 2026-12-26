<?php

namespace Tests\Feature;

use App\Mail\Generic\GenericAppNotification;
use App\Models\AppSetting;
use App\Models\Book;
use App\Models\Notification;
use App\Models\Order;
use App\Models\PrintAffiliate;
use App\Models\PrintDiscount;
use App\Models\PrintEdition;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Payments\PaymentService;
use App\Services\Paystack\PaystackWebhookService;
use App\Services\Print\CoverTemplate;
use App\Services\Wallet\NairaWallet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Print-on-demand, second round: the hub's quality check, courier tracking, late alerts, pre-orders, discount
 * codes, affiliates, group orders with invoices, author and proof copies, the cover template and barcode,
 * SBA Reads ISBNs, reports, and phone notifications.
 *
 * Same sample costs as PaperbackCheckoutTest: a 120-page A5 copy costs ₦2,000 to print; at ₦5,000 the author
 * earns ₦1,271.25 a copy.
 */
class PaperbackExtrasTest extends TestCase
{
    use RefreshDatabase;

    private User $author;
    private User $reader;
    private Book $book;
    private PrintEdition $edition;
    private array $pushes = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['admin', 'superadmin', 'manager', 'author', 'user'] as $role) {
            Role::findOrCreate($role, 'api');
        }
        Mail::fake();
        Storage::fake('s3');
        config(['print.enabled' => true, 'creators.alert_email' => 'team@sbareads.test']);
        foreach (['cost_per_page' => 10, 'cover_cost' => 500, 'binding_cost' => 200, 'packaging_cost' => 100, 'delivery_lagos' => 1500, 'delivery_elsewhere' => 3500] as $k => $v) {
            AppSetting::set("print.$k", $v);
        }

        $payments = Mockery::mock(PaymentService::class);
        $payments->shouldReceive('createPayment')->andReturnUsing(fn (array $data, User $user) => Transaction::create([
            'id' => (string) Str::uuid(), 'user_id' => $user->id, 'reference' => 'ref_' . Str::random(10), 'amount' => $data['amount'],
            'currency' => $data['currency'], 'payment_provider' => 'paystack', 'purpose_type' => $data['purpose'], 'purpose_id' => $data['purpose_id'],
            'status' => 'pending', 'type' => 'purchase', 'direction' => 'debit', 'payment_client_secret' => 'https://checkout.paystack.test/' . Str::random(8),
        ]));
        $this->app->instance(PaymentService::class, $payments);
        Http::fake([
            'exp.host/*' => function ($request) {
                $this->pushes[] = $request->data();

                return Http::response(['data' => ['status' => 'ok']]);
            },
            '*/refund' => Http::response(['status' => true, 'message' => 'Refund has been queued for processing']),
        ]);

        $this->author = User::factory()->create(['account_type' => 'author', 'device_token' => 'ExponentPushToken[author]']);
        $this->author->assignRole('author');
        $this->book = Book::factory()->create(['author_id' => $this->author->id, 'status' => 'approved', 'title' => 'Lagos Nights']);
        $this->edition = PrintEdition::create([
            'book_id' => $this->book->id, 'user_id' => $this->author->id, 'size' => 'a5', 'pages' => 120,
            'interior_key' => 'print/x/interior.pdf', 'interior_check' => ['passed' => true], 'cover_key' => 'print/x/cover.pdf', 'cover_check' => ['passed' => true],
            'price' => 5000, 'status' => PrintEdition::LIVE,
        ]);
        $this->reader = User::factory()->create(['account_type' => 'reader', 'device_token' => 'ExponentPushToken[reader]']);
    }

    private function order(array $extra = [], ?User $as = null)
    {
        Sanctum::actingAs($as ?? $this->reader);

        return $this->postJson('/api/print/checkout', $extra + [
            'edition_id' => $this->edition->id, 'quantity' => 2, 'contact_name' => 'Ada Obi', 'contact_phone' => '0801 234 5678',
            'address' => '12 Ring Road', 'city' => 'Ibadan', 'state' => 'Oyo',
        ]);
    }

    private function pay(Order $order): Order
    {
        $transaction = Transaction::where('purpose_type', 'order')->where('purpose_id', $order->id)->firstOrFail();
        app(PaystackWebhookService::class)->handleWebhook(['event' => 'charge.success', 'data' => [
            'id' => random_int(1, PHP_INT_MAX), 'reference' => $transaction->reference, 'amount' => (int) round($order->total_amount * 100), 'currency' => 'NGN', 'status' => 'success',
        ]]);

        return $order->fresh();
    }

    private function paidOrder(array $extra = []): Order
    {
        return $this->pay(Order::findOrFail($this->order($extra)->assertCreated()->json('data.order.id')));
    }

    private function admin(): User
    {
        $admin = User::factory()->create(['account_type' => 'reader']);
        $admin->assignRole('admin');

        return $admin;
    }

    private function hub(string $path, array $body = [])
    {
        Sanctum::actingAs($this->admin());

        return $path === '' ? $this->getJson('/api/admin/print/jobs' . ($body ? '?' . http_build_query($body) : '')) : $this->postJson("/api/admin/print/jobs/{$path}", $body);
    }

    private function allChecks(): array
    {
        return array_fill_keys(array_keys(config('print.qc_checks')), true);
    }

    /** Printing, checked and packed, shipped and delivered. */
    private function deliver(Order $order): void
    {
        $this->hub("{$order->id}/start")->assertOk();
        $this->hub("{$order->id}/check", ['result' => 'pass', 'checks' => $this->allChecks(), 'photo' => UploadedFile::fake()->image('packed.jpg')])->assertOk();
        $this->hub("{$order->id}/ship", ['courier' => 'GIG Logistics'])->assertOk();
        $this->hub("{$order->id}/deliver")->assertOk();
    }

    #[Test]
    public function every_order_passes_a_quality_check_with_a_photo_before_it_ships(): void
    {
        $order = $this->paidOrder();
        $this->hub("{$order->id}/check", ['result' => 'pass', 'checks' => $this->allChecks()])->assertStatus(422); // not printing yet
        $this->hub("{$order->id}/start")->assertOk();

        $list = $this->hub('', ['stage' => 'printing'])->assertOk()->assertJsonPath('data.counts.printing', 1);
        $this->assertCount(count(config('print.qc_checks')), $list->json('data.checks'));

        // Not every box ticked, or no photo: refused.
        $some = $this->allChecks();
        unset($some['binding']);
        $this->hub("{$order->id}/check", ['result' => 'pass', 'checks' => $some, 'photo' => UploadedFile::fake()->image('p.jpg')])
            ->assertStatus(422)->assertJsonPath('error', fn ($e) => str_contains($e, 'Binding holds'));
        $this->hub("{$order->id}/check", ['result' => 'pass', 'checks' => $this->allChecks()])->assertStatus(422)->assertJsonPath('error', 'Add a photo of the checked copies, packed and labelled.');

        // A failed check is recorded with what was wrong; the copies are reprinted.
        $this->hub("{$order->id}/check", ['result' => 'fail'])->assertStatus(422);
        $this->hub("{$order->id}/check", ['result' => 'fail', 'note' => 'Cover printed off-centre'])->assertOk()
            ->assertJsonPath('data.job.qc', null)->assertJsonPath('data.job.qc_failures.0.note', 'Cover printed off-centre');
        $this->hub("{$order->id}/ship")->assertStatus(422);

        $this->hub("{$order->id}/check", ['result' => 'pass', 'checks' => $this->allChecks(), 'photo' => UploadedFile::fake()->image('packed.jpg'), 'note' => 'Reprinted cover'])
            ->assertOk()->assertJsonPath('data.job.qc.has_photo', true);
        $this->hub('', ['stage' => 'packed'])->assertJsonPath('data.counts.packed', 1)->assertJsonPath('data.counts.printing', 0);
        $key = $order->fresh()->print_meta['qc']['photo_key'];
        Storage::disk('s3')->assertExists($key);
        Sanctum::actingAs($this->admin());
        $this->getJson("/api/admin/print/jobs/{$order->id}/photo")->assertOk();

        // Delivered only after it ships.
        $this->hub("{$order->id}/deliver")->assertStatus(422)->assertJsonPath('error', 'Mark this order as shipped before marking it delivered.');
    }

    #[Test]
    public function the_courier_and_tracking_link_reach_the_reader(): void
    {
        $order = $this->paidOrder();
        $this->hub("{$order->id}/start")->assertOk();
        $this->hub("{$order->id}/check", ['result' => 'pass', 'checks' => $this->allChecks(), 'photo' => UploadedFile::fake()->image('p.jpg')])->assertOk();
        $this->hub("{$order->id}/ship", ['courier' => 'GIG Logistics', 'tracking' => 'GIG123', 'tracking_url' => 'not a link'])->assertStatus(422);
        $this->hub("{$order->id}/ship", ['courier' => 'GIG Logistics', 'tracking' => 'GIG123', 'tracking_url' => 'https://giglogistics.com/track/GIG123'])->assertOk()
            ->assertJsonPath('data.job.courier', 'GIG Logistics')->assertJsonPath('data.job.shipping_note', 'GIG Logistics · tracking number GIG123');
        Mail::assertSent(GenericAppNotification::class, fn ($m) => $m->title === 'Your paperback is on its way' && str_contains($m->body, 'https://giglogistics.com/track/GIG123'));

        Sanctum::actingAs($this->reader);
        $mine = $this->getJson('/api/order/my-orders?status=processing')->assertOk();
        $row = $mine->json('data.0') ?? $mine->json('data.data.0');
        $this->assertSame('https://giglogistics.com/track/GIG123', $row['tracking_url']);
        $this->assertSame('GIG Logistics', $row['courier']);
        $this->assertNotNull($row['packed_at']);
    }

    #[Test]
    public function readers_and_authors_get_phone_notifications_and_tapping_opens_the_order(): void
    {
        $order = $this->paidOrder();
        $this->deliver($order);

        $titles = collect($this->pushes)->pluck('title');
        foreach (['Paperback order confirmed', 'You sold a paperback', 'Your paperback is being printed', 'Your paperback is on its way', 'Your paperback was delivered', 'Paperback delivered: you\'ve been paid'] as $title) {
            $this->assertContains($title, $titles->all(), $titles->implode(' | '));
        }
        $this->assertSame(['type' => 'print_order', 'order_id' => $order->id, 'tracking_number' => $order->tracking_number], $this->pushes[0]['data']);
        $this->assertSame('ExponentPushToken[author]', collect($this->pushes)->firstWhere('title', 'You sold a paperback')['to']);
        // Also in the in-app list.
        $this->assertSame(4, Notification::where('user_id', $this->reader->id)->count());
    }

    #[Test]
    public function the_team_is_told_once_about_late_orders(): void
    {
        $order = $this->paidOrder(); // Oyo: 7 business days
        $this->hub('', ['stage' => 'late'])->assertJsonPath('data.counts.late', 0)->assertJsonPath('data.jobs', []);

        $order->update(['paid_at' => now()->subDays(12)]);
        $this->hub('', ['stage' => 'late'])->assertJsonPath('data.counts.late', 1)->assertJsonPath('data.jobs.0.late', true);

        $this->artisan('print:late-orders')->assertSuccessful();
        Mail::assertQueued(GenericAppNotification::class, fn ($m) => str_contains($m->body, $order->tracking_number) && str_contains($m->body, 'not started'));
        $this->assertNotNull($order->fresh()->late_alerted_at);
        Mail::fake();
        $this->artisan('print:late-orders')->assertSuccessful();
        Mail::assertNothingQueued();

        // Lagos is promised within 72 hours.
        $lagos = $this->paidOrder(['state' => 'Lagos']);
        $lagos->update(['paid_at' => now()->subHours(73)]);
        $this->assertTrue(\App\Services\Print\PrintOrders::late()->pluck('id')->contains($lagos->id));
    }

    #[Test]
    public function a_pre_order_waits_for_the_release_date(): void
    {
        Sanctum::actingAs($this->author);
        $this->postJson("/api/author/print/editions/{$this->edition->id}/settings", ['release_at' => now()->subDay()->toDateString()])->assertStatus(422);
        $release = now()->addDays(5)->startOfDay();
        $this->postJson("/api/author/print/editions/{$this->edition->id}/settings", ['release_at' => $release->toIso8601String()])->assertOk()->assertJsonPath('data.edition.preorder', true);
        $this->getJson("/api/print/books/{$this->book->id}")->assertJsonPath('data.paperback.preorder', true)->assertJsonPath('data.paperback.ships_from', $release->toDateString());

        $order = $this->paidOrder();
        $this->assertSame($release->toDateString(), $order->ships_from->toDateString());
        $this->assertContains('Paperback order confirmed', collect($this->pushes)->pluck('title')->all());
        $this->hub('', ['stage' => 'preorders'])->assertJsonPath('data.counts.preorders', 1)->assertJsonPath('data.counts.to_print', 0);
        $this->hub("{$order->id}/start")->assertStatus(422)->assertJsonPath('error', fn ($e) => str_contains($e, 'pre-order'));
        // Not late before it was due to be printed.
        $this->assertFalse(\App\Services\Print\PrintOrders::late(now()->addDays(6))->pluck('id')->contains($order->id));

        $this->travelTo($release->copy()->addHour());
        $this->hub('', ['stage' => 'to_print'])->assertJsonPath('data.counts.to_print', 1);
        $this->hub("{$order->id}/start")->assertOk();
    }

    #[Test]
    public function discount_codes_lower_the_price_but_never_below_the_print_cost(): void
    {
        Sanctum::actingAs($this->author);
        $this->postJson("/api/author/print/editions/{$this->edition->id}/discounts", ['code' => 'bad code!', 'percent' => 10])->assertStatus(422);
        $this->postJson("/api/author/print/editions/{$this->edition->id}/discounts", ['code' => 'launch20', 'percent' => 20, 'max_uses' => 1])->assertCreated()
            ->assertJsonPath('data.discount.code', 'LAUNCH20')->assertJsonPath('data.discount.price', 4000)->assertJsonPath('data.discount.you_earn', 828);
        $this->postJson("/api/author/print/editions/{$this->edition->id}/discounts", ['code' => 'FRIENDS', 'percent' => 90])->assertCreated()
            ->assertJsonPath('data.discount.capped', true)->assertJsonPath('data.discount.price', 2031);
        // Someone else's paperback: no.
        Sanctum::actingAs($this->reader);
        $this->getJson("/api/author/print/editions/{$this->edition->id}/discounts")->assertNotFound();

        $this->postJson('/api/print/discount', ['edition_id' => $this->edition->id, 'code' => 'nope'])->assertStatus(422);
        $this->postJson('/api/print/discount', ['edition_id' => $this->edition->id, 'code' => 'launch20'])->assertOk()->assertJsonPath('data.price', 4000)->assertJsonPath('data.saving', 1000);

        // 2 copies at ₦4,000 + ₦3,500 delivery; the author's share is worked out on the lower price.
        $order = $this->paidOrder(['discount_code' => 'LAUNCH20']);
        $this->assertEquals(11500, $order->total_amount);
        $item = $order->items->first();
        $this->assertEquals(2000, $item->discount_amount);
        $this->assertEquals(1656, $item->author_payout_amount);
        $this->assertSame(1, PrintDiscount::where('code', 'LAUNCH20')->value('used_count'));
        $this->order(['discount_code' => 'LAUNCH20'])->assertStatus(422)->assertJsonPath('error', 'This discount code has been used up.');

        // The deepest discount stops where printing and the card fee are still paid for.
        $deep = Order::findOrFail($this->order(['discount_code' => 'friends', 'quantity' => 1])->json('data.order.id'));
        $this->assertEquals(2031, $deep->items->first()->unit_price);
        $this->assertGreaterThanOrEqual(0, $deep->items->first()->author_payout_amount);
    }

    #[Test]
    public function affiliates_earn_part_of_the_authors_share_once_delivered(): void
    {
        $friend = User::factory()->create(['account_type' => 'reader']);
        Sanctum::actingAs($friend);
        $code = $this->getJson('/api/print/affiliate')->assertOk()->json('data.code');
        $this->assertSame($code, PrintAffiliate::where('user_id', $friend->id)->value('code'));

        // The author hasn't offered a share yet: the link changes nothing.
        $plain = Order::findOrFail($this->order(['ref' => $code])->json('data.order.id'));
        $this->assertNull($plain->items->first()->affiliate_user_id);

        Sanctum::actingAs($this->author);
        $this->postJson("/api/author/print/editions/{$this->edition->id}/settings", ['affiliate_percent' => 80])->assertStatus(422);
        $this->postJson("/api/author/print/editions/{$this->edition->id}/settings", ['affiliate_percent' => 10])->assertOk();

        // Their own link doesn't pay them for their own order.
        $self = Order::findOrFail($this->order(['ref' => $code], $friend)->json('data.order.id'));
        $this->assertNull($self->items->first()->affiliate_user_id);

        $order = $this->paidOrder(['ref' => strtolower($code)]);
        $item = $order->items->first();
        $this->assertSame($friend->id, $item->affiliate_user_id);
        $this->assertEquals(254.24, $item->affiliate_amount);
        $this->assertEquals(2288.26, $item->author_payout_amount);
        Sanctum::actingAs($friend);
        $this->getJson('/api/print/affiliate')->assertJsonPath('data.copies', 2)->assertJsonPath('data.pending', 254.24);

        $this->deliver($order);
        $this->assertEquals(254.24, NairaWallet::for($friend->id)['earned']);
        $this->assertEquals(2288.26, NairaWallet::for($this->author->id)['earned']);

        // Refunded after delivery: both credits are taken back.
        Sanctum::actingAs($this->admin());
        $this->postJson("/api/admin/print/jobs/{$order->id}/cancel", ['reason' => 'Damaged in transit'])->assertOk();
        $this->assertEquals(0, NairaWallet::for($friend->id)['earned']);
        $this->assertEquals(0, NairaWallet::for($this->author->id)['earned']);
    }

    #[Test]
    public function groups_order_more_copies_delivered_in_parcels_with_an_invoice(): void
    {
        $this->order(['quantity' => 25])->assertStatus(422);
        $this->order(['quantity' => 201, 'organisation' => 'Ibadan Grammar School'])->assertStatus(422);
        $res = $this->order(['quantity' => 25, 'organisation' => 'Ibadan Grammar School'])->assertCreated();
        $order = Order::findOrFail($res->json('data.order.id'));
        // 25 copies at ₦5,000, and three parcels of up to 10 copies at ₦3,500.
        $this->assertEquals(125000 + 10500, $order->total_amount);

        Sanctum::actingAs($this->reader);
        $this->getJson("/api/print/orders/{$order->id}/invoice")->assertOk()
            ->assertJsonPath('data.invoice.kind', 'invoice')->assertJsonPath('data.invoice.status', 'unpaid')
            ->assertJsonPath('data.invoice.bill_to.organisation', 'Ibadan Grammar School')
            ->assertJsonPath('data.invoice.delivery.parcels', 3)->assertJsonPath('data.invoice.lines.0.quantity', 25)
            ->assertJsonPath('data.invoice.total', 135500);
        $this->pay($order);
        Sanctum::actingAs($this->reader);
        $this->getJson("/api/print/orders/{$order->id}/invoice")->assertJsonPath('data.invoice.kind', 'receipt')->assertJsonPath('data.invoice.status', 'paid');
        Sanctum::actingAs(User::factory()->create());
        $this->getJson("/api/print/orders/{$order->id}/invoice")->assertNotFound();

        $this->hub('', ['stage' => 'to_print'])->assertJsonPath('data.jobs.0.kind', 'group')->assertJsonPath('data.jobs.0.organisation', 'Ibadan Grammar School');
    }

    #[Test]
    public function authors_buy_copies_and_proofs_at_print_cost(): void
    {
        $this->edition->update(['status' => PrintEdition::DRAFT]);
        Sanctum::actingAs($this->author);
        // One proof copy to Lagos: ₦2,000 print cost + ₦1,500 delivery + the card fee (₦152.50).
        $this->getJson("/api/author/print/editions/{$this->edition->id}/copies?quantity=1&state=Lagos")->assertOk()
            ->assertJsonPath('data.proof', true)->assertJsonPath('data.unit_price', 2000)->assertJsonPath('data.card_fee', 152.5)->assertJsonPath('data.total', 3652.5);
        $res = $this->postJson("/api/author/print/editions/{$this->edition->id}/copies", [
            'quantity' => 1, 'contact_name' => 'Tola Author', 'contact_phone' => '0802 000 0000', 'address' => '1 Allen Avenue', 'city' => 'Ikeja', 'state' => 'Lagos',
        ])->assertCreated();
        $order = $this->pay(Order::findOrFail($res->json('data.order.id')));
        $this->assertSame('author', $order->print_kind);
        $this->assertEquals(3652.5, $order->total_amount);
        $this->assertSame('Proof copy', $order->items->first()->format_name);
        $this->hub('', ['stage' => 'to_print'])->assertJsonPath('data.jobs.0.kind', 'proof');
        // No "you sold a paperback" for their own copies, and nobody is credited.
        $this->assertNotContains('You sold a paperback', collect($this->pushes)->pluck('title')->all());
        $this->deliver($order);
        $this->assertEquals(0, NairaWallet::for($this->author->id)['earned']);

        // Files not checked yet: no copies.
        $this->edition->update(['cover_check' => ['passed' => false]]);
        Sanctum::actingAs($this->author);
        $this->postJson("/api/author/print/editions/{$this->edition->id}/copies", [
            'quantity' => 1, 'contact_name' => 'Tola', 'contact_phone' => '0802 000 0000', 'address' => '1 Allen Avenue', 'city' => 'Ikeja', 'state' => 'Lagos',
        ])->assertStatus(422);
        // Only the author.
        Sanctum::actingAs($this->reader);
        $this->getJson("/api/author/print/editions/{$this->edition->id}/copies?quantity=1&state=Lagos")->assertNotFound();
    }

    #[Test]
    public function the_cover_template_and_barcode_download(): void
    {
        $this->assertSame('9780306406157', CoverTemplate::isbn13('0-306-40615-2'));
        $this->assertNull(CoverTemplate::isbn13('9780306406158'));
        // EAN-13 for 4006381333931 (a published reference example).
        $bits = CoverTemplate::ean13('4006381333931');
        $this->assertSame(95, strlen($bits));
        $this->assertSame('101', substr($bits, 0, 3));
        $this->assertSame('01010', substr($bits, 45, 5));
        $this->assertSame('0001101', substr($bits, 3, 7)); // 0 with L parity (first digit 4: LGLLGG)
        $this->assertSame('0100111', substr($bits, 10, 7)); // 0 with G parity

        Sanctum::actingAs($this->author);
        $pdf = $this->get('/api/print/cover-template?size=a5&pages=120&isbn=9780306406157')->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $body = $pdf->getContent();
        $this->assertStringStartsWith('%PDF-1.4', $body);
        $this->assertStringContainsString('ISBN 9780306406157', $body);
        $this->assertStringContainsString('Spine: 7.2 mm wide', $body);
        $this->assertStringEndsWith("%%EOF\n", $body);
        // For the author's own paperback, using its details.
        $this->get("/api/print/cover-template?edition_id={$this->edition->id}")->assertOk()->assertSee('Lagos Nights', false);
        $this->getJson('/api/print/cover-template?size=a5&pages=10')->assertStatus(422);
        $this->getJson('/api/print/cover-template?size=a5&pages=120&isbn=123')->assertStatus(422);

        $svg = $this->get('/api/print/barcode?isbn=9780306406157')->assertOk()->assertHeader('Content-Type', 'image/svg+xml')->getContent();
        $this->assertStringContainsString('ISBN 9780306406157', $svg);
    }

    #[Test]
    public function sba_reads_gives_isbns_from_its_pool_when_switched_on(): void
    {
        $this->edition->update(['status' => PrintEdition::DRAFT]);
        Sanctum::actingAs($this->admin());
        $this->postJson('/api/admin/print/isbns', ['isbns' => "9780306406157\n123, 0306406152 9781861972712"])->assertOk()
            ->assertJsonPath('data.added', 2)->assertJsonCount(2, 'data.skipped');

        Sanctum::actingAs($this->author);
        $this->getJson('/api/author/print/editions')->assertJsonPath('data.isbn_service', false);
        $this->postJson("/api/author/print/editions/{$this->edition->id}/isbn", ['from_sba' => true])->assertStatus(422);

        Sanctum::actingAs($this->admin());
        $this->postJson('/api/admin/print/settings', ['isbn_service' => true])->assertOk();
        Sanctum::actingAs($this->author);
        $this->getJson('/api/author/print/editions')->assertJsonPath('data.isbn_service', true);
        $this->postJson("/api/author/print/editions/{$this->edition->id}/isbn", ['from_sba' => true])->assertOk()
            ->assertJsonPath('data.edition.isbn', '9780306406157')->assertJsonPath('data.edition.isbn_source', 'sba');
        $this->postJson("/api/author/print/editions/{$this->edition->id}/isbn", ['isbn' => '9781861972712'])->assertStatus(409);
        // Publishing with another ISBN keeps the one SBA Reads gave.
        $this->postJson("/api/author/print/editions/{$this->edition->id}/publish", ['accept_terms' => true, 'isbn' => '9781861972712'])->assertOk()
            ->assertJsonPath('data.edition.isbn', '9780306406157');

        Sanctum::actingAs($this->admin());
        $this->getJson('/api/admin/print/isbns')->assertJsonPath('data.free', 1)->assertJsonPath('data.used', 1)->assertJsonPath('data.given.0.title', 'Lagos Nights');
        $this->deleteJson('/api/admin/print/isbns/9780306406157')->assertStatus(409);
        $this->deleteJson('/api/admin/print/isbns/9781861972712')->assertOk();
    }

    #[Test]
    public function authors_and_the_team_see_paperback_sales_reports(): void
    {
        $delivered = $this->paidOrder();
        $this->deliver($delivered);
        $this->paidOrder(['quantity' => 1, 'state' => 'Lagos']);
        $this->order(); // unpaid: not counted

        Sanctum::actingAs($this->author);
        $this->getJson('/api/author/print/report')->assertOk()
            ->assertJsonPath('data.totals.copies', 3)->assertJsonPath('data.totals.delivered', 2)->assertJsonPath('data.totals.on_the_way', 1)
            ->assertJsonPath('data.totals.earned', 2542.5)->assertJsonPath('data.totals.pending', 1271.25)
            ->assertJsonPath('data.books.0.title', 'Lagos Nights')->assertJsonPath('data.months.0.copies', 3);

        Sanctum::actingAs($this->admin());
        $report = $this->getJson('/api/admin/print/report')->assertOk();
        $report->assertJsonPath('data.totals.orders', 2)->assertJsonPath('data.totals.copies', 3)->assertJsonPath('data.totals.sales', 15000)
            ->assertJsonPath('data.totals.print_cost', 6000)->assertJsonPath('data.totals.authors', 3813.75)
            ->assertJsonPath('data.books.0.title', 'Lagos Nights');
        // Card fees: ₦13,500 → ₦302.50, ₦6,500 → ₦197.50. Profit = 15,000 − 6,000 − 500 − 3,813.75.
        $this->assertEquals(500, $report->json('data.totals.card_fees'));
        $this->assertEquals(4686.25, $report->json('data.totals.sba_profit'));
        Sanctum::actingAs($this->reader);
        $this->getJson('/api/admin/print/report')->assertForbidden();
    }
}
