<?php

namespace App\Console\Commands;

use App\Mail\Generic\GenericAppNotification;
use App\Models\Book;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * A preorder can be listed before its book file is uploaded. Buyers only get the book once the file is
 * there, so the author is reminded 7, 3 and 1 days before the release date, and every day after it
 * while buyers are still waiting.
 */
class RemindPreorderFiles extends Command
{
    protected $signature = 'books:remind-preorder-files';

    protected $description = 'Remind authors to upload the book file for preorders listed without one.';

    public function handle(): int
    {
        $sent = 0;
        $today = now()->startOfDay();

        Book::where('is_preorder', true)
            ->whereNotNull('release_at')
            ->where(fn ($q) => $q->where('archived', false)->orWhereNull('archived'))
            ->whereRaw("(files IS NULL OR files::text IN ('null', '[]'))")
            ->get(['id', 'title', 'author_id', 'release_at'])
            ->each(function (Book $book) use ($today, &$sent) {
                $releaseDay = $book->release_at->copy()->setTimezone($today->getTimezone())->startOfDay();
                $days = (int) round($today->diffInDays($releaseDay, false));
                if ($days > 0 && ! in_array($days, [7, 3, 1], true)) {
                    return;
                }

                $author = User::find($book->author_id);
                if (! $author?->email) {
                    return;
                }

                $when = match (true) {
                    $days > 1 => "is released in {$days} days ({$book->release_at->format('j M Y')})",
                    $days === 1 => 'is released tomorrow',
                    $days === 0 => 'is released today',
                    default => 'passed its release date on ' . $book->release_at->format('j M Y'),
                };
                $message = "Your preorder \"{$book->title}\" {$when}, but its book file has not been uploaded yet.\n\n"
                    . "Readers who preordered it will get the book as soon as you upload the file. "
                    . "Open the SBA Reads app, go to your books, choose \"{$book->title}\", tap Edit and upload the PDF.";

                try {
                    Mail::to($author->email)->send(new GenericAppNotification('Upload the file for your preorder', $message));
                    $sent++;
                } catch (\Throwable $e) {
                    Log::warning("Preorder file reminder failed for book {$book->id}: {$e->getMessage()}");
                }
            });

        $this->info("Sent {$sent} preorder file reminder(s).");

        return self::SUCCESS;
    }
}
