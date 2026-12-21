<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Print-on-demand: a paperback edition of an author's book. The author uploads the inside pages and
 * the cover as PDFs (checked automatically against the approved sizes), sets a price no lower than
 * the minimum, accepts the print terms, and the edition goes on sale. Printed at the SBA Reads hub.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('print_editions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('book_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();   // the author
            $table->string('size', 8);                                        // a5, 6x9
            $table->unsignedSmallInteger('pages')->nullable();                // from the checked inside-pages PDF
            $table->string('interior_key')->nullable();                       // S3 key of the inside pages
            $table->json('interior_check')->nullable();                       // what the automatic check found
            $table->string('cover_key')->nullable();
            $table->json('cover_check')->nullable();
            $table->decimal('price', 12, 2)->nullable();                      // naira
            $table->string('isbn', 20)->nullable();
            $table->string('status', 16)->default('draft');                   // draft, live, paused
            $table->timestamp('terms_accepted_at')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->timestamps();

            $table->unique('book_id'); // one paperback per book
            $table->index(['user_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('print_editions');
    }
};
