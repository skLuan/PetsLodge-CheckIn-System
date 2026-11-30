<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;

/**
 * Create a staff login.
 *
 * Public self-registration was removed (Breeze created every account as
 * ADMIN), so this is how the front desk gets an account. The password is
 * asked interactively and never taken as an option, so it doesn't end up in
 * shell history or the hosting panel's command log.
 *
 * Usage:
 *   php artisan staff:create desk@example.com --name="Front Desk" --phone=5551234567
 *   php artisan staff:create owner@example.com --name="Owner" --phone=5550000000 --role=SUPER_ADMIN
 */
class CreateStaffUser extends Command
{
    protected $signature = 'staff:create
        {email : Login email}
        {--name= : Display name}
        {--phone= : Phone number (required and unique in the users table)}
        {--role=PET_STAFF : PET_STAFF or SUPER_ADMIN}';

    protected $description = 'Create a pet-staff login (public registration is disabled).';

    public function handle(): int
    {
        $role = strtoupper((string) $this->option('role'));

        if (! in_array($role, User::PET_STAFF_ROLES, true)) {
            $this->error('Role must be one of: '.implode(', ', User::PET_STAFF_ROLES).'.');

            return self::FAILURE;
        }

        $data = [
            'email' => (string) $this->argument('email'),
            'name' => (string) ($this->option('name') ?? ''),
            'phone' => (string) ($this->option('phone') ?? ''),
        ];

        $validator = Validator::make($data, [
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'name' => ['required', 'string', 'max:255'],
            'phone' => ['required', 'string', 'max:255', 'unique:users,phone'],
        ]);

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $message) {
                $this->error($message);
            }

            return self::FAILURE;
        }

        $password = (string) $this->secret('Password (min 8 characters)');

        if (mb_strlen($password) < 8) {
            $this->error('The password must be at least 8 characters.');

            return self::FAILURE;
        }

        if ($password !== (string) $this->secret('Repeat the password')) {
            $this->error('The passwords do not match.');

            return self::FAILURE;
        }

        $user = new User([
            'name' => $data['name'],
            'email' => $data['email'],
            'phone' => $data['phone'],
            // NOT NULL in the schema; staff have no postal address on file.
            'address' => '',
            'password' => Hash::make($password),
            'role' => $role,
        ]);
        // Not fillable; set so `verified` routes accept the account.
        $user->email_verified_at = now();
        $user->save();

        $this->info("Created {$role} user #{$user->id} <{$user->email}>.");

        return self::SUCCESS;
    }
}
