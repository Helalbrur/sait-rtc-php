<?php
// Runs one method of Rtc, as a website does, and shows the result
require __DIR__ . '/../vendor/autoload.php';
[, $config, $method, $arguments] = $argv;
$rtc = new Sait\Rtc\Rtc(json_decode($config, true));
echo json_encode($rtc->$method(...json_decode($arguments, true)));
