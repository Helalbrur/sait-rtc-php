<?php
require __DIR__ . '/../vendor/autoload.php';
session_start();
$name = $_SESSION['name'] ?? null;
(new Sait\Rtc\Rtc(require __DIR__ . '/rtc.php'))->sendToken($name, (string) $name);
