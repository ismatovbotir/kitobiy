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
        // A book being added by photos, from the website or the Telegram bot, until it is added or dropped.
        Schema::create('book_intakes', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('library_id')->constrained()->cascadeOnDelete();
            $table->string('channel', 16);
            $table->string('status', 16)->default('collecting');
            // What the reader found, as returned (fields, confidence, sources, crop boxes).
            $table->json('extracted')->nullable();
            // The open questions and the user's answers.
            $table->json('questions')->nullable();
            // The fields the user changed before adding: before/after, to measure reading quality.
            $table->json('corrections')->nullable();
            $table->foreignId('edition_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('copy_id')->nullable()->constrained()->nullOnDelete();
            // How the book was matched to the catalog: isbn, title, user, new.
            $table->string('matched_by', 16)->nullable();
            $table->text('error')->nullable();
            // The bot message showing the draft, so it can be updated in place.
            $table->bigInteger('telegram_message_id')->nullable();
            $table->timestamp('queued_at')->nullable();
            $table->timestamp('read_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'queued_at']);
            $table->index(['user_id', 'status']);
            $table->index('library_id');
            $table->index('edition_id');
        });

        // Photos stay in Telegram (the admin group); only their ids are kept.
        Schema::create('book_intake_photos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('book_intake_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 16)->default('other');
            $table->unsignedSmallInteger('position')->default(0);
            $table->string('file_id');
            $table->string('file_unique_id', 64);
            // The rotated and cropped version, sent to the admin group by us.
            $table->string('processed_file_id')->nullable();
            $table->unsignedSmallInteger('width')->nullable();
            $table->unsignedSmallInteger('height')->nullable();
            $table->timestamps();

            $table->index(['book_intake_id', 'position']);
        });

        // One request to the AI model: for cost and quality monitoring.
        Schema::create('book_intake_readings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('book_intake_id')->constrained()->cascadeOnDelete();
            $table->string('model', 64);
            $table->unsignedInteger('input_tokens')->default(0);
            $table->unsignedInteger('output_tokens')->default(0);
            $table->unsignedInteger('cache_read_tokens')->default(0);
            // In millionths of a US dollar.
            $table->unsignedInteger('cost_micros')->default(0);
            $table->unsignedInteger('duration_ms')->default(0);
            $table->string('stop_reason', 32)->nullable();
            $table->text('error')->nullable();
            $table->timestamps();

            $table->index('book_intake_id');
            $table->index('created_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('book_intake_readings');
        Schema::dropIfExists('book_intake_photos');
        Schema::dropIfExists('book_intakes');
    }
};
