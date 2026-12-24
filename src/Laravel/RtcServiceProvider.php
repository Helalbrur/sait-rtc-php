<?php

namespace Sait\Rtc\Laravel;

use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class RtcServiceProvider extends ServiceProvider
{
    private const CONFIG = __DIR__ . '/../../config/rtc.php';

    public function register(): void
    {
        $this->mergeConfigFrom(self::CONFIG, 'rtc');
        $this->app->singleton(RtcManager::class, fn () => new RtcManager(config('rtc')));
    }

    public function boot(): void
    {
        Route::get(config('rtc.token_path'), TokenController::class)
            ->middleware(config('rtc.middleware'))->name('rtc.token');

        // @rtc in a Blade page: the script tags. With a Content-Security-Policy: @rtc($nonce)
        Blade::directive('rtc', fn ($nonce) => "<?php echo app(\\" . RtcManager::class . "::class)->scripts(route('rtc.token', [], false), " . (trim((string) $nonce) ?: 'null') . '); ?>');

        if ($this->app->runningInConsole()) {
            $this->commands([StartCommand::class, InstallCommand::class]);
            $this->publishes([self::CONFIG => $this->app->configPath('rtc.php')], 'rtc-config');
        }
    }
}
