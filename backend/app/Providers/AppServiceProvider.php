<?php

namespace App\Providers;

use App\Support\ConfigCheck;
use App\Security\KeyRing;
use Illuminate\Foundation\DevCommands;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;
use RuntimeException;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        $this->checkSecurityConfiguration();

        // Week 15 (HL-11): unreadable or unsafe settings stop every artisan command too.
        $problems = ConfigCheck::problems(fn (string $key) => env($key));
        if ($problems !== []) {
            throw new RuntimeException("Week 15 configuration problems:\n  - ".implode("\n  - ", $problems)
                ."\nAllowed ranges are listed in backend/.env.example.");
        }

        // `php artisan dev` starts the API server (behind the Apache TLS front),
        // the queue worker (runs and retries summary stages) and the scheduler.
        // Week 14 uses port 8100 so it can run beside Week 13 on 8000.
        DevCommands::artisan('serve --host=127.0.0.1 --port=8100', 'server');
        DevCommands::artisan('queue:work --sleep=1', 'queue');
        DevCommands::artisan('schedule:work', 'scheduler');
    }

    /**
     * Week 14 (S-40): fail closed. A missing CA file or a missing, malformed or
     * short key stops every artisan command, including serve and queue:work,
     * with a message that never contains the key itself.
     */
    private function checkSecurityConfiguration(): void
    {
        try {
            if ((string) config('dots.receiver_url') !== '') {
                $ca = (string) config('dots.tls_ca');
                if ($ca === '' || ! is_file($ca)) {
                    throw new InvalidArgumentException('DOTS_TLS_CA must point to the development CA certificate file.');
                }
                if ((string) config('dots.delivery_key_id') === '') {
                    throw new InvalidArgumentException('DOTS_DELIVERY_KEY_ID is not set.');
                }
                KeyRing::decodeKey((string) config('dots.delivery_key_id'), config('dots.delivery_key'));
            }
            if (config('dots.receiver_enabled')) {
                KeyRing::parse(config('dots.receiver_keys'));
            }
        } catch (InvalidArgumentException $e) {
            throw new RuntimeException('Week 14 security configuration: '.$e->getMessage().' See backend/.env.example.');
        }
    }
}
