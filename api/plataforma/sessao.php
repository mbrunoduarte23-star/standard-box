<?php
declare(strict_types=1);

require_once __DIR__ . '/_bootstrap.php';

$op = operador_atual();
if (!$op) {
    json_response(['ok' => false, 'operador' => null], 401);
}
json_response([
    'ok' => true,
    'operador' => $op,
    'csrf_token' => box_csrf_token(),
]);
