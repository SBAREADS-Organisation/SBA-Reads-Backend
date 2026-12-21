<?php

namespace Tests\Feature;

use App\Models\Book;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Print-on-demand foundations: sizes, automatic print cost, lowest price, profit split, and the book file for the hub. */
class PrintOnDemandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['admin', 'superadmin', 'manager', 'author'] as $role) {
            Role::findOrCreate($role, 'api');
        }
        config(['print.enabled' => true]);
    }

    private function author(): User
    {
        $author = User::factory()->create(['account_type' => 'author']);
        $author->assignRole('author');

        return $author;
    }

    private function admin(): User
    {
        $admin = User::factory()->create(['account_type' => 'reader']);
        $admin->assignRole('admin');

        return $admin;
    }

    /** Sample hub costs: ₦10 a page, cover ₦500, binding ₦200, packaging ₦100. */
    private function setCosts(): void
    {
        Sanctum::actingAs($this->admin());
        $this->postJson('/api/admin/print/settings', [
            'cost_per_page' => 10, 'cover_cost' => 500, 'binding_cost' => 200, 'packaging_cost' => 100,
        ])->assertOk()->assertJsonPath('data.ready', true);
    }

    #[Test]
    public function authors_cannot_see_it_until_it_is_switched_on_but_staff_can(): void
    {
        config(['print.enabled' => false]);
        Sanctum::actingAs($this->author());
        $this->getJson('/api/print/options')->assertStatus(404)->assertJsonPath('error', 'Printed books are coming soon.');

        Sanctum::actingAs($this->admin());
        $this->getJson('/api/print/options')->assertOk()->assertJsonPath('data.min_pages', 24)
            ->assertJsonPath('data.sizes.0.key', 'a5')->assertJsonPath('data.ready', false);
    }

    #[Test]
    public function nothing_is_priced_until_the_hub_costs_are_set(): void
    {
        Sanctum::actingAs($this->author());
        $this->postJson('/api/print/quote', ['size' => 'a5', 'pages' => 120])->assertStatus(503);
    }

    #[Test]
    public function print_cost_lowest_price_and_the_55_45_split_are_worked_out_from_the_pages(): void
    {
        $this->setCosts();
        Sanctum::actingAs($this->author());

        // 200 pages: 800 + 200 × 10 = ₦2,800 to print; lowest price ₦2,800 + 30% = ₦3,640, rounded up to ₦3,700.
        $this->postJson('/api/print/quote', ['size' => '6x9', 'pages' => 200])->assertOk()
            ->assertJsonPath('data.print_cost', 2800)
            ->assertJsonPath('data.minimum_price', 3700);

        // At ₦6,000: card fee ₦190 (1.5% + ₦100), profit ₦3,010, SBA Reads 55% = ₦1,655.50, author 45% = ₦1,354.50.
        $this->postJson('/api/print/quote', ['size' => '6x9', 'pages' => 200, 'price' => 6000])->assertOk()
            ->assertJsonPath('data.split.payment_fee', 190)
            ->assertJsonPath('data.split.profit', 3010)
            ->assertJsonPath('data.split.sba_reads', 1655.5)
            ->assertJsonPath('data.split.author', 1354.5)
            ->assertJsonPath('data.split.author_share_percent', 45);
    }

    #[Test]
    public function a_price_below_the_lowest_is_refused(): void
    {
        $this->setCosts();
        Sanctum::actingAs($this->author());

        $this->postJson('/api/print/quote', ['size' => 'a5', 'pages' => 200, 'price' => 3000])->assertStatus(422)
            ->assertJsonPath('error', 'The lowest price for this book is ₦3,700.00, so every copy covers printing and earns you something.');
    }

    #[Test]
    public function the_cover_size_follows_the_page_count(): void
    {
        $this->setCosts();
        Sanctum::actingAs($this->author());

        // 6×9 with 200 pages: spine 200 × 0.06 = 12 mm; cover 152.4 × 2 + 12 + 3 × 2 = 322.8 mm wide, 228.6 + 6 = 234.6 mm high.
        $this->postJson('/api/print/quote', ['size' => '6x9', 'pages' => 200])->assertOk()
            ->assertJsonPath('data.dimensions.cover.spine_mm', 12)
            ->assertJsonPath('data.dimensions.cover.width_mm', 322.8)
            ->assertJsonPath('data.dimensions.cover.height_mm', 234.6)
            ->assertJsonPath('data.dimensions.cover.spine_text_allowed', true)
            ->assertJsonPath('data.dimensions.manuscript.inside_margin_mm', 16);

        $this->postJson('/api/print/quote', ['size' => 'a5', 'pages' => 60])->assertOk()
            ->assertJsonPath('data.dimensions.cover.spine_text_allowed', false);
        $this->postJson('/api/print/quote', ['size' => 'a4', 'pages' => 60])->assertStatus(422);
        $this->postJson('/api/print/quote', ['size' => 'a5', 'pages' => 12])->assertStatus(422)
            ->assertJsonPath('error', 'A printed book needs at least 24 pages.');
    }

    #[Test]
    public function only_staff_can_change_the_costs_and_split(): void
    {
        Sanctum::actingAs($this->author());
        $this->postJson('/api/admin/print/settings', ['cost_per_page' => 1])->assertForbidden();

        Sanctum::actingAs($this->admin());
        $this->postJson('/api/admin/print/settings', ['sba_share_percent' => 60])->assertOk()
            ->assertJsonPath('data.settings.sba_share_percent', 60);
        $this->postJson('/api/admin/print/settings', ['sba_share_percent' => 120])->assertStatus(422);
    }

    #[Test]
    public function staff_can_download_the_authors_book_file_through_a_short_link(): void
    {
        Storage::fake('s3');
        Storage::disk('s3')->buildTemporaryUrlsUsing(fn ($path, $expires) => "https://files.example/$path?expires=" . $expires->timestamp);
        $book = Book::factory()->create(['title' => 'The Lagos Story', 'files' => [['public_id' => 'books/content/2026/12/01/abc.pdf', 'public_url' => 'https://bucket.s3.amazonaws.com/books/content/2026/12/01/abc.pdf']]]);
        $empty = Book::factory()->create(['files' => []]);

        Sanctum::actingAs($this->author());
        $this->getJson("/api/admin/print/books/{$book->id}/manuscript")->assertForbidden();

        Sanctum::actingAs($this->admin());
        $this->getJson("/api/admin/print/books/{$book->id}/manuscript")->assertOk()
            ->assertJsonPath('data.files.0.name', 'The Lagos Story.pdf')
            ->assertJsonPath('data.files.0.url', fn ($url) => str_starts_with($url, 'https://files.example/books/content/2026/12/01/abc.pdf?expires='));
        $this->getJson("/api/admin/print/books/{$empty->id}/manuscript")->assertNotFound();
    }
}
