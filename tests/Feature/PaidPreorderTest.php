<?php

namespace Tests\Feature;

use App\Models\Book;
use App\Models\DigitalBookPurchase;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Book\BookPurchaseService;
use App\Services\Paystack\PaystackWebhookService;
use App\Services\Stripe\StripeWebhookService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PaidPreorderTest extends TestCase
{
    use RefreshDatabase;

    private User $reader;

    private User $author;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['admin', 'superadmin', 'manager', 'author', 'user'] as $role) {
            Role::findOrCreate($role, 'api');
        }
        Mail::fake();
        Queue::fake();
        Notification::fake();

        $this->reader = User::factory()->create(['account_type' => 'reader']);
        $this->author = User::factory()->create(['account_type' => 'author', 'wallet_balance' => 0]);
    }

    private function book(bool $unreleased, bool $withFile = true): Book
    {
        return Book::factory()->create([
            'author_id' => $this->author->id,
            'actual_price' => 10,
            'is_preorder' => $unreleased,
            'release_at' => $unreleased ? now()->addWeek() : null,
            'files' => $withFile ? [['public_url' => 'https://example.com/book.pdf', 'public_id' => 'books/content/book.pdf']] : [],
        ]);
    }

    /** A paid purchase as the checkout leaves it, then confirmed by the payment provider. */
    private function pay(string $provider, Book $book): DigitalBookPurchase
    {
        $purchase = DigitalBookPurchase::create([
            'user_id' => $this->reader->id,
            'total_amount' => 10,
            'platform_fee_amount' => 2.5,
            'currency' => 'USD',
            'status' => 'pending',
        ]);
        $purchase->items()->create([
            'book_id' => $book->id,
            'author_id' => $this->author->id,
            'quantity' => 1,
            'price_at_purchase' => 10,
            'price_at_purchase_usd' => 10,
            'author_payout_amount' => 7.5,
            'author_payout_amount_usd' => 7.5,
            'platform_fee_amount' => 2.5,
            'platform_fee_amount_usd' => 2.5,
            'payout_status' => 'pending',
            'currency' => 'USD',
        ]);
        $transaction = Transaction::factory()->create([
            'user_id' => $this->reader->id,
            'purpose_type' => 'digital_book_purchase',
            'purpose_id' => $purchase->id,
            'status' => 'succeeded',
        ]);

        $this->confirm($provider, $transaction);

        return $purchase->fresh();
    }

    /** Follows the webhook path, including Paystack's check for an already-fulfilled purchase. */
    private function confirm(string $provider, Transaction $transaction): void
    {
        $service = app($provider === 'paystack' ? PaystackWebhookService::class : StripeWebhookService::class);
        if ($provider === 'paystack') {
            $fulfilled = new \ReflectionMethod($service, 'isPurchaseFulfilled');
            if ($fulfilled->invoke($service, $transaction)) return;
        }
        $method = new \ReflectionMethod($service, 'processSuccessfulDigitalBookPurchase');
        $method->invoke($service, $transaction, $this->reader->fresh());
    }

    private function owns(Book $book): bool
    {
        return app(BookPurchaseService::class)->userOwnsBook($this->reader, $book->id);
    }

    public static function providers(): array
    {
        return [['paystack'], ['stripe']];
    }

    #[Test]
    #[DataProvider('providers')]
    public function paying_for_an_unreleased_book_holds_it_until_release(string $provider): void
    {
        $book = $this->book(unreleased: true);

        $purchase = $this->pay($provider, $book);

        $this->assertSame('preordered', $purchase->status);
        $this->assertFalse($this->owns($book));
        $this->assertSame(7.5, (float) $this->author->fresh()->wallet_balance);

        Sanctum::actingAs($this->reader);
        $this->getJson("/api/books/{$book->id}")->assertOk()
            ->assertJsonPath('data.book.is_preordered', true)
            ->assertJsonPath('data.book.is_purchased', false)
            ->assertJsonPath('data.book.files', []);
    }

    #[Test]
    #[DataProvider('providers')]
    public function a_repeated_confirmation_does_not_pay_the_author_twice(string $provider): void
    {
        $book = $this->book(unreleased: true);
        $purchase = $this->pay($provider, $book);

        $this->confirm($provider, Transaction::where('purpose_id', $purchase->id)->where('purpose_type', 'digital_book_purchase')->first());

        $this->assertSame(7.5, (float) $this->author->fresh()->wallet_balance);
        $this->assertSame('preordered', $purchase->fresh()->status);
    }

    #[Test]
    #[DataProvider('providers')]
    public function a_preorder_unlocks_on_its_release_date(string $provider): void
    {
        $book = $this->book(unreleased: true);
        $purchase = $this->pay($provider, $book);

        $book->update(['release_at' => now()->subMinute()]);
        $this->artisan('books:release-preorders')->assertSuccessful();

        $this->assertTrue($this->owns($book));
        $this->assertSame('paid', $purchase->fresh()->status);
    }

    #[Test]
    #[DataProvider('providers')]
    public function released_books_still_unlock_straight_away(string $provider): void
    {
        $book = $this->book(unreleased: false);

        $purchase = $this->pay($provider, $book);

        $this->assertSame('paid', $purchase->status);
        $this->assertTrue($this->owns($book));
    }

    #[Test]
    #[DataProvider('providers')]
    public function a_preorder_without_its_file_waits_for_the_file_even_after_the_release_date(string $provider): void
    {
        $book = $this->book(unreleased: true, withFile: false);
        $purchase = $this->pay($provider, $book);
        $this->assertSame('preordered', $purchase->status);

        $book->update(['release_at' => now()->subMinute()]);
        $this->artisan('books:release-preorders')->assertSuccessful();
        Sanctum::actingAs($this->reader);
        $this->getJson('/api/books/my-purchases')->assertOk();

        $this->assertFalse($this->owns($book));
        $this->assertSame('preordered', $purchase->fresh()->status);

        // The author uploads the file: the next run gives buyers the book.
        $book->update(['files' => [['public_url' => 'https://example.com/book.pdf', 'public_id' => 'books/content/book.pdf']]]);
        $this->artisan('books:release-preorders')->assertSuccessful();

        $this->assertTrue($this->owns($book));
        $this->assertSame('paid', $purchase->fresh()->status);
    }

    #[Test]
    public function a_purchase_after_the_release_date_still_waits_for_a_missing_file(): void
    {
        $book = $this->book(unreleased: true, withFile: false);
        $book->update(['release_at' => now()->subDay()]);

        $purchase = $this->pay('paystack', $book);

        $this->assertSame('preordered', $purchase->status);
        $this->assertFalse($this->owns($book));
    }

    private function upload(array $fields): \Illuminate\Testing\TestResponse
    {
        \Illuminate\Support\Facades\Storage::fake('s3');
        $media = \App\Models\MediaUpload::firstOrCreate(['public_id' => 'covers/x'], [
            'context' => 'book_cover', 'type' => 'image', 'folder' => 'covers',
            'url' => 'https://img.example/x.png', 'watermarked' => false, 'is_temporary' => false,
        ]);
        $this->mock(\App\Services\Cloudinary\CloudinaryMediaUploadService::class)
            ->shouldReceive('upload')->andReturn(['url' => 'https://img.example/x.png', 'public_id' => 'covers/x', 'id' => $media->id]);
        $author = User::factory()->create(['account_type' => 'author', 'kyc_status' => 'verified']);
        Sanctum::actingAs($author);

        return $this->post('/api/books', ['books' => [[
            'title' => 'Coming Soon', 'description' => 'Out next month.', 'actual_price' => '9.99', 'currency' => 'USD',
            'author_id' => $author->id, 'authors' => [$author->id], 'meta_data' => ['pages' => '120'],
            'cover_image' => \Illuminate\Http\UploadedFile::fake()->create('cover.png', 100, 'image/png'),
            ...$fields,
        ]]], ['Accept' => 'application/json']);
    }

    #[Test]
    public function a_preorder_can_be_uploaded_before_its_book_file(): void
    {
        $this->upload(['is_preorder' => '1', 'release_at' => now()->addMonth()->toDateString()])->assertCreated();

        $book = Book::where('title', 'Coming Soon')->firstOrFail();
        $this->assertTrue($book->is_preorder);
        $this->assertFalse($book->hasBookFile());
        $this->assertTrue($book->isUnreleasedPreorder());
    }

    #[Test]
    public function a_book_that_is_not_a_preorder_still_needs_its_file(): void
    {
        $this->upload([])->assertStatus(400)->assertJsonPath('error', 'Please upload your book file (PDF).');
        $this->upload(['is_preorder' => '1'])->assertStatus(400)
            ->assertJsonPath('error','Please set a release date for your preorder, or upload your book file (PDF).');
        $this->assertDatabaseMissing('books', ['title' => 'Coming Soon']);
    }

    #[Test]
    public function the_author_is_reminded_to_upload_a_missing_preorder_file(): void
    {
        $due = $this->book(unreleased: true, withFile: false);
        $due->update(['release_at' => now()->addDays(3)->setTime(12, 0)]);
        $notDue = $this->book(unreleased: true, withFile: false);
        $notDue->update(['release_at' => now()->addDays(5)->setTime(12, 0)]);
        $this->book(unreleased: true); // has its file

        $this->artisan('books:remind-preorder-files')->expectsOutput('Sent 1 preorder file reminder(s).')->assertSuccessful();

        Mail::assertSent(\App\Mail\Generic\GenericAppNotification::class, fn ($mail) => $mail->hasTo($this->author->email)
            && str_contains($mail->body, $due->title) && str_contains($mail->body, 'released in 3 days'));
    }

    #[Test]
    public function a_reader_cannot_pay_twice_for_the_same_preorder(): void
    {
        $book = $this->book(unreleased: true);
        $this->pay('paystack', $book);

        Sanctum::actingAs($this->reader);
        $this->postJson('/api/books/purchase', ['books' => [$book->id], 'currency' => 'NGN'])
            ->assertStatus(409)
            ->assertJsonPath('error', 'You have already pre-ordered: ' . $book->title);
    }
}
