<?php

namespace Tests\Feature;

use App\Mail\Generic\GenericAppNotification;
use App\Models\PayoutRequest;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Paystack\PaystackTransferService;
use App\Services\Paystack\PaystackWebhookService;
use App\Services\Stripe\PlatformStripe;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Authors can always withdraw: a short Paystack or Stripe balance makes a withdrawal wait (and alerts the
 * team), never fail, and it goes out by itself once the money is there.
 */
class AuthorPayoutsTest extends TestCase
{
    use RefreshDatabase;

    private User $author;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.paystack.secret' => 'sk_test_dummy', 'services.paystack.base_url' => 'https://api.paystack.co',
            'services.stripe.secret' => 'sk_test_dummy', 'creators.alert_email' => 'alerts@example.com',
            'services.admin_requests.notify_email' => 'admin@example.com',
        ]);
        Http::fake(); // Slack
        Mail::fake();
        foreach (['admin', 'superadmin', 'manager', 'author', 'user'] as $role) {
            Role::findOrCreate($role, 'api');
        }
        $this->author = User::factory()->create(['account_type' => 'author', 'paystack_recipient_code' => 'RCP_author', 'payout_method' => 'paystack', 'bank_name' => 'GTBank']);
        $this->author->assignRole('author');
    }

    private function earn(float $amount, string $currency = 'NGN', string $provider = 'app'): void
    {
        $t = Transaction::create([
            'id' => (string) Str::uuid(), 'user_id' => $this->author->id, 'reference' => uniqid('e_'), 'status' => 'succeeded',
            'currency' => $currency, 'amount' => $amount, 'payment_provider' => $provider, 'description' => 'Sale',
            'type' => 'payout', 'direction' => 'credit', 'purpose_type' => 'creator_sale', 'purpose_id' => 1,
        ]);
        $t->forceFill(['created_at' => now()->subDays(10)])->save();
    }

    private function available(): float
    {
        Sanctum::actingAs($this->author);

        return (float) $this->getJson('/api/author/wallet/balance')->json('data.available.amount');
    }

    private function withdraw(float $amount): \Illuminate\Testing\TestResponse
    {
        Sanctum::actingAs($this->author);

        return $this->postJson('/api/author/wallet/paystack-withdraw', ['amount' => $amount]);
    }

    private function payout(): Transaction
    {
        return Transaction::where('purpose_type', 'paystack_payout')->latest()->firstOrFail();
    }

    private function alerted(string $title): void
    {
        Mail::assertQueued(GenericAppNotification::class, fn ($m) => $m->hasTo('alerts@example.com') && str_contains($m->title, $title));
    }

    // ── Naira (Paystack) ──────────────────────────────────────────────

    #[Test]
    public function a_withdrawal_goes_straight_out_when_the_paystack_balance_can_pay_it(): void
    {
        $this->earn(50000);
        $paystack = $this->mock(PaystackTransferService::class);
        $paystack->shouldReceive('nairaBalance')->andReturn(100000.0);
        $paystack->shouldReceive('initiateTransfer')->once()->with(3000000, 'RCP_author', 'Author royalty withdrawal', \Mockery::type('string'))
            ->andReturn(['status' => 'pending', 'transfer_code' => 'TRF_1']);

        $this->withdraw(30000)->assertOk()->assertJsonPath('data.status', 'pending')->assertJsonPath('data.transfer_code', 'TRF_1');

        $this->assertEquals(20000, $this->available());
        $this->assertSame('pending', $this->payout()->status);
    }

    #[Test]
    public function a_short_paystack_balance_makes_the_withdrawal_wait_instead_of_failing(): void
    {
        // Doreen's case: ₦30,000 asked for while Paystack held less.
        $this->earn(50000);
        $paystack = $this->mock(PaystackTransferService::class);
        $paystack->shouldReceive('nairaBalance')->andReturn(1200.0);
        $paystack->shouldNotReceive('initiateTransfer');

        $this->withdraw(30000)->assertOk()->assertJsonPath('data.status', 'queued')
            ->assertJsonPath('message', 'Your withdrawal of ₦30,000.00 is confirmed and will be sent to your bank shortly, usually within 1 business day. '
                . 'We\'ll email you when it\'s on its way. You don\'t need to do anything.');

        $payout = $this->payout();
        $this->assertSame('pending', $payout->status);
        $this->assertSame('awaiting_funds', $payout->meta_data['held']);
        $this->assertSame('RCP_author', $payout->meta_data['recipient']);
        $this->alerted('waiting for the Paystack balance');
        // The waiting money can't be withdrawn a second time.
        $this->assertEquals(20000, $this->available());
        $this->withdraw(30000)->assertStatus(422);
    }

    #[Test]
    public function if_paystack_itself_says_the_balance_is_too_low_the_withdrawal_waits(): void
    {
        $this->earn(50000);
        $paystack = $this->mock(PaystackTransferService::class);
        $paystack->shouldReceive('nairaBalance')->andThrow(new \RuntimeException('Paystack is slow'));
        $paystack->shouldReceive('initiateTransfer')->andThrow(new \RuntimeException('Paystack transfer failed: Your balance is not enough to fulfil this request'));

        $this->withdraw(30000)->assertOk()->assertJsonPath('data.status', 'queued');
        $this->assertSame('awaiting_funds', $this->payout()->meta_data['held']);
    }

    #[Test]
    public function a_waiting_withdrawal_is_sent_by_itself_once_the_balance_is_topped_up(): void
    {
        $this->earn(80000);
        $paystack = $this->mock(PaystackTransferService::class);
        $paystack->shouldReceive('nairaBalance')->andReturn(500.0);
        $this->withdraw(30000)->assertOk();
        $this->travel(1)->minutes();
        $this->withdraw(20000)->assertOk();
        $first = $this->payout()->newQuery()->where('amount', 30000)->first();
        $oldReference = $first->reference;

        // Still short: nothing is sent, and the order is kept.
        $paystack->shouldNotReceive('initiateTransfer');
        $this->artisan('payouts:send-waiting')->expectsOutputToContain('Sent 0 naira')->assertSuccessful();

        // Topped up with enough for the older one only.
        $paystack = $this->mock(PaystackTransferService::class);
        $paystack->shouldReceive('nairaBalance')->andReturn(35000.0, 4975.0);
        $paystack->shouldReceive('initiateTransfer')->once()->with(3000000, 'RCP_author', 'Author royalty withdrawal', \Mockery::type('string'))
            ->andReturn(['status' => 'pending', 'transfer_code' => 'TRF_9']);

        $this->artisan('payouts:send-waiting')->expectsOutputToContain('Sent 1 naira')->assertSuccessful();

        $first->refresh();
        $this->assertNull($first->meta_data['held']);
        $this->assertNotSame($oldReference, $first->reference);
        $this->assertContains($oldReference, $first->meta_data['previous_references']);
        $this->assertSame('awaiting_funds', Transaction::where('purpose_type', 'paystack_payout')->where('amount', 20000)->first()->meta_data['held']);
        Mail::assertQueued(GenericAppNotification::class, fn ($m) => $m->hasTo($this->author->email) && str_contains($m->title, 'on its way'));

        // Paystack confirms it: done, and the balance stays reduced.
        app(PaystackWebhookService::class)->handleWebhook(['event' => 'transfer.success', 'data' => ['reference' => $first->reference]]);
        $this->assertSame('succeeded', $first->fresh()->status);
        $this->assertEquals(30000, $this->available());
    }

    #[Test]
    public function a_waiting_withdrawal_still_goes_to_the_bank_the_author_had_when_they_asked(): void
    {
        $this->earn(50000);
        $paystack = $this->mock(PaystackTransferService::class);
        $paystack->shouldReceive('nairaBalance')->andReturn(0.0);
        $this->withdraw(10000)->assertOk();
        $this->author->forceFill(['paystack_recipient_code' => 'RCP_someone_else'])->save();

        $paystack = $this->mock(PaystackTransferService::class);
        $paystack->shouldReceive('nairaBalance')->andReturn(90000.0);
        $paystack->shouldReceive('initiateTransfer')->once()->with(1000000, 'RCP_author', \Mockery::any(), \Mockery::any())->andReturn(['status' => 'pending']);

        $this->artisan('payouts:send-waiting')->assertSuccessful();
    }

    #[Test]
    public function transfer_approval_by_one_time_code_is_reported_to_the_team(): void
    {
        $this->earn(50000);
        $paystack = $this->mock(PaystackTransferService::class);
        $paystack->shouldReceive('nairaBalance')->andReturn(100000.0);
        $paystack->shouldReceive('initiateTransfer')->andReturn(['status' => 'otp', 'transfer_code' => 'TRF_otp']);

        $this->withdraw(10000)->assertOk()->assertJsonPath('data.status', 'queued');

        $this->assertTrue($this->payout()->meta_data['awaiting_otp']);
        $this->alerted('one-time code');
        // It is not retried automatically: approving it in Paystack completes it.
        $paystack->shouldReceive('initiateTransfer')->never();
        $this->artisan('payouts:send-waiting')->assertSuccessful();
    }

    #[Test]
    public function a_withdrawal_paystack_refuses_fails_gives_the_money_back_and_alerts_the_team(): void
    {
        $this->earn(50000);
        $paystack = $this->mock(PaystackTransferService::class);
        $paystack->shouldReceive('nairaBalance')->andReturn(100000.0);
        $paystack->shouldReceive('initiateTransfer')->andThrow(new \RuntimeException('Paystack transfer failed: Invalid recipient'));

        $this->withdraw(10000)->assertStatus(422);

        $this->assertSame('failed', $this->payout()->status);
        $this->assertEquals(50000, $this->available());
        $this->alerted('refused by Paystack');
    }

    #[Test]
    public function a_transfer_the_bank_reverses_gives_the_author_their_money_back(): void
    {
        $this->earn(50000);
        $paystack = $this->mock(PaystackTransferService::class);
        $paystack->shouldReceive('nairaBalance')->andReturn(100000.0);
        $paystack->shouldReceive('initiateTransfer')->andReturn(['status' => 'pending']);
        $this->withdraw(10000)->assertOk();
        $this->assertEquals(40000, $this->available());

        app(PaystackWebhookService::class)->handleWebhook(['event' => 'transfer.reversed', 'data' => ['reference' => $this->payout()->reference]]);

        $this->assertSame('failed', $this->payout()->status);
        $this->assertEquals(50000, $this->available());
    }

    #[Test]
    public function the_hourly_check_settles_withdrawals_whose_paystack_notification_never_arrived(): void
    {
        $this->earn(90000);
        $paystack = $this->mock(PaystackTransferService::class);
        $paystack->shouldReceive('nairaBalance')->andReturn(500000.0);
        $paystack->shouldReceive('initiateTransfer')->andReturn(['status' => 'pending']);
        foreach ([10000, 20000, 30000, 5000] as $amount) {
            $this->withdraw($amount)->assertOk();
            $this->travel(1)->minutes();
        }
        $sent = Transaction::where('amount', 10000)->first();
        $bounced = Transaction::where('amount', 20000)->first();
        $stillGoing = Transaction::where('amount', 30000)->first();
        $tooNew = Transaction::where('amount', 5000)->first();
        $tooNew->forceFill(['created_at' => now()->addHours(2)])->save(); // made after the check's 30-minute cutoff
        $this->travel(2)->hours();

        $paystack->shouldReceive('transferByReference')->with($sent->reference)->andReturn(['status' => 'success']);
        $paystack->shouldReceive('transferByReference')->with($bounced->reference)->andReturn(['status' => 'reversed', 'reason' => 'Account closed']);
        $paystack->shouldReceive('transferByReference')->with($stillGoing->reference)->andReturn(['status' => 'pending']);
        $paystack->shouldNotReceive('transferByReference')->with($tooNew->reference);

        $this->artisan('payouts:reconcile')->expectsOutputToContain('1 sent, 1 failed and returned, 1 still on their way')->assertSuccessful();

        $this->assertSame('succeeded', $sent->fresh()->status);
        $this->assertSame('failed', $bounced->fresh()->status);
        $this->assertSame('pending', $stillGoing->fresh()->status);
        $this->assertSame('pending', $tooNew->fresh()->status);
        $this->assertEquals(90000 - 10000 - 30000 - 5000, $this->available());
        Mail::assertQueued(GenericAppNotification::class, fn ($m) => $m->hasTo($this->author->email) && str_contains($m->title, 'Withdrawal Failed'));
    }

    #[Test]
    public function a_withdrawal_paystack_never_received_is_returned_after_a_day_and_waiting_ones_are_left_alone(): void
    {
        $this->earn(50000);
        $paystack = $this->mock(PaystackTransferService::class);
        $paystack->shouldReceive('nairaBalance')->andReturn(0.0);
        $this->withdraw(5000)->assertOk(); // waits for the balance: not the hourly check's job
        $paystack = $this->mock(PaystackTransferService::class);
        $paystack->shouldReceive('nairaBalance')->andReturn(90000.0);
        $paystack->shouldReceive('initiateTransfer')->andThrow(new \Illuminate\Http\Client\ConnectionException('timed out'));
        $this->withdraw(10000)->assertOk();
        $lost = Transaction::where('amount', 10000)->first();

        $paystack->shouldReceive('transferByReference')->with($lost->reference)->andReturn(null);
        $this->travel(2)->hours();
        $this->artisan('payouts:reconcile')->expectsOutputToContain('Checked 1 withdrawal(s): 0 sent, 0 failed')->assertSuccessful();
        $this->assertSame('pending', $lost->fresh()->status);

        $this->travel(1)->days();
        $this->artisan('payouts:reconcile')->expectsOutputToContain('1 failed and returned')->assertSuccessful();
        $this->assertSame('failed', $lost->fresh()->status);
        $this->assertSame('awaiting_funds', Transaction::where('amount', 5000)->first()->meta_data['held']);
        $this->assertEquals(45000, $this->available());
    }

    // ── Dollars (Stripe Connect) ──────────────────────────────────────

    private function dollarAuthor(float $earned): void
    {
        $this->author->forceFill(['kyc_account_id' => 'acct_author', 'payout_method' => 'stripe'])->save();
        $this->earn($earned, 'USD');
        Sanctum::actingAs($this->author);
    }

    #[Test]
    public function a_dollar_withdrawal_to_a_ready_stripe_account_is_sent_automatically(): void
    {
        $this->dollarAuthor(250);
        $stripe = $this->mock(PlatformStripe::class);
        $stripe->shouldReceive('canReceivePayouts')->with('acct_author')->andReturn(true);
        $stripe->shouldReceive('availableUsdCents')->andReturn(100000);
        $stripe->shouldReceive('transfer')->once()->with(12000, 'acct_author', \Mockery::type('array'), \Mockery::pattern('/^usd_withdrawal_/'))->andReturn('tr_123');

        $this->postJson('/api/author/wallet/payout-requests', ['amount' => 120])->assertOk()
            ->assertJsonPath('message', 'Withdrawal sent to your Stripe account. Stripe pays it to your bank on your usual schedule, normally within 2–7 business days.');

        $request = PayoutRequest::firstOrFail();
        $this->assertSame('completed', $request->status);
        $this->assertSame('tr_123', $request->transfer_id);
        Mail::assertQueued(GenericAppNotification::class, fn ($m) => $m->hasTo($this->author->email) && str_contains($m->title, 'on its way'));
        Mail::assertNotQueued(GenericAppNotification::class, fn ($m) => $m->hasTo('admin@example.com'));
        // Sent money counts against the balance.
        $this->postJson('/api/author/wallet/payout-requests', ['amount' => 200])->assertStatus(422);
    }

    #[Test]
    public function a_dollar_withdrawal_waits_for_the_stripe_balance_then_goes_out_by_itself(): void
    {
        $this->dollarAuthor(250);
        $stripe = $this->mock(PlatformStripe::class);
        $stripe->shouldReceive('canReceivePayouts')->andReturn(true);
        $stripe->shouldReceive('availableUsdCents')->andReturn(500, 50000);
        $stripe->shouldReceive('transfer')->once()->andReturn('tr_late');

        $this->postJson('/api/author/wallet/payout-requests', ['amount' => 120])->assertOk()
            ->assertJsonPath('message', 'Your withdrawal is confirmed and will be sent to your Stripe account shortly. We\'ll email you when it\'s on its way.');
        $this->assertSame('awaiting_funds', PayoutRequest::firstOrFail()->hold_reason);
        $this->alerted('waiting for the Stripe balance');

        $this->artisan('payouts:send-waiting')->expectsOutputToContain('1 dollar')->assertSuccessful();

        $this->assertSame('completed', PayoutRequest::firstOrFail()->status);
        $this->assertSame('tr_late', PayoutRequest::firstOrFail()->transfer_id);
    }

    #[Test]
    public function a_dollar_withdrawal_the_team_must_check_still_reaches_the_team(): void
    {
        $this->dollarAuthor(5000);
        $this->author->forceFill(['paystack_recipient_code' => null])->save(); // no naira bank to pay into either
        $stripe = $this->mock(PlatformStripe::class);
        $stripe->shouldReceive('canReceivePayouts')->andReturn(false);
        $stripe->shouldNotReceive('transfer');

        $this->postJson('/api/author/wallet/payout-requests', ['amount' => 100])->assertOk();
        $this->assertSame('review', PayoutRequest::firstOrFail()->hold_reason);
        Mail::assertQueued(GenericAppNotification::class, fn ($m) => $m->hasTo('admin@example.com') && str_contains($m->body, 'can\'t receive payouts yet'));

        // Above the automatic limit: the team decides.
        PayoutRequest::query()->delete();
        $this->postJson('/api/author/wallet/payout-requests', ['amount' => 1500])->assertOk();
        $this->assertStringContainsString('Above the automatic limit', PayoutRequest::firstOrFail()->admin_note);
    }

    #[Test]
    public function dollar_earnings_of_an_author_with_a_nigerian_bank_are_paid_in_naira_even_with_a_request_already_open(): void
    {
        // The CEO's case: $31.50 earned, $13 already requested, then $18 more: it was refused before.
        $this->earn(31.50, 'USD', 'stripe_card');
        $this->earn(20000); // naira earnings, which must not be touched
        $this->mock(PlatformStripe::class);
        $fx = $this->mock(\App\Services\Paystack\CurrencyConversionService::class);
        $fx->shouldReceive('getExchangeRate')->with('USD', 'NGN')->andReturn(1500.0);
        $paystack = $this->mock(PaystackTransferService::class);
        $paystack->shouldReceive('nairaBalance')->andReturn(900000.0);
        $paystack->shouldReceive('initiateTransfer')->once()->with(1950000, 'RCP_author', \Mockery::any(), \Mockery::type('string'))->andReturn(['status' => 'pending']);
        $paystack->shouldReceive('initiateTransfer')->once()->with(2700000, 'RCP_author', \Mockery::any(), \Mockery::type('string'))->andReturn(['status' => 'pending']);
        Sanctum::actingAs($this->author);

        $this->postJson('/api/author/wallet/payout-requests', ['amount' => 13])->assertOk();
        $this->postJson('/api/author/wallet/payout-requests', ['amount' => 18])->assertOk()
            ->assertJsonPath('message', 'Withdrawal sent: ₦27,000.00 ($18.00 at ₦1,500.00 per $1) is on its way to your bank. It usually arrives within minutes.');

        $this->assertSame(['processing', 'processing'], PayoutRequest::orderBy('id')->pluck('status')->all());
        $this->assertEquals(20000, $this->available()); // the naira wallet is untouched
        $this->getJson('/api/author/wallet/balance')->assertJsonPath('data.usd_earnings.available', 0.5);
        // Asking for more than is left is still refused.
        $this->postJson('/api/author/wallet/payout-requests', ['amount' => 1])->assertStatus(422);

        // Paystack confirms one; the bank returns the other, so its dollars come back.
        [$first, $second] = Transaction::where('purpose_type', 'paystack_payout')->orderBy('amount')->get()->all();
        app(PaystackWebhookService::class)->handleWebhook(['event' => 'transfer.success', 'data' => ['reference' => $first->reference]]);
        app(PaystackWebhookService::class)->handleWebhook(['event' => 'transfer.reversed', 'data' => ['reference' => $second->reference]]);

        $this->assertSame(['completed', 'rejected'], PayoutRequest::orderBy('id')->pluck('status')->all());
        $this->getJson('/api/author/wallet/balance')->assertJsonPath('data.usd_earnings.available', 18.5);
        $this->assertEquals(20000, $this->available());
    }

    #[Test]
    public function dollars_wait_out_the_pause_after_a_bank_account_change(): void
    {
        $this->earn(30, 'USD', 'stripe_card');
        $this->author->forceFill(['payout_hold_until' => now()->addHours(48)])->save();
        $this->mock(PlatformStripe::class);
        $fx = $this->mock(\App\Services\Paystack\CurrencyConversionService::class);
        $fx->shouldReceive('getExchangeRate')->andReturn(1500.0);
        $paystack = $this->mock(PaystackTransferService::class);
        $paystack->shouldReceive('nairaBalance')->andReturn(900000.0);
        $paystack->shouldNotReceive('initiateTransfer');
        Sanctum::actingAs($this->author);

        $this->postJson('/api/author/wallet/payout-requests', ['amount' => 20])->assertOk()
            ->assertJsonPath('message', fn ($m) => str_contains($m, 'Because your bank account was changed recently, it will be sent automatically after'));
        $this->assertSame('bank_change', PayoutRequest::first()->hold_reason);
        // Still paused: the waiting job leaves it alone.
        $this->artisan('payouts:send-waiting')->assertSuccessful();
        $this->assertSame('pending', PayoutRequest::first()->status);

        // After the pause it goes out on its own.
        $this->travel(49)->hours();
        $paystack->shouldReceive('initiateTransfer')->once()->with(3000000, 'RCP_author', \Mockery::any(), \Mockery::any())->andReturn(['status' => 'pending']);
        $this->artisan('payouts:send-waiting')->expectsOutputToContain('1 dollar withdrawal')->assertSuccessful();
        $this->assertSame('processing', PayoutRequest::first()->status);
    }

    #[Test]
    public function requests_waiting_for_the_team_can_be_paid_in_naira_after_the_upgrade(): void
    {
        $this->earn(40, 'USD', 'stripe_card');
        $old = PayoutRequest::create(['user_id' => $this->author->id, 'amount' => 13, 'currency' => 'USD', 'status' => 'pending']);
        $this->mock(PlatformStripe::class);
        $fx = $this->mock(\App\Services\Paystack\CurrencyConversionService::class);
        $fx->shouldReceive('getExchangeRate')->andReturn(1500.0);
        $paystack = $this->mock(PaystackTransferService::class);
        $paystack->shouldReceive('nairaBalance')->andReturn(900000.0);
        $paystack->shouldReceive('initiateTransfer')->once()->with(1950000, 'RCP_author', \Mockery::any(), \Mockery::any())->andReturn(['status' => 'pending']);

        $this->artisan('payouts:send-waiting')->assertSuccessful(); // not without the option
        $this->assertSame('pending', $old->fresh()->status);

        $this->artisan('payouts:send-waiting --include-review')->expectsOutputToContain('Paid 1 dollar request(s)')->assertSuccessful();
        $this->assertSame('processing', $old->fresh()->status);
    }

    // ── Apple and Google ──────────────────────────────────────────────

    private function appStoreSale(float $usd): void
    {
        Transaction::create([
            'id' => (string) Str::uuid(), 'user_id' => $this->author->id, 'reference' => uniqid('iap_'), 'status' => 'iap_pending',
            'currency' => 'USD', 'amount' => $usd, 'payment_provider' => 'apple', 'description' => 'App Store sale',
            'type' => 'payout', 'direction' => 'credit', 'purpose_type' => 'iap_book_purchase', 'purpose_id' => 1,
            'meta_data' => ['ngn_rate_at_sale' => 1500],
        ]);
    }

    #[Test]
    public function the_team_is_reminded_each_month_to_pay_app_store_earnings(): void
    {
        $this->appStoreSale(7);
        $this->appStoreSale(3.5);

        $this->artisan('payouts:app-store-reminder')->expectsOutputToContain('2 sales for 1 author(s)')->assertSuccessful();

        $this->alerted('App Store and Google Play earnings are waiting');
    }

    #[Test]
    public function app_store_earnings_wait_rather_than_fail_when_paystack_is_short(): void
    {
        $this->appStoreSale(20); // ₦30,000 at the rate locked at sale
        $paystack = $this->mock(PaystackTransferService::class);
        $paystack->shouldReceive('nairaBalance')->andReturn(1000.0);
        $paystack->shouldNotReceive('initiateTransfer');
        $admin = User::factory()->create();
        $admin->assignRole('superadmin');
        Sanctum::actingAs($admin);

        $res = $this->postJson('/api/admin/iap-payouts/process')->assertOk();

        $this->assertStringContainsString('Paystack balance is too low', $res->json('data.skipped.0.reason'));
        $this->assertSame(1, Transaction::where('status', 'iap_pending')->count());
    }

    #[Test]
    public function the_new_payout_jobs_are_on_the_schedule(): void
    {
        $scheduled = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())->map(fn ($e) => $e->command)->implode(' ');
        $this->assertStringContainsString('payouts:send-waiting', $scheduled);
        $this->assertStringContainsString('payouts:app-store-reminder', $scheduled);
        $this->assertStringContainsString('payouts:reconcile', $scheduled);
        $this->assertStringContainsString('payouts:weekly', $scheduled);
    }

    // ── Weekly automatic payouts (like Selar) ─────────────────────────

    #[Test]
    public function every_monday_the_available_naira_balance_is_paid_out_automatically(): void
    {
        $this->earn(42500.50);
        $other = User::factory()->create(['paystack_recipient_code' => 'RCP_off', 'weekly_payout' => false]);
        Transaction::create(['id' => (string) Str::uuid(), 'user_id' => $other->id, 'reference' => uniqid('e_'), 'status' => 'succeeded', 'currency' => 'NGN',
            'amount' => 9000, 'payment_provider' => 'app', 'description' => 'Sale', 'type' => 'payout', 'direction' => 'credit',
            'purpose_type' => 'creator_sale', 'purpose_id' => 1])->forceFill(['created_at' => now()->subDays(10)])->save();
        $this->mock(PlatformStripe::class);
        $paystack = $this->mock(PaystackTransferService::class);
        $paystack->shouldReceive('nairaBalance')->andReturn(500000.0);
        $paystack->shouldReceive('initiateTransfer')->once()->with(4250050, 'RCP_author', \Mockery::any(), \Mockery::type('string'))->andReturn(['status' => 'pending']);

        $this->artisan('payouts:weekly')->expectsOutputToContain('1 naira (₦42,500.50)')->assertSuccessful();

        $payout = $this->payout();
        $this->assertSame('pending', $payout->status);
        $this->assertTrue($payout->meta_data['weekly']);
        $this->assertEquals(0, $this->available());
        Mail::assertQueued(GenericAppNotification::class, fn ($m) => $m->hasTo($this->author->email) && str_contains($m->title, 'weekly SBA Reads payout'));

        // Running again in the same week sends nothing more (the first is still on its way).
        $this->earn(5000);
        $this->artisan('payouts:weekly')->expectsOutputToContain('0 naira')->assertSuccessful();
    }

    #[Test]
    public function weekly_payouts_skip_small_balances_new_bank_accounts_and_wait_when_paystack_is_short(): void
    {
        $this->mock(PlatformStripe::class);
        $paystack = $this->mock(PaystackTransferService::class);
        $paystack->shouldReceive('nairaBalance')->andReturn(100.0);
        $paystack->shouldNotReceive('initiateTransfer');

        $this->earn(800); // below the ₦1,000 minimum
        $this->artisan('payouts:weekly')->expectsOutputToContain('0 naira')->assertSuccessful();

        $this->earn(20000);
        $this->author->forceFill(['payout_hold_until' => now()->addDay()])->save();
        $this->artisan('payouts:weekly')->expectsOutputToContain('0 naira')->assertSuccessful();

        $this->author->forceFill(['payout_hold_until' => null])->save();
        $this->artisan('payouts:weekly')->expectsOutputToContain('1 naira (₦20,800.00)')->assertSuccessful();
        $this->assertSame('awaiting_funds', $this->payout()->meta_data['held']);
        $this->alerted('waiting for the Paystack balance');
    }

    #[Test]
    public function every_monday_the_dollar_balance_is_paid_from_the_authors_stripe_account(): void
    {
        $this->author->forceFill(['kyc_account_id' => 'acct_author', 'paystack_recipient_code' => null])->save();
        $stripe = $this->mock(PlatformStripe::class);
        $stripe->shouldReceive('canReceivePayouts')->with('acct_author')->andReturn(true);
        $stripe->shouldReceive('accountAvailableUsdCents')->with('acct_author')->andReturn(15075);
        $stripe->shouldReceive('payoutToBank')->once()->with('acct_author', 15075, \Mockery::pattern('/^weekly_payout_acct_author_\d{4}-\d{2}$/'))
            ->andReturn(['id' => 'po_1', 'amount' => 15075, 'currency' => 'usd', 'status' => 'pending', 'destination' => 'ba_1', 'type' => 'bank_account',
                'arrival_date' => now()->addDays(3)->timestamp, 'created' => now()->timestamp]);

        $this->artisan('payouts:weekly')->expectsOutputToContain('1 dollar ($150.75)')->assertSuccessful();

        $this->assertDatabaseHas('stripe_payouts', ['stripe_payout_id' => 'po_1', 'user_id' => $this->author->id]);
        Mail::assertQueued(GenericAppNotification::class, fn ($m) => $m->hasTo($this->author->email) && str_contains($m->body, '$150.75'));
    }

    #[Test]
    public function the_wallet_shows_what_was_withdrawn_in_the_authors_own_currency(): void
    {
        // Naira author: sent and on-the-way payouts count, a failed one doesn't.
        foreach ([['succeeded', 3000], ['pending', 500], ['failed', 1000]] as [$status, $amount]) {
            Transaction::create([
                'id' => (string) Str::uuid(), 'user_id' => $this->author->id, 'reference' => uniqid('p_'), 'status' => $status,
                'currency' => 'NGN', 'amount' => $amount, 'payment_provider' => 'paystack', 'description' => 'Withdrawal',
                'type' => 'payout', 'direction' => 'debit', 'purpose_type' => 'paystack_payout', 'purpose_id' => 1,
            ]);
        }
        $this->mock(PaystackTransferService::class);
        Sanctum::actingAs($this->author);
        $this->getJson('/api/author/wallet/balance')->assertOk()
            ->assertJsonPath('data.withdrawn.amount', 3500)->assertJsonPath('data.withdrawn.currency', 'NGN');

        // Stripe author: payouts to their bank, in dollars.
        $john = User::factory()->create(['account_type' => 'author', 'payout_method' => 'stripe', 'kyc_account_id' => 'acct_john']);
        $john->assignRole('author');
        foreach ([['paid', 6500], ['failed', 900]] as $i => [$status, $cents]) {
            \App\Models\StripePayout::createFromStripeObject($john->id, ['id' => "po_$i", 'amount' => $cents, 'currency' => 'usd', 'status' => $status,
                'destination' => 'ba_1', 'type' => 'bank_account', 'arrival_date' => now()->timestamp, 'created' => now()->timestamp]);
        }
        $this->mock(\App\Services\Stripe\StripeConnectService::class)->shouldReceive('retrieveAccountBalance')
            ->andReturn(response()->json(['data' => ['available' => [['currency' => 'usd', 'amount' => 0]], 'pending' => []]]));
        Sanctum::actingAs($john);
        $this->getJson('/api/author/wallet/balance')->assertOk()
            ->assertJsonPath('data.withdrawn.amount', 65)->assertJsonPath('data.withdrawn.currency', 'USD');
    }

    #[Test]
    public function an_author_can_switch_weekly_payouts_off_and_the_wallet_shows_it(): void
    {
        $this->mock(PaystackTransferService::class);
        Sanctum::actingAs($this->author);
        $this->getJson('/api/author/wallet/balance')->assertOk()->assertJsonPath('data.weekly_payout.enabled', true)
            ->assertJsonPath('data.weekly_payout.minimum_ngn', 1000);

        $this->postJson('/api/author/wallet/weekly-payout', ['enabled' => false])->assertOk()->assertJsonPath('data.weekly_payout.enabled', false);
        $this->assertFalse($this->author->fresh()->weekly_payout);
        $this->getJson('/api/author/wallet/balance')->assertJsonPath('data.weekly_payout.next_at', null);

        $this->earn(30000);
        $this->mock(PlatformStripe::class);
        $this->artisan('payouts:weekly')->expectsOutputToContain('0 naira')->assertSuccessful();
    }
}
