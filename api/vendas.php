<?php
declare(strict_types=1);
require_once __DIR__ . '/_bootstrap.php';

$usuario = exigir_login();
$pdo = box_db();
$empresaId = empresa_id_autorizada($usuario, $_GET['empresa_id'] ?? null);
$method = $_SERVER['REQUEST_METHOD'];

if ($method === 'GET') {
    $limite = min(2000, max(1, (int) ($_GET['limite'] ?? 200)));
    $stmt = $pdo->prepare('SELECT v.*, u.nome AS usuario_nome FROM vendas v LEFT JOIN usuarios u ON u.id=v.usuario_id WHERE v.empresa_id=:empresa_id ORDER BY v.id DESC LIMIT ' . $limite);
    $stmt->execute(['empresa_id' => $empresaId]);
    $vendas = $stmt->fetchAll();
    $itensStmt = $pdo->prepare('SELECT vi.*, p.codigo, p.nome FROM venda_itens vi JOIN produtos p ON p.id=vi.produto_id WHERE vi.venda_id=:venda_id');
    $resultado = [];
    foreach ($vendas as $venda) {
        $itensStmt->execute(['venda_id' => $venda['id']]);
        $venda['itens'] = $itensStmt->fetchAll();
        $resultado[] = $venda;
    }
    http_response_code(200);
    echo json_encode(['ok' => true, 'vendas' => $resultado], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($method !== 'POST') json_response(['ok' => false, 'mensagem' => 'Método não permitido.'], 405);
$body = request_json();
$itens = $body['itens'] ?? [];
$desconto = max(0, min(100, (float) ($body['desconto'] ?? 0)));
$canal = texto($body['canal'] ?? 'loja', 30) ?: 'loja';
$forma = texto($body['forma_pagamento'] ?? $body['formaPagamento'] ?? '', 40);
if (!is_array($itens) || count($itens) === 0) json_response(['ok' => false, 'mensagem' => 'A venda precisa ter ao menos um item.'], 422);

try {
    $pdo->beginTransaction();
    $prodStmt = $pdo->prepare('SELECT id, codigo, nome, preco_venda, preco_custo, estoque_atual FROM produtos WHERE empresa_id=:empresa_id AND ativo=1 AND (id=:id OR codigo=:codigo) FOR UPDATE');
    $linhas = [];
    $total = 0.0;
    foreach ($itens as $item) {
        $id = (int) ($item['produto_id'] ?? $item['produtoId'] ?? 0);
        $codigo = texto($item['codigo'] ?? '', 80);
        $qtd = (float) ($item['quantidade'] ?? $item['qtd'] ?? 0);
        if ($qtd <= 0 || ($id <= 0 && $codigo === '')) json_response(['ok' => false, 'mensagem' => 'Item de venda inválido.'], 422);
        $prodStmt->execute(['empresa_id' => $empresaId, 'id' => $id, 'codigo' => $codigo]);
        $produto = $prodStmt->fetch();
        if (!$produto) json_response(['ok' => false, 'mensagem' => 'Produto não encontrado: ' . ($codigo ?: $id)], 404);
        if ((float) $produto['estoque_atual'] < $qtd) json_response(['ok' => false, 'mensagem' => 'Estoque insuficiente: ' . $produto['nome']], 422);
        $preco = (float) $produto['preco_venda'];
        $linhaTotal = $qtd * $preco;
        $linhas[] = ['produto' => $produto, 'quantidade' => $qtd, 'preco' => $preco, 'custo' => (float)$produto['preco_custo'], 'total' => $linhaTotal];
        $total += $linhaTotal;
    }
    if ($desconto > (float) ($usuario['limite_desconto'] ?? 0)) json_response(['ok' => false, 'mensagem' => 'Desconto acima do limite do usuário.'], 403);
    $totalFinal = round($total * (1 - $desconto / 100), 2);
    $pdo->prepare('INSERT INTO vendas (empresa_id, usuario_id, canal, status, total_original, desconto, total_final, forma_pagamento) VALUES (:empresa_id,:usuario_id,:canal,:status,:total_original,:desconto,:total_final,:forma)')
        ->execute(['empresa_id' => $empresaId, 'usuario_id' => $usuario['id'], 'canal' => $canal, 'status' => 'confirmada', 'total_original' => $total, 'desconto' => $desconto, 'total_final' => $totalFinal, 'forma' => $forma]);
    $vendaId = (int) $pdo->lastInsertId();
    $itemStmt = $pdo->prepare('INSERT INTO venda_itens (venda_id, produto_id, quantidade, preco_unitario, custo_unitario, total) VALUES (:venda_id,:produto_id,:quantidade,:preco,:custo,:total)');
    $estoqueStmt = $pdo->prepare('UPDATE produtos SET estoque_atual=estoque_atual-:quantidade, atualizado_em=CURRENT_TIMESTAMP WHERE id=:id AND empresa_id=:empresa_id AND estoque_atual>=:quantidade');
    $movStmt = $pdo->prepare('INSERT INTO movimentacoes_estoque (empresa_id, produto_id, usuario_id, tipo, quantidade, motivo) VALUES (:empresa_id,:produto_id,:usuario_id,:tipo,:quantidade,:motivo)');
    foreach ($linhas as $linha) {
        $produto = $linha['produto'];
        $itemStmt->execute(['venda_id' => $vendaId, 'produto_id' => $produto['id'], 'quantidade' => $linha['quantidade'], 'preco' => $linha['preco'], 'custo' => $linha['custo'], 'total' => $linha['total']]);
        $estoqueStmt->execute(['quantidade' => $linha['quantidade'], 'id' => $produto['id'], 'empresa_id' => $empresaId]);
        if ($estoqueStmt->rowCount() !== 1) json_response(['ok' => false, 'mensagem' => 'Estoque alterado durante a venda. Tente novamente.'], 409);
        $movStmt->execute(['empresa_id' => $empresaId, 'produto_id' => $produto['id'], 'usuario_id' => $usuario['id'], 'tipo' => 'saida', 'quantidade' => $linha['quantidade'], 'motivo' => 'Venda #' . $vendaId]);
    }
    $pdo->commit();
    registrar_auditoria($usuario, 'VENDA_CRIADA', 'venda', $vendaId, ['total'=>$totalFinal, 'itens'=>count($linhas)]);
    json_response(['ok' => true, 'id' => $vendaId, 'total_original' => $total, 'desconto' => $desconto, 'total_final' => $totalFinal], 201);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    throw $e;
}
