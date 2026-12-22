<?php
declare(strict_types=1);

require_once __DIR__ . '/_bootstrap.php';

$usuario = usuario_atual();
if (!$usuario) {
    json_response(['ok' => false, 'usuario' => null], 401);
}

json_response([
    'ok' => true,
    'usuario' => $usuario,
    'csrf_token' => box_csrf_token(),
]);
