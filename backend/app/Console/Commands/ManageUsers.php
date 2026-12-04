<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;

/**
 * Week 14 administrator tool for sign-in accounts. Changes take effect at
 * once (accounts live in MySQL). The password is typed without echo, or read
 * from the environment variable named by --password-env for scripted setup.
 * It is never a command-line argument, which would leave it in the shell
 * history and the process list.
 */
class ManageUsers extends Command
{
    protected $signature = 'dots:user
        {action : add | set-password | rename | disable | enable | list}
        {username? : the account}
        {extra? : new username (rename)}
        {--name= : display name (add)}
        {--role= : staff | supervisor | admin (add)}
        {--password-env= : read the password from this environment variable}';

    protected $description = 'Manage sign-in accounts (Week 14)';

    public function handle(): int
    {
        $action = (string) $this->argument('action');
        if ($action === 'list') {
            $this->table(['Username', 'Role', 'Display name', 'Disabled'], User::orderBy('username')->get()
                ->map(fn (User $u) => [$u->username, $u->role, $u->display_name, $u->isDisabled() ? 'yes' : ''])->all());

            return self::SUCCESS;
        }

        $username = strtolower(trim((string) $this->argument('username')));
        if ($action !== 'add') {
            $user = User::where('username', $username)->first();
            if (! $user) {
                return $this->fail('No such username.');
            }
        }

        switch ($action) {
            case 'add':
                $role = (string) $this->option('role');
                $name = trim((string) $this->option('name'));
                if (! $this->validUsername($username)) {
                    return $this->fail('Username: 2-40 lower-case letters, digits, dots, dashes.');
                }
                if (! in_array($role, User::ROLES, true)) {
                    return $this->fail('Role must be one of '.implode(', ', User::ROLES).'.');
                }
                if ($name === '' || mb_strlen($name) > 60) {
                    return $this->fail('Give a display name of at most 60 characters with --name.');
                }
                if (User::where('username', $username)->exists()) {
                    return $this->fail('That username already exists.');
                }
                User::create(['username' => $username, 'display_name' => $name, 'role' => $role, 'password' => $this->readPassword()]);
                $this->info("Added {$username} ({$role}).");
                break;
            case 'set-password':
                $user->update(['password' => $this->readPassword()]);
                $user->tokens()->delete();
                $this->info("Password changed for {$user->username}; their sessions were ended.");
                break;
            case 'rename':
                $to = strtolower(trim((string) $this->argument('extra')));
                if (! $this->validUsername($to)) {
                    return $this->fail('Username: 2-40 lower-case letters, digits, dots, dashes.');
                }
                if (User::where('username', $to)->exists()) {
                    return $this->fail('That username already exists.');
                }
                $user->update(['username' => $to]);
                $this->info("Renamed {$username} to {$to}.");
                break;
            case 'disable':
                $user->update(['disabled_at' => now()]);
                $user->tokens()->delete();
                $this->info("{$user->username} is now disabled; their sessions were ended.");
                break;
            case 'enable':
                $user->update(['disabled_at' => null]);
                $this->info("{$user->username} is now enabled.");
                break;
            default:
                return $this->fail('Unknown action.');
        }

        return self::SUCCESS;
    }

    private function validUsername(string $u): bool
    {
        return (bool) preg_match('/^[a-z0-9][a-z0-9._-]{1,39}$/', $u);
    }

    private function readPassword(): string
    {
        $var = $this->option('password-env');
        $password = $var ? (string) getenv((string) $var) : (string) $this->secret('Password (12-128 characters)');
        $len = mb_strlen($password);
        if ($len < 12 || $len > 128) {
            $this->fail('Password must be 12 to 128 characters.');
        }

        return $password;
    }
}
