<?php
declare(strict_types=1);
require_once __DIR__ . '/_bootstrap.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    json_response(['ok' => false, 'mensagem' => 'Método não permitido.'], 405);
}

$stmt = box_db()->query('SELECT id, nome FROM empresas WHERE ativo = 1 ORDER BY nome');
$empresas = array_map(static fn(array $e): array => [
    'id' => (int) $e['id'],
    'nome' => $e['nome'],
], $stmt->fetchAll());

json_response($empresas);
