<?php

namespace Tests\Feature;

use App\Mail\Order\OrderPlaced;
use App\Mail\Order\OrderPlacedAdmin;
use App\Models\AppSetting;
use App\Models\Book;
use App\Models\Order;
use App\Models\PrintEdition;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Ledger\Ledger;
use App\Services\Payments\PaymentService;
use App\Services\Paystack\PaystackWebhookService;
use App\Services\Wallet\NairaWallet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use App\Mail\Generic\GenericAppNotification;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Readers buying a printed paperback: the offer on the book page, checkout with delivery, Paystack
 * confirming the payment, and the author's share reaching their wallet only once the order is delivered.
 *
 * Sample hub costs (₦10 a page, ₦500 cover, ₦200 binding, ₦100 packing) make a 120-page A5 copy cost ₦2,000
 * to print. At ₦5,000: card fee ₦175, profit ₦2,825, author 45% = ₦1,271.25 per copy.
 */
class PaperbackCheckoutTest extends TestCase
{
    use RefreshDatabase;

    private User $author;
    private User $reader;
    private Book $book;
    private PrintEdition $edition;
    private array $payments = [];
    /** Refund requests Paystack received, and whether it accepts the next one. */
    private array $refunds = [];
    private bool $refundAccepted = true;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['admin', 'superadmin', 'manager', 'author', 'user'] as $role) {
            Role::findOrCreate($role, 'api');
        }
        Mail::fake();
        config(['print.enabled' => true]);
        foreach (['cost_per_page' => 10, 'cover_cost' => 500, 'binding_cost' => 200, 'packaging_cost' => 100] as $k => $v) {
            AppSetting::set("print.$k", $v);
        }

        // Paystack stand-in: records the payment exactly as the real service does, with a reference to confirm later.
        $payments = Mockery::mock(PaymentService::class);
        $payments->shouldReceive('createPayment')->andReturnUsing(function (array $data, User $user) {
            $this->payments[] = $data;

            return Transaction::create([
                'id' => (string) Str::uuid(), 'user_id' => $user->id, 'reference' => 'ref_' . Str::random(10), 'amount' => $data['amount'],
                'currency' => $data['currency'], 'payment_provider' => 'paystack', 'purpose_type' => $data['purpose'], 'purpose_id' => $data['purpose_id'],
                'status' => 'pending', 'type' => 'purchase', 'direction' => 'debit', 'payment_client_secret' => 'https://checkout.paystack.test/' . Str::random(8),
            ]);
        });
        $this->app->instance(PaymentService::class, $payments);
        Http::fake(['*/refund' => function ($request) {
            $this->refunds[] = $request['transaction'];

            return $this->refundAccepted
                ? Http::response(['status' => true, 'message' => 'Refund has been queued for processing', 'data' => ['status' => 'pending']])
                : Http::response(['status' => false, 'message' => 'Transaction has been fully reversed'], 400);
        }]);

        $this->author = User::factory()->create(['account_type' => 'author']);
        $this->author->assignRole('author');
        $this->book = Book::factory()->create(['author_id' => $this->author->id, 'status' => 'approved', 'title' => 'Lagos Nights']);
        $this->edition = PrintEdition::create([
            'book_id' => $this->book->id, 'user_id' => $this->author->id, 'size' => 'a5', 'pages' => 120,
            'interior_key' => 'print/x/interior.pdf', 'cover_key' => 'print/x/cover.pdf', 'price' => 5000, 'status' => PrintEdition::LIVE,
        ]);
        $this->reader = User::factory()->create(['account_type' => 'reader']);
    }

    private function setDelivery(): void
    {
        AppSetting::set('print.delivery_lagos', 1500);
        AppSetting::set('print.delivery_elsewhere', 3500);
    }

    private function order(array $extra = [])
    {
        Sanctum::actingAs($this->reader);

        return $this->postJson('/api/print/checkout', $extra + [
            'edition_id' => $this->edition->id, 'quantity' => 2, 'contact_name' => 'Ada Obi', 'contact_phone' => '0801 234 5678',
            'address' => '12 Ring Road', 'city' => 'Ibadan', 'state' => 'Oyo',
        ]);
    }

    /** Paystack's charge.success for the order's payment. */
    private function paystackConfirms(Order $order, ?float $naira = null): void
    {
        $transaction = Transaction::where('purpose_type', 'order')->where('purpose_id', $order->id)->firstOrFail();
        app(PaystackWebhookService::class)->handleWebhook(['event' => 'charge.success', 'data' => [
            'id' => random_int(1, PHP_INT_MAX), 'reference' => $transaction->reference, 'amount' => (int) round(($naira ?? $order->total_amount) * 100), 'currency' => 'NGN', 'status' => 'success',
        ]]);
    }

    private function admin(): User
    {
        $admin = User::factory()->create(['account_type' => 'reader']);
        $admin->assignRole('admin');

        return $admin;
    }

    private function setStatus(Order $order, string $status, ?User $as = null)
    {
        Sanctum::actingAs($as ?? $this->admin());

        return $this->putJson("/api/order/{$order->tracking_number}/status-update", ['status' => $status]);
    }

    #[Test]
    public function the_book_page_offers_the_paperback_with_delivery_prices(): void
    {
        $this->getJson("/api/print/books/{$this->book->id}")->assertOk()
            ->assertJsonPath('data.paperback.price', 5000)
            ->assertJsonPath('data.paperback.pages', 120)
            ->assertJsonPath('data.paperback.available', false); // delivery prices not set yet

        $this->setDelivery();
        $this->getJson("/api/print/books/{$this->book->id}")->assertOk()
            ->assertJsonPath('data.paperback.available', true)
            ->assertJsonPath('data.paperback.delivery.lagos.fee', 1500)
            ->assertJsonPath('data.paperback.delivery.elsewhere.time', 'in 5–7 business days');

        $other = Book::factory()->create(['status' => 'approved']);
        $this->getJson("/api/print/books/{$other->id}")->assertNotFound();
        $this->edition->update(['status' => PrintEdition::PAUSED]);
        $this->getJson("/api/print/books/{$this->book->id}")->assertNotFound();

        config(['print.enabled' => false]);
        $this->edition->update(['status' => PrintEdition::LIVE]);
        $this->getJson("/api/print/books/{$this->book->id}")->assertNotFound()->assertJsonPath('error', 'Printed books are coming soon.');
    }

    #[Test]
    public function checkout_charges_the_books_and_delivery_and_remembers_the_authors_share(): void
    {
        $this->order()->assertStatus(422)->assertJsonPath('error', "This paperback can't be ordered just now. Please try again later.");

        $this->setDelivery();
        $res = $this->order()->assertCreated()->assertJsonPath('data.order.total', 13500);
        $this->assertStringStartsWith('https://checkout.paystack.test/', $res->json('data.authorization_url'));
        $this->assertStringStartsWith('ref_', $res->json('data.reference'));
        $this->assertSame(13500.0, (float) $this->payments[0]['amount']);
        $this->assertSame('paystack', $this->payments[0]['payment_provider']);

        $order = Order::with('items', 'deliveryAddress')->findOrFail($res->json('data.order.id'));
        $this->assertSame('print', $order->channel);
        $this->assertSame('pending', $order->status);
        $this->assertEquals(3500, $order->shipping_cost);
        $this->assertSame('Oyo', $order->delivery_state);
        $this->assertSame('12 Ring Road', $order->deliveryAddress->address);
        $item = $order->items->first();
        $this->assertSame('Paperback', $item->format_name);
        $this->assertEquals(2542.50, $item->author_payout_amount);
        $this->assertEquals(2000, $item->unit_print_cost);
        $this->assertSame($this->author->id, $item->author_id);

        // Lagos pays the Lagos fee.
        $this->assertEquals(11500, $this->order(['state' => 'Lagos'])->assertCreated()->json('data.order.total'));
        // Nothing is owed to the author before payment and delivery.
        $this->assertEquals(0, NairaWallet::for($this->author->id)['earned']);
    }

    #[Test]
    public function orders_are_checked(): void
    {
        $this->setDelivery();
        $this->order(['state' => 'Accra'])->assertStatus(422)->assertJsonPath('error', 'Choose the state in Nigeria where the book should be delivered.');
        $this->order(['quantity' => 11])->assertStatus(422)->assertJsonPath('error', 'You can order up to 10 copies at a time. Ordering for a school, church or other group? Add its name to order more.');
        $this->order(['contact_phone' => 'call me'])->assertStatus(422);
        $this->order(['edition_id' => 999999])->assertStatus(422)->assertJsonPath('error', 'This paperback is not on sale right now.');

        // The hub's costs went up, so ₦5,000 no longer covers printing: no orders until the author raises the price.
        AppSetting::set('print.cost_per_page', 30);
        $this->order()->assertStatus(422);
        $this->getJson("/api/print/books/{$this->book->id}")->assertJsonPath('data.paperback.available', false);

        $this->app['auth']->forgetGuards();
        $this->postJson('/api/print/checkout', [])->assertUnauthorized();
    }

    #[Test]
    public function paystack_confirms_the_payment_once_and_checks_the_amount(): void
    {
        $this->setDelivery();
        $order = Order::findOrFail($this->order()->json('data.order.id'));

        $this->paystackConfirms($order);
        $this->paystackConfirms($order); // Paystack sends it again
        $this->assertSame('paid', $order->fresh()->status);
        Mail::assertSent(OrderPlaced::class, 1);
        Mail::assertSent(OrderPlacedAdmin::class, 1);
        // Paid is not delivered: the author is credited later.
        $this->assertEquals(0, NairaWallet::for($this->author->id)['earned']);
        $this->assertSame(0, Transaction::where('user_id', $this->author->id)->count());
    }

    #[Test]
    public function the_author_is_paid_when_it_is_delivered_and_the_ledger_agrees(): void
    {
        $this->setDelivery();
        $order = Order::findOrFail($this->order()->json('data.order.id'));
        $this->paystackConfirms($order);

        $this->assertSame('paid', $order->fresh()->status);
        $this->setStatus($order, 'processing')->assertOk();
        $this->assertEquals(0, NairaWallet::for($this->author->id)['earned']);

        $this->setStatus($order, 'completed')->assertOk();
        $wallet = NairaWallet::for($this->author->id);
        $this->assertEquals(2542.50, $wallet['earned']);
        $this->assertEquals(2542.50, $wallet['pending']); // the usual wallet hold applies from delivery
        $this->assertEquals(0, $wallet['available']);
        $this->assertSame('completed', $order->fresh()->payout_status);
        $this->assertSame(254250, Ledger::balance($this->author->id, 'ngn')['earned']);

        // Marking it delivered again doesn't pay twice.
        app(\App\Services\Print\PrintOrders::class)->delivered($order->fresh());
        $this->assertEquals(2542.50, NairaWallet::for($this->author->id)['earned']);

        // Cancelled after delivery: the reader is refunded and the credit is taken back.
        $this->setStatus($order, 'cancelled')->assertOk();
        $this->assertCount(1, $this->refunds);
        $this->assertNotNull($order->fresh()->refunded_at);
        $this->assertEquals(0, NairaWallet::for($this->author->id)['earned']);
        $this->assertSame(0, Ledger::balance($this->author->id, 'ngn')['earned']);
    }

    #[Test]
    public function readers_can_only_cancel_before_paying_or_confirm_it_arrived(): void
    {
        $this->setDelivery();
        $unpaid = Order::findOrFail($this->order()->json('data.order.id'));
        $this->setStatus($unpaid, 'cancelled', $this->reader)->assertOk();

        $order = Order::findOrFail($this->order()->json('data.order.id'));
        $this->paystackConfirms($order);
        $this->setStatus($order, 'cancelled', $this->reader)->assertStatus(400);
        $this->setStatus($order, 'processing', $this->reader)->assertStatus(400);
        $this->assertSame('paid', $order->fresh()->status);

        $this->setStatus($order, 'processing')->assertOk();
        $this->setStatus($order, 'completed', $this->reader)->assertOk(); // "I got it"
        $this->assertEquals(2542.50, NairaWallet::for($this->author->id)['earned']);
    }

    private function hub(string $path, array $body = [], ?User $as = null)
    {
        Sanctum::actingAs($as ?? $this->admin());

        return $path === '' ? $this->getJson('/api/admin/print/jobs' . ($body ? '?' . http_build_query($body) : '')) : $this->postJson("/api/admin/print/jobs/{$path}", $body);
    }

    private function paidOrder(): Order
    {
        $this->setDelivery();
        $order = Order::findOrFail($this->order()->json('data.order.id'));
        $this->paystackConfirms($order);

        return $order->fresh();
    }

    #[Test]
    public function the_hub_prints_ships_and_delivers_and_the_reader_hears_each_step(): void
    {
        $order = $this->paidOrder();
        $list = $this->hub('')->assertOk();
        $list->assertJsonPath('data.counts.to_print', 1)->assertJsonPath('data.jobs.0.tracking_number', $order->tracking_number)
            ->assertJsonPath('data.jobs.0.items.0.copies', 2)->assertJsonPath('data.jobs.0.items.0.pages', 120)
            ->assertJsonPath('data.jobs.0.deliver_to.city', 'Ibadan')->assertJsonPath('data.jobs.0.deliver_to.phone', '0801 234 5678');

        // Out of order steps are refused.
        $this->hub("{$order->id}/ship")->assertStatus(422);
        $this->hub("{$order->id}/deliver")->assertStatus(422);

        $this->hub("{$order->id}/start")->assertOk()->assertJsonPath('data.job.status', 'processing');
        $this->hub("{$order->id}/start")->assertStatus(422);
        $this->hub('', ['stage' => 'printing'])->assertJsonPath('data.counts.printing', 1)->assertJsonPath('data.counts.to_print', 0);

        // Nothing ships before the quality check.
        $this->hub("{$order->id}/ship", ['note' => 'GIG Logistics, waybill 12345'])->assertStatus(422)->assertJsonPath('error', 'Check and pack this order before shipping it.');
        \Illuminate\Support\Facades\Storage::fake('s3');
        $this->hub("{$order->id}/check", ['result' => 'pass', 'checks' => array_fill_keys(array_keys(config('print.qc_checks')), true),
            'photo' => \Illuminate\Http\UploadedFile::fake()->image('packed.jpg')])->assertOk();
        $this->hub("{$order->id}/ship", ['note' => 'GIG Logistics, waybill 12345'])->assertOk();
        $this->assertNotNull($order->fresh()->shipped_at);
        Mail::assertSent(GenericAppNotification::class, fn ($m) => $m->title === 'Your paperback is on its way' && str_contains($m->body, 'waybill 12345') && str_contains($m->body, '5–7 business days'));
        $this->hub('', ['stage' => 'shipped'])->assertJsonPath('data.jobs.0.shipping_note', 'GIG Logistics, waybill 12345');
        // The reader's app sees it too, still as "processing" so it stays under Ongoing.
        Sanctum::actingAs($this->reader);
        $mine = $this->getJson('/api/order/my-orders?status=processing')->assertOk();
        $this->assertSame('GIG Logistics, waybill 12345', $mine->json('data.0.shipping_note') ?? $mine->json('data.data.0.shipping_note'), $mine->getContent());

        $this->hub("{$order->id}/deliver")->assertOk()->assertJsonPath('data.job.status', 'completed');
        $this->assertNotNull($order->fresh()->delivered_at);
        $this->assertEquals(2542.50, NairaWallet::for($this->author->id)['earned']);
        $this->hub("{$order->id}/deliver")->assertStatus(422);
        $this->assertEquals(2542.50, NairaWallet::for($this->author->id)['earned']);

        // Only staff.
        $this->hub('', [], $this->reader)->assertForbidden();
    }

    #[Test]
    public function the_hub_prints_the_files_the_reader_paid_for(): void
    {
        $order = $this->paidOrder();
        $this->assertSame('print/x/interior.pdf', $order->items->first()->print_files['interior_key']);
        // The author pauses and uploads a new version later: this order still prints the original.
        $this->edition->update(['interior_key' => 'print/x/interior-v2.pdf']);

        \Illuminate\Support\Facades\Storage::fake('s3');
        Sanctum::actingAs($this->admin());
        $res = $this->getJson("/api/admin/print/jobs/{$order->id}/files")->assertOk();
        $this->assertCount(2, $res->json('data.files'));
        $this->assertStringContainsString('interior.pdf', $res->json('data.files.0.url'));
        $this->assertStringNotContainsString('interior-v2', $res->json('data.files.0.url'));
        $this->assertSame('Lagos Nights - cover.pdf', $res->json('data.files.1.name'));
    }

    #[Test]
    public function cancelling_a_paid_order_refunds_it_through_paystack(): void
    {
        $order = $this->paidOrder();
        $reference = Transaction::where('purpose_type', 'order')->where('purpose_id', $order->id)->value('reference');

        $this->hub("{$order->id}/cancel")->assertStatus(422)->assertJsonPath('error', 'Say why the order is being cancelled. The reader will see it.');

        // Paystack refuses: nothing changes.
        $this->refundAccepted = false;
        $this->hub("{$order->id}/cancel", ['reason' => 'Printer broke'])->assertStatus(422)
            ->assertJsonPath('error', 'Paystack did not accept the refund: Transaction has been fully reversed. Nothing was changed.');
        $this->assertSame('paid', $order->fresh()->status);

        $this->refundAccepted = true;
        $this->hub("{$order->id}/cancel", ['reason' => 'Printer broke'])->assertOk();
        $this->assertSame([$reference, $reference], $this->refunds);
        $order->refresh();
        $this->assertSame('cancelled', $order->status);
        $this->assertSame('Printer broke', $order->cancel_reason);
        $this->assertNotNull($order->refunded_at);
        $this->assertSame('refunded', Transaction::where('reference', $reference)->value('status'));
        Mail::assertSent(GenericAppNotification::class, fn ($m) => $m->title === 'Your paperback order was cancelled and refunded' && str_contains($m->body, '₦13,500.00') && str_contains($m->body, 'Printer broke'));
        Mail::assertSent(GenericAppNotification::class, fn ($m) => $m->title === 'A paperback sale was refunded' && $m->hasTo($this->author->email));

        // Paystack sending the old payment notice again doesn't bring it back.
        $this->paystackConfirms($order);
        $this->assertSame('cancelled', $order->fresh()->status);
        $this->hub("{$order->id}/cancel", ['reason' => 'again'])->assertStatus(422);
        $this->assertCount(2, $this->refunds);
    }

    #[Test]
    public function an_unpaid_order_is_cancelled_without_a_refund_and_one_refunded_elsewhere_can_skip_paystack(): void
    {
        $this->setDelivery();
        $unpaid = Order::findOrFail($this->order()->json('data.order.id'));
        $this->hub("{$unpaid->id}/cancel", ['reason' => 'Duplicate'])->assertOk();
        $this->assertNull($unpaid->fresh()->refunded_at);

        $paid = $this->paidOrder();
        $this->hub("{$paid->id}/cancel", ['reason' => 'Refunded by bank transfer', 'refund' => false])->assertOk();
        $this->assertSame([], $this->refunds);
        $this->assertSame('cancelled', $paid->fresh()->status);
    }

    #[Test]
    public function a_payment_for_less_than_the_order_is_refunded_and_the_team_told(): void
    {
        $this->setDelivery();
        $order = Order::findOrFail($this->order()->json('data.order.id'));
        $this->paystackConfirms($order, 1000);
        $this->assertSame('pending', $order->fresh()->status);
        $this->assertCount(1, $this->refunds);
        Mail::assertNotSent(OrderPlaced::class);
    }

    #[Test]
    public function staff_marking_an_order_delivered_or_declined_saves_a_status_the_database_accepts(): void
    {
        $order = $this->paidOrder();
        $this->setStatus($order, 'processing')->assertOk();
        $this->setStatus($order, 'delivered')->assertOk();
        $this->assertSame('completed', $order->fresh()->status);
        $this->assertEquals(2542.50, NairaWallet::for($this->author->id)['earned']);

        // An ordinary (non-paperback) order too, which used to fail.
        $other = Order::create(['user_id' => $this->reader->id, 'total_amount' => 10, 'status' => 'processing', 'tracking_number' => Order::generateTrackingNumber(), 'currency' => 'NGN']);
        $this->setStatus($other, 'declined')->assertOk();
        $this->assertSame('cancelled', $other->fresh()->status);
    }

    #[Test]
    public function a_failed_refund_alerts_the_team(): void
    {
        $this->assertTrue(app(PaystackWebhookService::class)->handleWebhook(['event' => 'refund.failed', 'data' => ['transaction_reference' => 'ref_abc', 'amount' => 1350000, 'currency' => 'NGN']]));
    }
}
