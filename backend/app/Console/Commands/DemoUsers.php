<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Creates the three fictional demo accounts with generated passwords and
 * writes the passwords to storage/app/private/demo_credentials.txt, which
 * Git ignores. Existing accounts are left alone.
 */
class DemoUsers extends Command
{
    protected $signature = 'dots:demo-users';

    protected $description = 'Create the fictional demo accounts (Week 14)';

    private const ACCOUNTS = [
        ['ana.staff', 'Ana Reyes', 'staff'],
        ['sam.supervisor', 'Sam Cruz', 'supervisor'],
        ['ebii.admin', 'Lee Santos', 'admin'],
    ];

    public function handle(): int
    {
        $file = storage_path('app/private/demo_credentials.txt');
        @mkdir(dirname($file), 0777, true);
        $lines = [];
        foreach (self::ACCOUNTS as [$username, $name, $role]) {
            if (User::where('username', $username)->exists()) {
                $this->line("{$username} already exists; left unchanged.");

                continue;
            }
            $password = Str::password(20, symbols: false);
            User::create(['username' => $username, 'display_name' => $name, 'role' => $role, 'password' => $password]);
            $lines[] = sprintf('%-14s %-11s %s', $username, $role, $password);
            $this->info("Added fictional account {$username} ({$role}).");
        }
        if ($lines !== []) {
            file_put_contents($file, implode(PHP_EOL, $lines).PHP_EOL, FILE_APPEND);
            $this->line('Passwords written to storage/app/private/demo_credentials.txt (git-ignored).');
        }

        return self::SUCCESS;
    }
}
