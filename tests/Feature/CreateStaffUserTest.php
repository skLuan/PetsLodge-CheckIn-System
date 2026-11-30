<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * `php artisan staff:create` — the only way to make a staff login now that
 * public registration is closed. The password is asked interactively so it
 * never lands in shell history or the hosting panel's command log.
 */
class CreateStaffUserTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_creates_a_pet_staff_user_that_can_log_in(): void
    {
        $this->artisan('staff:create', ['email' => 'staff@example.com', '--name' => 'Front Desk', '--phone' => '5551234567'])
            ->expectsQuestion('Password (min 8 characters)', 'correct-horse')
            ->expectsQuestion('Repeat the password', 'correct-horse')
            ->assertSuccessful();

        $user = User::where('email', 'staff@example.com')->firstOrFail();

        $this->assertSame('PET_STAFF', $user->role);
        $this->assertTrue($user->isPetStaff());
        $this->assertSame('Front Desk', $user->name);
        $this->assertSame('5551234567', $user->phone);
        $this->assertTrue(Hash::check('correct-horse', $user->password));
        $this->assertNotNull($user->email_verified_at);

        $this->post('/login', ['email' => 'staff@example.com', 'password' => 'correct-horse']);
        $this->assertAuthenticatedAs($user);
    }

    public function test_it_can_create_a_super_admin(): void
    {
        $this->artisan('staff:create', ['email' => 'boss@example.com', '--name' => 'Boss', '--phone' => '5550000000', '--role' => 'SUPER_ADMIN'])
            ->expectsQuestion('Password (min 8 characters)', 'correct-horse')
            ->expectsQuestion('Repeat the password', 'correct-horse')
            ->assertSuccessful();

        $this->assertSame('SUPER_ADMIN', User::where('email', 'boss@example.com')->value('role'));
    }

    public function test_it_rejects_a_role_that_is_not_staff(): void
    {
        $this->artisan('staff:create', ['email' => 'x@example.com', '--name' => 'X', '--phone' => '5550000001', '--role' => 'ADMIN'])
            ->assertFailed();

        $this->assertSame(0, User::count());
    }

    public function test_it_rejects_mismatched_or_short_passwords(): void
    {
        $this->artisan('staff:create', ['email' => 'x@example.com', '--name' => 'X', '--phone' => '5550000001'])
            ->expectsQuestion('Password (min 8 characters)', 'short')
            ->assertFailed();

        $this->artisan('staff:create', ['email' => 'x@example.com', '--name' => 'X', '--phone' => '5550000001'])
            ->expectsQuestion('Password (min 8 characters)', 'correct-horse')
            ->expectsQuestion('Repeat the password', 'different-horse')
            ->assertFailed();

        $this->assertSame(0, User::count());
    }

    public function test_it_refuses_an_email_or_phone_that_already_exists(): void
    {
        User::factory()->create(['email' => 'taken@example.com', 'phone' => '5559999999']);

        $this->artisan('staff:create', ['email' => 'taken@example.com', '--name' => 'X', '--phone' => '5550000002'])
            ->assertFailed();

        $this->artisan('staff:create', ['email' => 'new@example.com', '--name' => 'X', '--phone' => '5559999999'])
            ->assertFailed();

        $this->assertSame(1, User::count());
    }
}
