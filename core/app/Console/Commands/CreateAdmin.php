<?php

namespace App\Console\Commands;

use App\Admin;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Creates the built-in administrator (an admin with no role, which has every permission).
 *
 *   php artisan scheduled:create-admin owner owner@example.com
 *   printf '%s' "$PASSWORD" | php artisan scheduled:create-admin owner owner@example.com --password-stdin
 *
 * Without --password-stdin a random password is generated and shown once. Central sign-in signs in
 * customers and staff on the web guard only, so the first admin always comes from this command.
 */
class CreateAdmin extends Command
{
    protected $signature = 'scheduled:create-admin {username} {email} {--password-stdin : Read the password from standard input}';

    protected $description = 'Create the built-in Scheduled administrator';

    public function handle(): int
    {
        $username = trim((string) $this->argument('username'));
        $email = strtolower(trim((string) $this->argument('email')));
        if (! preg_match('/^[A-Za-z0-9_.-]{3,64}$/D', $username)) {
            $this->error('The username must be 3 to 64 letters, digits, dots, dashes or underscores.');
            return 2;
        }
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $this->error('The email address is not valid.');
            return 2;
        }
        if (Admin::where('username', $username)->orWhere('email', $email)->exists()) {
            $this->error('An admin with that username or email already exists. Nothing was changed.');
            return 1;
        }

        $generated = ! $this->option('password-stdin');
        $password = $generated ? Str::random(24) : rtrim((string) stream_get_contents(STDIN), "\r\n");
        if (strlen($password) < 12) {
            $this->error('The password must be at least 12 characters.');
            return 2;
        }

        Admin::create([
            'role_id' => null,
            'username' => $username,
            'email' => $email,
            'first_name' => $username,
            'last_name' => '',
            'password' => Hash::make($password),
            'status' => 1,
        ]);

        $this->info("Created the built-in administrator {$username}. Sign in at /admin.");
        if ($generated) {
            $this->line('Password (shown once, store it now): '.$password);
        }
        return 0;
    }
}
