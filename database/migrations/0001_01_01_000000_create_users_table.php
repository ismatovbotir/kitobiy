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
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            // Set when the person proves they are real: pressing Start in the Telegram bot (SMS later).
            $table->timestamp('confirmed_at')->nullable();
            $table->string('password');
            $table->char('country_code', 2)->nullable();
            // An ISO 3166-2 code for Uzbekistan (UZ-AN), typed text for other countries.
            $table->string('region', 100)->nullable();
            $table->string('city', 100)->nullable();
            $table->date('birth_date')->nullable();
            $table->boolean('is_super_admin')->default(false);
            $table->timestamp('suspended_at')->nullable();
            // Added in the profile, digits only with the country code (998901234567). The bot links
            // the account when the person shares this same number from their own Telegram.
            $table->string('phone', 20)->nullable()->unique();
            $table->timestamp('phone_verified_at')->nullable();
            $table->bigInteger('telegram_chat_id')->nullable()->unique();
            $table->string('telegram_link_token', 64)->nullable()->unique();
            $table->timestamp('telegram_link_expires_at')->nullable();
            // The library the user works in. No FK: libraries are created later; User::currentLibrary() ignores a stale id.
            $table->unsignedBigInteger('current_library_id')->nullable();
            $table->rememberToken();
            $table->timestamps();
        });

        Schema::create('password_reset_tokens', function (Blueprint $table) {
            $table->string('email')->primary();
            $table->string('token');
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('sessions', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->foreignId('user_id')->nullable()->index();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->longText('payload');
            $table->integer('last_activity')->index();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('users');
        Schema::dropIfExists('password_reset_tokens');
        Schema::dropIfExists('sessions');
    }
};
