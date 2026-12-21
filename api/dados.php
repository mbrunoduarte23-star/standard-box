<?php
declare(strict_types=1);
require_once __DIR__ . '/_bootstrap.php';

$usuario = exigir_login();
$empresaId = empresa_id_autorizada($usuario, $_GET['empresa_id'] ?? null);

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    json_response([
        'ok' => false,
        'mensagem' => 'A gravação de dados gerais foi desativada. Use os endpoints específicos de produtos, estoque e vendas.'
    ], 405);
}

$pdo = box_db();
$stmt = $pdo->prepare('SELECT id, codigo, nome, marca, categoria, preco_custo, preco_venda, estoque_atual, estoque_minimo, unidade, descricao, beneficios, observacoes, ativo FROM produtos WHERE empresa_id = :empresa_id AND ativo=1 ORDER BY nome');
$stmt->execute(['empresa_id' => $empresaId]);

json_response([
    'ok' => true,
    'produtos' => $stmt->fetchAll(),
    'vendas' => [],
    'logs' => [],
]);
