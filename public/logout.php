<?php

declare(strict_types=1);

use ValkeySimply\Session;

$config = require dirname(__DIR__).'/bootstrap.php';

valkey_simply_headers();

$session = Session::forRequest($config);

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && $session->grant() !== null && $session->verifyCsrf($_POST['csrf'] ?? null)) {
    $session->signOut();
}

header('Location: ./');
