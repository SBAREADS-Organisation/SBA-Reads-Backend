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
        $this->order(['quantity' => 11])->assertStatus(422)->assertJsonPath('error', 'You can order up to 10 copies at a time.');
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

        $this->paystackConfirms($order, 1000); // less than the order total
        $this->assertSame('pending', $order->fresh()->status);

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

        // Cancelled after delivery (refunded): the credit is taken back.
        $this->setStatus($order, 'cancelled')->assertOk();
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
}
