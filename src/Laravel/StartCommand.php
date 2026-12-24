<?php

namespace Sait\Rtc\Laravel;

use Illuminate\Console\Command;
use Sait\Rtc\Config;
use Sait\Rtc\Server\Server;

class StartCommand extends Command
{
    protected $signature = 'rtc:start {--host= : Where to listen} {--port= : The port}';
    protected $description = 'Start the realtime server for calls and chat';

    public function handle(): int
    {
        $config = Config::read(array_filter(['host' => $this->option('host'), 'port' => $this->option('port')]) + config('rtc'));
        $this->line("The realtime server listens on {$config['host']}:{$config['port']}. Press Ctrl+C to stop.");
        (new Server($config, function (string $text) {
            $this->error($text);
        }))->run();
        return 0;
    }
}
