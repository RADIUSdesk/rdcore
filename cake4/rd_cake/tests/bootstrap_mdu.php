<?php
declare(strict_types=1);

use Cake\Core\Configure;
use Cake\Datasource\ConnectionManager;

require dirname(__DIR__) . '/vendor/autoload.php';
require dirname(__DIR__) . '/config/bootstrap.php';

if (empty($_SERVER['HTTP_HOST']) && !Configure::read('App.fullBaseUrl')) {
    Configure::write('App.fullBaseUrl', 'https://localhost');
}

session_id('cli');

$host = env('MDU_TEST_DB_HOST', '127.0.0.1');
$port = (int)env('MDU_TEST_DB_PORT', 3306);
$db = env('MDU_TEST_DB_NAME', 'rd_test');
$user = env('MDU_TEST_DB_USER', 'rd');
$pass = env('MDU_TEST_DB_PASSWORD', 'rd');

ConnectionManager::drop('test');
ConnectionManager::setConfig('test', [
    'className' => 'Cake\Database\Connection',
    'driver' => 'Cake\Database\Driver\Mysql',
    'persistent' => false,
    'host' => $host,
    'port' => $port,
    'username' => $user,
    'password' => $pass,
    'database' => $db,
    'encoding' => 'utf8mb4',
    'timezone' => 'UTC',
    'quoteIdentifiers' => true,
    'cacheMetadata' => false,
    'log' => false,
]);

ConnectionManager::drop('default');
ConnectionManager::alias('test', 'default');
