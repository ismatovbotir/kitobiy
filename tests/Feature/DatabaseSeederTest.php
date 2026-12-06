<?php

namespace Tests\Feature;

use App\Models\Library;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\SuperAdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class DatabaseSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_seeds_demo_library_with_duplicates(): void
    {
        $this->seed(DatabaseSeeder::class);

        $library = Library::where('slug', DatabaseSeeder::DEMO_LIBRARY_SLUG)->firstOrFail();
        $this->assertTrue($library->isOwnedBy(User::where('email', 'test@example.com')->firstOrFail()));
        $this->assertSame(2, $library->members()->count());
        $this->assertSame(15, $library->copies()->count());
        $this->assertSame(["O'tkan kunlar"], $library->duplicateEditions()->pluck('title')->all());
        $this->assertSame(['Мастер и Маргарита'], $library->sameWorkDuplicates()->pluck('original_title')->all());
    }

    public function test_demo_accounts_are_never_created_in_production(): void
    {
        $this->app->detectEnvironment(fn (): string => 'production');

        $this->artisan('db:seed', ['--force' => true])->assertSuccessful();

        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseCount('libraries', 0);
    }

    public function test_running_twice_does_not_fail_or_duplicate_data(): void
    {
        $this->seed(DatabaseSeeder::class);

        $this->seed(DatabaseSeeder::class);

        $this->assertDatabaseCount('libraries', 1);
        $this->assertDatabaseCount('copies', 15);
    }

    public function test_demo_accounts_are_confirmed(): void
    {
        $this->seed(DatabaseSeeder::class);

        $this->assertTrue(User::where('email', 'test@example.com')->sole()->isConfirmed());
    }

    public function test_the_super_admin_from_env_is_created_in_production_too(): void
    {
        $this->app->detectEnvironment(fn (): string => 'production');
        config(['auth.super_admin' => ['email' => 'boss@example.com', 'name' => 'Boss', 'password' => 'a-long-Secret-1']]);

        $this->artisan('db:seed', ['--force' => true])->assertSuccessful();

        $admin = User::sole();
        $this->assertSame('Boss', $admin->name);
        $this->assertTrue($admin->is_super_admin);
        $this->assertTrue($admin->isConfirmed());
        $this->assertTrue(Hash::check('a-long-Secret-1', $admin->password));
        $this->assertDatabaseCount('libraries', 0);
    }

    public function test_an_existing_account_becomes_super_admin_and_keeps_its_password(): void
    {
        $user = User::factory()->create(['email' => 'boss@example.com', 'password' => 'old-Password-1']);
        config(['auth.super_admin' => ['email' => 'boss@example.com', 'name' => 'Other', 'password' => 'new-Password-2']]);

        $this->seed(SuperAdminSeeder::class);

        $user->refresh();
        $this->assertTrue($user->is_super_admin);
        $this->assertNotSame('Other', $user->name);
        $this->assertTrue(Hash::check('old-Password-1', $user->password));
    }

    public function test_no_super_admin_without_an_email_or_a_password_for_a_new_account(): void
    {
        $this->seed(SuperAdminSeeder::class);

        config(['auth.super_admin' => ['email' => 'boss@example.com', 'name' => 'Boss', 'password' => '']]);
        $this->seed(SuperAdminSeeder::class);

        $this->assertDatabaseCount('users', 0);
    }
}
