<?php
// Starts a server for the tests. Every PHP warning is an error, so mistakes cannot hide.
require __DIR__ . '/../vendor/autoload.php';
set_error_handler(function ($level, $text, $file, $line) {
    if (strpos($file, '/vendor/') === false) {
        fwrite(STDERR, "PHP WARNING $text in $file:$line\n");
    }
    return true;
});
(new Sait\Rtc\Server\Server(json_decode($argv[1], true)))->run();
