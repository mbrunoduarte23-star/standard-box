<?php
declare(strict_types=1);
require_once __DIR__ . '/_bootstrap.php';
unset($_SESSION['box_plataforma']);
json_response(['ok'=>true]);
