<?php

namespace Tests\Feature;

use App\Http\Controllers\Print\AuthorPrintController;
use App\Models\AppSetting;
use App\Models\Book;
use App\Models\PrintEdition;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Role;
use Tests\Support\MiniPdf;
use Tests\TestCase;

/** "Create paperback": an author's approved book becomes a printed edition, with every file checked automatically. */
class PaperbackTest extends TestCase
{
    use RefreshDatabase;

    private User $author;
    private Book $book;

    protected function setUp(): void
    {
        parent::setUp();
        Role::findOrCreate('author', 'api');
        config(['print.enabled' => true]);
        foreach (['cost_per_page' => 10, 'cover_cost' => 500, 'binding_cost' => 200, 'packaging_cost' => 100] as $k => $v) {
            AppSetting::set("print.$k", $v);
        }

        $disk = Mockery::mock(Storage::fake('s3'))->makePartial();
        $disk->shouldReceive('temporaryUploadUrl')->andReturnUsing(fn ($key) => ['url' => "https://upload.example/$key", 'headers' => []]);
        Storage::set('s3', $disk);

        $this->author = User::factory()->create(['account_type' => 'author']);
        $this->author->assignRole('author');
        $this->book = Book::factory()->create(['author_id' => $this->author->id, 'status' => 'approved', 'title' => 'Lagos Nights']);
        Sanctum::actingAs($this->author);
    }

    private function start(string $size = 'a5'): int
    {
        return $this->postJson('/api/author/print/editions', ['book_id' => $this->book->id, 'size' => $size])->assertCreated()->json('data.edition.id');
    }

    /** Asks for an upload link, "uploads" the PDF there, then attaches it (which runs the check). */
    private function upload(int $id, string $kind, string $pdf)
    {
        $key = $this->postJson("/api/author/print/editions/$id/upload-url", ['kind' => $kind, 'file_name' => "$kind.pdf", 'size' => strlen($pdf)])
            ->assertOk()->json('data.file_key');
        Storage::disk('s3')->put($key, $pdf);

        return $this->postJson("/api/author/print/editions/$id/files", ['kind' => $kind, 'file_key' => $key]);
    }

    private function a5(int $pages): string
    {
        return MiniPdf::make(array_fill(0, $pages, [148, 210]));
    }

    #[Test]
    public function authors_cannot_see_it_until_it_is_switched_on(): void
    {
        config(['print.enabled' => false]);
        $this->getJson('/api/author/print/editions')->assertNotFound();
    }

    #[Test]
    public function the_whole_journey_from_files_to_on_sale(): void
    {
        $this->getJson('/api/author/print/editions')->assertOk()->assertJsonPath('data.books.0.title', 'Lagos Nights');
        $id = $this->start();

        // Cover first is refused: its size depends on the page count.
        $this->postJson("/api/author/print/editions/$id/upload-url", ['kind' => 'cover', 'file_name' => 'c.pdf', 'size' => 10])->assertStatus(422);

        $this->upload($id, 'interior', $this->a5(120))->assertOk()
            ->assertJsonPath('message', 'Inside pages checked: 120 pages. Next, upload the cover.')
            ->assertJsonPath('data.edition.pages', 120)
            ->assertJsonPath('data.edition.dimensions.cover.spine_mm', 7.2);

        // A5, 120 pages: cover 148 × 2 + 7.2 + 6 = 309.2 mm by 216 mm.
        $this->upload($id, 'cover', MiniPdf::make([[300, 216]]))->assertStatus(422)
            ->assertJsonPath('error', fn ($e) => str_contains($e, 'must be 309.2 × 216 mm'));
        $this->upload($id, 'cover', MiniPdf::make([[309.2, 216]]))->assertOk()->assertJsonPath('message', 'Cover checked. Next, set your price.');

        // Print cost 800 + 120 × 10 = ₦2,000; lowest price ₦2,600.
        $this->postJson("/api/author/print/editions/$id/price", ['price' => 2500])->assertStatus(422)->assertJsonPath('data.minimum_price', 2600);
        $this->postJson("/api/author/print/editions/$id/price", ['price' => 5000])->assertOk()
            ->assertJsonPath('data.edition.split.author', 1271.25); // (₦5,000 − ₦2,000 print − ₦175 card fee) × 45%

        $this->postJson("/api/author/print/editions/$id/publish", [])->assertStatus(422)->assertJsonPath('error', 'Please read and accept the print terms.');
        $this->postJson("/api/author/print/editions/$id/publish", ['accept_terms' => true, 'isbn' => '978-0-306-40615-8'])->assertStatus(422);
        $this->postJson("/api/author/print/editions/$id/publish", ['accept_terms' => true, 'isbn' => '978-0-306-40615-7'])->assertOk()
            ->assertJsonPath('data.edition.status', 'live')->assertJsonPath('data.edition.isbn', '9780306406157');

        // Live: files can't change until sales are paused.
        $this->postJson("/api/author/print/editions/$id/upload-url", ['kind' => 'interior', 'file_name' => 'i.pdf', 'size' => 10])->assertStatus(409);
        $this->postJson("/api/author/print/editions/$id/pause")->assertOk()->assertJsonPath('data.edition.status', 'paused');
    }

    #[Test]
    public function wrong_page_size_and_too_few_pages_are_explained(): void
    {
        $id = $this->start();

        $this->upload($id, 'interior', MiniPdf::make(array_fill(0, 30, [210, 297])))->assertStatus(422)
            ->assertJsonPath('error', fn ($e) => str_contains($e, 'The pages are 210 × 297 mm, but every page must be 148 × 210 mm'));
        $this->upload($id, 'interior', $this->a5(10))->assertStatus(422)
            ->assertJsonPath('error', fn ($e) => str_contains($e, 'The book has 10 pages; a printed book needs at least 24.'));
        $this->upload($id, 'interior', 'not a pdf at all')->assertStatus(422)
            ->assertJsonPath('error', fn ($e) => str_contains($e, 'could not be read as a PDF'));

        // Page size set once for the whole document (common in exported PDFs), with bleed: accepted.
        $this->upload($id, 'interior', MiniPdf::make(array_fill(0, 40, [151, 216]), inheritSize: true))->assertOk()
            ->assertJsonPath('data.edition.pages', 40);
    }

    #[Test]
    public function a_new_page_count_checks_the_cover_again(): void
    {
        $id = $this->start();
        $this->upload($id, 'interior', $this->a5(120))->assertOk();
        $this->upload($id, 'cover', MiniPdf::make([[309.2, 216]]))->assertOk();

        $this->upload($id, 'interior', $this->a5(200))->assertOk()
            ->assertJsonPath('data.edition.cover.check.passed', false)
            ->assertJsonPath('data.edition.next_step', 'Upload a cover that passes the check.');
    }

    #[Test]
    public function only_the_authors_own_approved_books_and_files(): void
    {
        $pending = Book::factory()->create(['author_id' => $this->author->id, 'status' => 'pending']);
        $someoneElses = Book::factory()->create(['status' => 'approved']);

        $this->postJson('/api/author/print/editions', ['book_id' => $pending->id, 'size' => 'a5'])->assertStatus(422);
        $this->postJson('/api/author/print/editions', ['book_id' => $someoneElses->id, 'size' => 'a5'])->assertNotFound();
        $id = $this->start();
        $this->postJson('/api/author/print/editions', ['book_id' => $this->book->id, 'size' => '6x9'])->assertStatus(409);

        // A file key from somewhere else can't be attached.
        Storage::disk('s3')->put('books/content/other.pdf', $this->a5(30));
        $this->postJson("/api/author/print/editions/$id/files", ['kind' => 'interior', 'file_key' => 'books/content/other.pdf'])->assertStatus(422);

        $other = PrintEdition::create(['book_id' => $someoneElses->id, 'user_id' => $someoneElses->author_id, 'size' => 'a5']);
        $this->getJson("/api/author/print/editions/{$other->id}")->assertNotFound();
    }

    #[Test]
    public function a_book_listed_under_the_author_can_be_printed(): void
    {
        // My Books finds books through the authors list, not only the main author column.
        $listed = Book::factory()->create(['status' => 'approved']);
        $listed->authors()->syncWithoutDetaching([$this->author->id]);

        $this->getJson('/api/author/print/editions')->assertOk()
            ->assertJsonFragment(['id' => $listed->id]);
        $this->postJson('/api/author/print/editions', ['book_id' => $listed->id, 'size' => 'a5'])->assertCreated();
    }

    #[Test]
    public function isbns_are_checked(): void
    {
        $this->assertTrue(AuthorPrintController::validIsbn('978-0-306-40615-7'));
        $this->assertTrue(AuthorPrintController::validIsbn('0-306-40615-2'));
        $this->assertTrue(AuthorPrintController::validIsbn('0-8044-2957-X'));
        $this->assertFalse(AuthorPrintController::validIsbn('978-0-306-40615-8'));
        $this->assertFalse(AuthorPrintController::validIsbn('12345'));
    }
}
