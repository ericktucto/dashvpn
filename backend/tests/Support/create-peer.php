<?php

// Da de alta un peer en otro proceso: php create-peer.php DATOS BASE NOMBRE

require dirname(__DIR__) . '/bootstrap.php';

use App\Tests\Support\FakeServerManage;
use App\Tests\Support\TestApp;

[, $dataDir, $database, $name] = $argv;

$app = new TestApp($dataDir, $database, new FakeServerManage());
[$status, $response] = $app->request('POST', '/peers', ['name' => $name, 'allowedIps' => []]);

echo $status === 200 ? $response['data']['address'] : "error {$status}";
