<?php

use Illuminate\Foundation\Application;
use Illuminate\Http\Request;

define('LARAVEL_START', microtime(true));

// The private application is denied by both root and directory server policies.
$private = __DIR__.'/_tsl_private_app';
if (file_exists($maintenance = $private.'/storage/framework/maintenance.php')) {
    require $maintenance;
}
require $private.'/vendor/autoload.php';

/** @var Application $app */
$app = require_once $private.'/bootstrap/app.php';
$environment = dirname(__DIR__).'/.tsl-config';
if (is_file($environment.'/.env')) {
    $app->useEnvironmentPath($environment);
}
$app->usePublicPath(__DIR__);
$app->handleRequest(Request::capture());
