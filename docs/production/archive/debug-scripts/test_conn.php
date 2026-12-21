<?php
require_once 'vendor/autoload.php';

$app = new Illuminate\Foundation\Application('');
$config = $app->make('config');
$db = $config->get('database.connections.pgsql');

echo 'Host: ' . $db['host'] . PHP_EOL;
echo 'Port: ' . $db['port'] . PHP_EOL;
echo 'Database: ' . $db['database'] . PHP_EOL;
echo 'Username: ' . $db['username'] . PHP_EOL;
echo 'SSL Mode: ' . ($db['sslmode'] ?? 'not set') . PHP_EOL;