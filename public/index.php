<?php

use Illuminate\Foundation\Application;
use Illuminate\Http\Request;

define('LARAVEL_START', microtime(true));

// Live 2026-12-12: a customer's video or file reaches us as base64 inside JSON; with the pool's 128M it
// died ("Allowed memory size", 3000+ a day, the worker retrying the same message). Only the WhatsApp
// worker's own endpoints get the room, before the body is read.
if (str_starts_with((string) ($_SERVER['REQUEST_URI'] ?? ''), '/api/whatsapp/')) {
    ini_set('memory_limit', '768M');
}

// Determine if the application is in maintenance mode...
if (file_exists($maintenance = __DIR__.'/../storage/framework/maintenance.php')) {
    require $maintenance;
}

// Register the Composer autoloader...
require __DIR__.'/../vendor/autoload.php';

// Bootstrap Laravel and handle the request...
/** @var Application $app */
$app = require_once __DIR__.'/../bootstrap/app.php';

$app->handleRequest(Request::capture());
