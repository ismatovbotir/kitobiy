<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('editions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('work_id')->nullable()->constrained()->nullOnDelete();
            $table->string('title');
            $table->string('subtitle')->nullable();
            $table->string('search_text', 520)->default('');
            $table->string('language', 3)->nullable();
            // The book's own ISBN, shown on its page. Not unique: publishers reuse ISBNs and
            // reprints keep them. Every ISBN of a book, these included, is in edition_isbns for lookups.
            $table->string('isbn_13', 13)->nullable();
            $table->string('isbn_10', 10)->nullable();
            $table->foreignId('publisher_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedSmallInteger('published_year')->nullable();
            $table->unsignedInteger('page_count')->nullable();
            $table->string('series')->nullable();
            // As printed, e.g. "2" or "2-jild"; text because volumes are numbered in many ways.
            $table->string('volume', 32)->nullable();
            // Library classification codes printed in the imprint (УДК / ББК).
            $table->string('udc', 64)->nullable();
            $table->string('bbk', 64)->nullable();
            $table->string('cover_url', 2048)->nullable();
            $table->string('cover_path')->nullable();
            // A cover kept in Telegram (sent by photos): shown through our own route, never stored here.
            $table->string('cover_file_id')->nullable();
            $table->string('source', 32)->default('manual');
            $table->string('source_id')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            // Set by a super admin to keep the book off the public catalog pages.
            $table->boolean('hidden_from_catalog')->default(false);
            $table->timestamps();

            $table->index('work_id');
            $table->index('publisher_id');
            $table->index('title');
            $table->index('created_by');
            $table->unique(['source', 'source_id']);
        });

        Schema::create('edition_isbns', function (Blueprint $table) {
            $table->id();
            $table->foreignId('edition_id')->constrained()->cascadeOnDelete();
            // ISBN-13 form of a valid ISBN (ISBN-10s converted), else the normalized text as printed.
            $table->string('isbn', 13);
            $table->string('type', 16)->default('own');
            $table->timestamps();

            $table->unique(['edition_id', 'isbn']);
            $table->index('isbn');
        });

        Schema::create('edition_genre', function (Blueprint $table) {
            $table->foreignId('edition_id')->constrained()->cascadeOnDelete();
            $table->foreignId('genre_id')->constrained()->restrictOnDelete();

            $table->primary(['edition_id', 'genre_id']);
            $table->index('genre_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('edition_genre');
        Schema::dropIfExists('edition_isbns');
        Schema::dropIfExists('editions');
    }
};
