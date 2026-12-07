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
        Schema::create('copies', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            // Typed from the label on kitobiy.uz/t: 7 Crockford Base32 characters.
            $table->string('short_code', 8)->unique();
            $table->foreignId('library_id')->constrained()->cascadeOnDelete();
            $table->foreignId('edition_id')->constrained()->restrictOnDelete();
            $table->foreignId('added_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('notes')->nullable();
            $table->boolean('hidden_from_gift_page')->default(false);
            $table->string('condition', 16)->nullable();
            $table->string('status', 16)->default('available');
            $table->timestamps();

            $table->index(['library_id', 'edition_id']);
            $table->index('edition_id');
            $table->index('added_by');
            $table->index('status');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('copies');
    }
};
