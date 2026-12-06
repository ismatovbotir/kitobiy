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
        // The works inside a book (its table of contents), e.g. the novels and stories of a collection.
        Schema::create('edition_contents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('edition_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('position')->default(0);
            // A heading the work is listed under, e.g. "Hikoyalar".
            $table->string('section')->nullable();
            $table->string('title');
            $table->string('search_text', 255)->default('');
            // As printed: usually a number, sometimes Roman (XII).
            $table->string('page', 16)->nullable();
            $table->timestamps();

            $table->index(['edition_id', 'position']);
            $table->index('search_text');
        });

        Schema::create('author_edition_content', function (Blueprint $table) {
            $table->foreignId('edition_content_id')->constrained()->cascadeOnDelete();
            $table->foreignId('author_id')->constrained()->cascadeOnDelete();
            $table->string('role', 20)->default('author');
            $table->unsignedSmallInteger('position')->default(0);

            $table->primary(['edition_content_id', 'author_id', 'role']);
            $table->index('author_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('author_edition_content');
        Schema::dropIfExists('edition_contents');
    }
};
