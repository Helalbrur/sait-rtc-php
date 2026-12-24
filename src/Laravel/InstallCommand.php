<?php

namespace Sait\Rtc\Laravel;

use Illuminate\Console\Command;

class InstallCommand extends Command
{
    protected $signature = 'rtc:install';
    protected $description = 'Make config/rtc.php and a secret in .env';

    public function handle(): int
    {
        $this->callSilent('vendor:publish', ['--tag' => 'rtc-config']);
        $this->line('Settings: config/rtc.php');

        $file = $this->laravel->environmentFilePath();
        $env = is_file($file) ? (string) file_get_contents($file) : '';
        if (preg_match('/^RTC_SECRET=\S+/m', $env)) {
            $this->line('.env already has RTC_SECRET. It is not changed.');
            return 0;
        }
        $secret = 'RTC_SECRET=' . bin2hex(random_bytes(32));
        $env = preg_match('/^RTC_SECRET=.*$/m', $env)
            ? preg_replace('/^RTC_SECRET=.*$/m', $secret, $env)
            : rtrim($env) . "\n\n$secret\nRTC_URL=http://localhost:6001\n";
        file_put_contents($file, $env);
        $this->line('Added RTC_SECRET to .env');
        $this->line('Now start the server: php artisan rtc:start');
        return 0;
    }
}
