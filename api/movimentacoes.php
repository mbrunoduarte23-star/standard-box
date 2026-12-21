<?php
declare(strict_types=1);

require_once __DIR__ . '/_bootstrap.php';

$usuario = exigir_login();
$pdo = box_db();
$empresaId = empresa_id_autorizada($usuario, $_GET['empresa_id'] ?? null);
$method = $_SERVER['REQUEST_METHOD'];

if ($method === 'GET') {
    $produtoId = (int) ($_GET['produto_id'] ?? 0);
    $limite = min(1000, max(1, (int) ($_GET['limite'] ?? 200)));
    $sql = 'SELECT m.*, p.codigo, p.nome AS produto_nome, p.unidade, u.nome AS usuario_nome
            FROM movimentacoes_estoque m
            JOIN produtos p ON p.id = m.produto_id
            LEFT JOIN usuarios u ON u.id = m.usuario_id
            WHERE m.empresa_id = :empresa_id';
    $params = ['empresa_id' => $empresaId];
    if ($produtoId > 0) {
        $sql .= ' AND m.produto_id = :produto_id';
        $params['produto_id'] = $produtoId;
    }
    $sql .= ' ORDER BY m.id DESC LIMIT ' . $limite;
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    json_response(['ok' => true, 'movimentacoes' => $stmt->fetchAll()]);
}

if ($method !== 'POST') {
    json_response(['ok' => false, 'mensagem' => 'Método não permitido.'], 405);
}

// Somente gestores podem realizar entradas, saídas ou ajustes manuais de estoque.
exigir_gestor();
$body = request_json();
$empresaId = empresa_id_autorizada($usuario, $body['empresa_id'] ?? $_GET['empresa_id'] ?? null);
$produtoId = (int) ($body['produto_id'] ?? 0);
$tipo = strtolower(texto($body['tipo'] ?? '', 20));
$quantidade = (float) ($body['quantidade'] ?? 0);
$motivo = texto($body['motivo'] ?? '', 255);

$qtdValida = $tipo === 'ajuste' ? ($quantidade >= 0) : ($quantidade > 0);
if ($produtoId <= 0 || !in_array($tipo, ['entrada', 'saida', 'ajuste'], true) || !$qtdValida) {
    json_response(['ok' => false, 'mensagem' => 'Produto, tipo e quantidade válidos são obrigatórios.'], 422);
}

try {
    $pdo->beginTransaction();
    $stmt = $pdo->prepare('SELECT id, estoque_atual FROM produtos WHERE id=:id AND empresa_id=:empresa_id AND ativo=1' . box_for_update());
    $stmt->execute(['id' => $produtoId, 'empresa_id' => $empresaId]);
    $produto = $stmt->fetch();
    if (!$produto) {
        $pdo->rollBack();
        json_response(['ok' => false, 'mensagem' => 'Produto não encontrado.'], 404);
    }
    $atual = (float) $produto['estoque_atual'];
    $novo = $tipo === 'entrada' ? $atual + $quantidade : ($tipo === 'saida' ? $atual - $quantidade : $quantidade);
    if ($novo < 0) {
        $pdo->rollBack();
        json_response(['ok' => false, 'mensagem' => 'Estoque insuficiente.'], 422);
    }
    $pdo->prepare('UPDATE produtos SET estoque_atual=:estoque, atualizado_em=CURRENT_TIMESTAMP WHERE id=:id AND empresa_id=:empresa_id')
        ->execute(['estoque' => $novo, 'id' => $produtoId, 'empresa_id' => $empresaId]);
    $pdo->prepare('INSERT INTO movimentacoes_estoque (empresa_id, produto_id, usuario_id, tipo, quantidade, motivo) VALUES (:empresa_id,:produto_id,:usuario_id,:tipo,:quantidade,:motivo)')
        ->execute([
            'empresa_id' => $empresaId,
            'produto_id' => $produtoId,
            'usuario_id' => $usuario['id'],
            'tipo' => $tipo,
            'quantidade' => $quantidade,
            'motivo' => $motivo,
        ]);
    $id = (int) $pdo->lastInsertId();
    $pdo->commit();
    registrar_auditoria($usuario, 'ESTOQUE_MOVIMENTADO', 'produto', $produtoId, ['tipo' => $tipo, 'quantidade' => $quantidade, 'anterior' => $atual, 'novo' => $novo, 'motivo' => $motivo]);
    json_response(['ok' => true, 'id' => $id, 'produto_id' => $produtoId, 'estoque_anterior' => $atual, 'estoque_atual' => $novo], 201);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    throw $e;
}
