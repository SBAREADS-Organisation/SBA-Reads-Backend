<?php

namespace Tests\Feature;

use App\Models\LedgerEntry;
use App\Models\PayoutRequest;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Ledger\Ledger;
use App\Services\Payouts\NairaPayouts;
use App\Services\Wallet\NairaWallet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** The shadow money ledger follows every money change, never edits a row, and matches the wallets. */
class LedgerTest extends TestCase
{
    use RefreshDatabase;

    private User $author;

    protected function setUp(): void
    {
        parent::setUp();
        config(['creators.alert_email' => 'alerts@example.com', 'ledger.shadow' => true]);
        Http::fake();
        Mail::fake();
        $this->author = User::factory()->create(['account_type' => 'author', 'paystack_recipient_code' => 'RCP_x']);
    }

    private function sale(float $amount, int $daysAgo = 10, string $currency = 'NGN', ?string $provider = 'app'): Transaction
    {
        $t = (new Transaction)->forceFill([
            'id' => (string) Str::uuid(), 'user_id' => $this->author->id, 'reference' => uniqid('s_'), 'status' => 'succeeded',
            'currency' => $currency, 'amount' => $amount, 'payment_provider' => $provider, 'description' => 'Sale',
            'type' => 'payout', 'direction' => 'credit', 'purpose_type' => 'creator_sale', 'purpose_id' => 1,
            'created_at' => now()->subDays($daysAgo),
        ]);
        $t->save();

        return $t;
    }

    private function assertMatchesWallet(): void
    {
        $wallet = NairaWallet::for($this->author->id);
        $ledger = Ledger::balance($this->author->id);
        foreach (['earned', 'pending', 'paid_out', 'available'] as $field) {
            $this->assertSame(Ledger::minor($wallet[$field]), $ledger[$field], "naira $field");
        }
    }

    private function rows(): array
    {
        return LedgerEntry::where('user_id', $this->author->id)->orderBy('id')->get()
            ->map(fn ($e) => [$e->wallet, $e->kind, $e->amount_minor])->all();
    }

    #[Test]
    public function sales_and_withdrawals_are_recorded_and_a_failed_withdrawal_adds_a_correcting_row(): void
    {
        $this->sale(10000);
        $this->sale(2500, daysAgo: 1); // still inside the hold
        $payout = NairaPayouts::record($this->author, 4000, 'Withdrawal');
        $this->assertMatchesWallet();
        $this->assertSame(600000, Ledger::balance($this->author->id)['available']);
        $this->assertSame(250000, Ledger::balance($this->author->id)['pending']);

        $payout->update(['status' => 'failed']); // Paystack refused it: the money is back
        $this->assertMatchesWallet();
        $this->assertSame(1000000, Ledger::balance($this->author->id)['available']);

        // Nothing was edited: the failure is a new row that cancels the withdrawal.
        $this->assertSame([
            ['ngn', 'earning', 1000000],
            ['ngn', 'earning', 250000],
            ['ngn', 'payout', -400000],
            ['ngn', 'payout_reversal', 400000],
        ], $this->rows());
    }

    #[Test]
    public function a_refund_takes_the_earning_back_with_a_new_row(): void
    {
        $sale = $this->sale(5000);
        $sale->update(['status' => 'refunded']);

        $this->assertMatchesWallet();
        $this->assertSame([['ngn', 'earning', 500000], ['ngn', 'earning_reversal', -500000]], $this->rows());
    }

    #[Test]
    public function dollar_requests_come_off_the_dollar_balance_and_a_rejected_one_goes_back(): void
    {
        $this->sale(31.5, currency: 'USD', provider: 'stripe');
        $this->sale(4, currency: 'USD', provider: 'apple'); // in-app purchases are paid separately
        $request = PayoutRequest::create(['user_id' => $this->author->id, 'amount' => 13, 'currency' => 'USD', 'status' => 'pending']);

        $this->assertSame(1850, Ledger::balance($this->author->id, Ledger::USD)['available']);
        $request->update(['status' => 'rejected']);
        $this->assertSame(3150, Ledger::balance($this->author->id, Ledger::USD)['available']);
        $this->artisan('ledger:sync --check')->expectsOutputToContain('match to the kobo')->assertSuccessful();
    }

    #[Test]
    public function the_first_run_fills_in_past_history_and_running_again_adds_nothing(): void
    {
        config(['ledger.shadow' => false]); // as before this was deployed
        $this->sale(8000);
        NairaPayouts::record($this->author, 3000, 'Withdrawal');
        $this->assertSame(0, LedgerEntry::count());

        $this->artisan('ledger:sync --check')->expectsOutputToContain('2 row(s) added')
            ->expectsOutputToContain('all 1 author(s) match to the kobo')->assertSuccessful();
        $this->artisan('ledger:sync')->expectsOutputToContain('0 row(s) added')->assertSuccessful();
        $this->assertMatchesWallet();
    }

    #[Test]
    public function a_change_made_without_the_model_is_caught_by_the_nightly_run(): void
    {
        $payout = NairaPayouts::record($this->author, 3000, 'Withdrawal');
        $this->sale(8000);
        DB::table('transactions')->where('id', $payout->id)->update(['status' => 'failed']); // skips model events

        $this->artisan('ledger:sync --check')->expectsOutputToContain('1 row(s) added')
            ->expectsOutputToContain('match to the kobo')->assertSuccessful();
        $this->assertMatchesWallet();
    }

    #[Test]
    public function a_difference_alerts_the_team(): void
    {
        $this->sale(8000);
        LedgerEntry::create(['user_id' => $this->author->id, 'wallet' => 'ngn', 'amount_minor' => 100, 'kind' => 'earning',
            'source_type' => 'adjustment', 'source_id' => 'stray', 'seq' => 1, 'occurred_at' => now()->subDays(30)]);

        $this->artisan('ledger:sync --check')->expectsOutputToContain('naira earned: wallet ₦8,000.00, ledger ₦8,001.00')
            ->expectsOutputToContain('2 difference(s) across 1 author(s)')->assertSuccessful();
        Mail::assertQueued(\App\Mail\Generic\GenericAppNotification::class, fn ($m) => $m->hasTo('alerts@example.com'));
    }

    #[Test]
    public function moving_a_sale_date_still_matches_the_wallet(): void
    {
        $sale = $this->sale(6000, daysAgo: 2);
        $this->assertSame(600000, Ledger::balance($this->author->id)['pending']);

        $sale->forceFill(['created_at' => now()->subDays(20)])->save();

        $this->assertMatchesWallet();
        $this->assertSame(600000, Ledger::balance($this->author->id)['available']);
    }

    #[Test]
    public function a_deleted_request_or_sale_stops_counting(): void
    {
        $this->sale(40, currency: 'USD', provider: 'stripe');
        $first = PayoutRequest::create(['user_id' => $this->author->id, 'amount' => 10, 'currency' => 'USD', 'status' => 'pending']);
        PayoutRequest::create(['user_id' => $this->author->id, 'amount' => 5, 'currency' => 'USD', 'status' => 'pending']);

        $first->delete(); // through the model: cancelled straight away
        $this->assertSame(3500, Ledger::balance($this->author->id, Ledger::USD)['available']);

        PayoutRequest::query()->delete(); // in bulk, skipping model events: cancelled by the nightly run
        $this->artisan('ledger:sync --check')->expectsOutputToContain('match to the kobo')->assertSuccessful();
        $this->assertSame(4000, Ledger::balance($this->author->id, Ledger::USD)['available']);
    }

    #[Test]
    public function rows_can_never_be_changed_or_deleted(): void
    {
        $this->sale(1000);
        $row = LedgerEntry::first();

        $this->expectException(\LogicException::class);
        $row->update(['amount_minor' => 1]);
    }

    #[Test]
    public function a_ledger_problem_never_stops_a_payment_being_saved(): void
    {
        Schema::drop('ledger_entries');

        $sale = $this->sale(1000);

        $this->assertDatabaseHas('transactions', ['id' => $sale->id, 'status' => 'succeeded']);
    }
}
