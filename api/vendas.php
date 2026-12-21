<?php
declare(strict_types=1);

require_once __DIR__ . '/_bootstrap.php';

$usuario = exigir_login();
$pdo = box_db();
$empresaId = empresa_id_autorizada($usuario, $_GET['empresa_id'] ?? null);
$method = $_SERVER['REQUEST_METHOD'];

if ($method === 'GET') {
    $limite = min(2000, max(1, (int) ($_GET['limite'] ?? 200)));
    $stmt = $pdo->prepare(
        'SELECT v.*, u.nome AS usuario_nome, c.nome AS cliente_nome, c.telefone AS cliente_telefone
         FROM vendas v
         LEFT JOIN usuarios u ON u.id = v.usuario_id
         LEFT JOIN clientes_loja c ON c.id = v.cliente_id
         WHERE v.empresa_id = :empresa_id
         ORDER BY v.id DESC LIMIT ' . $limite
    );
    $stmt->execute(['empresa_id' => $empresaId]);
    $vendas = $stmt->fetchAll();

    // Carrega itens de todas as vendas em lote (elimina N+1)
    $itensPorVenda = [];
    if ($vendas) {
        $ids = array_map(static fn (array $v): int => (int) $v['id'], $vendas);
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $itensStmt = $pdo->prepare(
            "SELECT vi.*, p.codigo, p.nome, p.unidade
             FROM venda_itens vi
             JOIN produtos p ON p.id = vi.produto_id
             WHERE vi.venda_id IN ({$placeholders})
             ORDER BY vi.id ASC"
        );
        $itensStmt->execute($ids);
        foreach ($itensStmt->fetchAll() as $it) {
            $vid = (int) $it['venda_id'];
            $itensPorVenda[$vid][] = [
                'id' => (int) $it['id'],
                'venda_id' => $vid,
                'produto_id' => (int) $it['produto_id'],
                'codigo' => $it['codigo'],
                'nome' => $it['nome'],
                'unidade' => $it['unidade'] ?? 'un',
                'quantidade' => (float) $it['quantidade'],
                'preco_unitario' => (float) $it['preco_unitario'],
                'custo_unitario' => (float) ($it['custo_unitario'] ?? 0),
                'total' => (float) $it['total'],
            ];
        }
    }

    $resultado = [];
    foreach ($vendas as $venda) {
        $vid = (int) $venda['id'];
        $venda['id'] = $vid;
        $venda['empresa_id'] = (int) $venda['empresa_id'];
        $venda['usuario_id'] = $venda['usuario_id'] !== null ? (int) $venda['usuario_id'] : null;
        $venda['caixa_id'] = $venda['caixa_id'] !== null ? (int) $venda['caixa_id'] : null;
        $venda['cliente_id'] = $venda['cliente_id'] !== null ? (int) $venda['cliente_id'] : null;
        $venda['total_original'] = (float) $venda['total_original'];
        $venda['desconto'] = (float) $venda['desconto'];
        $venda['total_final'] = (float) $venda['total_final'];
        $venda['itens'] = $itensPorVenda[$vid] ?? [];
        $resultado[] = $venda;
    }

    json_response(['ok' => true, 'vendas' => $resultado]);
}

if ($method !== 'POST') {
    json_response(['ok' => false, 'mensagem' => 'Método não permitido.'], 405);
}

$body = request_json();
$empresaId = empresa_id_autorizada($usuario, $body['empresa_id'] ?? $_GET['empresa_id'] ?? null);
$acao = texto($body['acao'] ?? '', 30);

// Cancelamento / Estorno auditado de venda (apenas gestor)
if ($acao === 'estornar' || $acao === 'cancelar') {
    exigir_gestor();
    $vendaId = (int) ($body['id'] ?? $body['venda_id'] ?? 0);
    $motivo = texto($body['motivo'] ?? '', 300);
    if ($vendaId <= 0 || $motivo === '') {
        json_response(['ok' => false, 'mensagem' => 'Informe a venda e o motivo do estorno.'], 422);
    }

    try {
        $pdo->beginTransaction();
        $vStmt = $pdo->prepare('SELECT id, status, total_final, caixa_id FROM vendas WHERE id=:id AND empresa_id=:empresa_id' . box_for_update());
        $vStmt->execute(['id' => $vendaId, 'empresa_id' => $empresaId]);
        $venda = $vStmt->fetch();
        if (!$venda) {
            $pdo->rollBack();
            json_response(['ok' => false, 'mensagem' => 'Venda não encontrada.'], 404);
        }
        if (($venda['status'] ?? '') === 'cancelada') {
            $pdo->rollBack();
            json_response(['ok' => false, 'mensagem' => 'Esta venda já foi estornada.'], 409);
        }

        $itensStmt = $pdo->prepare('SELECT produto_id, quantidade FROM venda_itens WHERE venda_id=:venda_id');
        $itensStmt->execute(['venda_id' => $vendaId]);
        $itens = $itensStmt->fetchAll();

        $repStmt = $pdo->prepare('UPDATE produtos SET estoque_atual = estoque_atual + :qtd, atualizado_em = CURRENT_TIMESTAMP WHERE id=:pid AND empresa_id=:empresa_id');
        $movStmt = $pdo->prepare('INSERT INTO movimentacoes_estoque (empresa_id, produto_id, usuario_id, tipo, quantidade, motivo) VALUES (:empresa_id,:produto_id,:usuario_id,:tipo,:quantidade,:motivo)');
        foreach ($itens as $it) {
            $qtd = (float) $it['quantidade'];
            $pid = (int) $it['produto_id'];
            $repStmt->execute(['qtd' => $qtd, 'pid' => $pid, 'empresa_id' => $empresaId]);
            $movStmt->execute([
                'empresa_id' => $empresaId,
                'produto_id' => $pid,
                'usuario_id' => $usuario['id'],
                'tipo' => 'entrada',
                'quantidade' => $qtd,
                'motivo' => "Estorno Venda #{$vendaId}: {$motivo}",
            ]);
        }

        $pdo->prepare(
            "UPDATE vendas SET status='cancelada', cancelada_em=CURRENT_TIMESTAMP, cancelada_por=:usuario, motivo_cancelamento=:motivo
             WHERE id=:id AND empresa_id=:empresa_id"
        )->execute([
            'usuario' => $usuario['id'],
            'motivo' => $motivo,
            'id' => $vendaId,
            'empresa_id' => $empresaId,
        ]);

        if (!empty($venda['caixa_id'])) {
            $pdo->prepare('UPDATE caixas SET total_vendas = CASE WHEN total_vendas - :valor < 0 THEN 0 ELSE total_vendas - :valor2 END WHERE id=:cid AND empresa_id=:empresa_id')
                ->execute([
                    'valor' => (float) $venda['total_final'],
                    'valor2' => (float) $venda['total_final'],
                    'cid' => (int) $venda['caixa_id'],
                    'empresa_id' => $empresaId,
                ]);
        }

        $pdo->commit();
        registrar_auditoria($usuario, 'VENDA_ESTORNADA', 'venda', $vendaId, ['motivo' => $motivo, 'valor' => (float) $venda['total_final']]);
        json_response(['ok' => true, 'id' => $vendaId, 'status' => 'cancelada']);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

$itens = $body['itens'] ?? [];
$desconto = max(0.0, min(100.0, (float) ($body['desconto'] ?? 0)));
$canal = texto($body['canal'] ?? 'loja', 30) ?: 'loja';
$forma = texto($body['forma_pagamento'] ?? $body['formaPagamento'] ?? '', 40);
$clienteId = isset($body['cliente_id']) && (int) $body['cliente_id'] > 0 ? (int) $body['cliente_id'] : null;
$reservaId = isset($body['reserva_id']) && (int) $body['reserva_id'] > 0 ? (int) $body['reserva_id'] : null;
$conversaId = isset($body['conversa_id']) && (int) $body['conversa_id'] > 0 ? (int) $body['conversa_id'] : null;

if (!is_array($itens) || count($itens) === 0) {
    json_response(['ok' => false, 'mensagem' => 'A venda precisa ter ao menos um item.'], 422);
}
if ($desconto > (float) ($usuario['limite_desconto'] ?? 0)) {
    json_response(['ok' => false, 'mensagem' => 'Desconto acima do limite do usuário.'], 403);
}

try {
    $pdo->beginTransaction();

    // Verifica caixa aberto e política da empresa
    $caixaStmt = $pdo->prepare("SELECT id FROM caixas WHERE empresa_id=:empresa_id AND status='aberto' ORDER BY id DESC LIMIT 1");
    $caixaStmt->execute(['empresa_id' => $empresaId]);
    $caixaAberto = $caixaStmt->fetch();
    $caixaId = $caixaAberto ? (int) $caixaAberto['id'] : null;
    if (!$caixaId && (int) ($usuario['exigir_caixa_aberto'] ?? 0) === 1) {
        $pdo->rollBack();
        json_response(['ok' => false, 'mensagem' => 'Abra o caixa antes de registrar vendas.'], 409);
    }

    if ($clienteId !== null) {
        $cliStmt = $pdo->prepare('SELECT id FROM clientes_loja WHERE id=:id AND empresa_id=:empresa_id AND ativo=1 LIMIT 1');
        $cliStmt->execute(['id' => $clienteId, 'empresa_id' => $empresaId]);
        if (!$cliStmt->fetch()) {
            $pdo->rollBack();
            json_response(['ok' => false, 'mensagem' => 'Cliente selecionado não encontrado.'], 404);
        }
    }

    // Resolve e agrega itens duplicados do mesmo produto antes da baixa
    $agregados = [];
    $prodById = $pdo->prepare('SELECT id, codigo, nome, preco_venda, preco_custo, estoque_atual FROM produtos WHERE empresa_id=:empresa_id AND ativo=1 AND id=:id' . box_for_update());
    $prodByCode = $pdo->prepare('SELECT id, codigo, nome, preco_venda, preco_custo, estoque_atual FROM produtos WHERE empresa_id=:empresa_id AND ativo=1 AND codigo=:codigo' . box_for_update());

    foreach ($itens as $item) {
        if (!is_array($item)) {
            $pdo->rollBack();
            json_response(['ok' => false, 'mensagem' => 'Item de venda inválido.'], 422);
        }
        $id = (int) ($item['produto_id'] ?? $item['produtoId'] ?? 0);
        $codigo = texto($item['codigo'] ?? '', 80);
        $qtd = (float) ($item['quantidade'] ?? $item['qtd'] ?? 0);
        if ($qtd <= 0 || ($id <= 0 && $codigo === '')) {
            $pdo->rollBack();
            json_response(['ok' => false, 'mensagem' => 'Item de venda inválido.'], 422);
        }
        if ($id > 0) {
            $prodById->execute(['empresa_id' => $empresaId, 'id' => $id]);
            $produto = $prodById->fetch();
        } else {
            $prodByCode->execute(['empresa_id' => $empresaId, 'codigo' => $codigo]);
            $produto = $prodByCode->fetch();
        }
        if (!$produto) {
            $pdo->rollBack();
            json_response(['ok' => false, 'mensagem' => 'Produto não encontrado: ' . ($codigo ?: $id)], 404);
        }
        $pid = (int) $produto['id'];
        if (!isset($agregados[$pid])) {
            $agregados[$pid] = ['produto' => $produto, 'quantidade' => 0.0];
        }
        $agregados[$pid]['quantidade'] += $qtd;
    }

    $linhas = [];
    $total = 0.0;
    foreach ($agregados as $entry) {
        $produto = $entry['produto'];
        $qtd = (float) $entry['quantidade'];
        if ((float) $produto['estoque_atual'] < $qtd) {
            $pdo->rollBack();
            json_response(['ok' => false, 'mensagem' => 'Estoque insuficiente: ' . $produto['nome']], 422);
        }
        $preco = (float) $produto['preco_venda'];
        $linhaTotal = round($qtd * $preco, 2);
        $linhas[] = [
            'produto' => $produto,
            'quantidade' => $qtd,
            'preco' => $preco,
            'custo' => (float) $produto['preco_custo'],
            'total' => $linhaTotal,
        ];
        $total += $linhaTotal;
    }

    $total = round($total, 2);
    $totalFinal = round($total * (1 - $desconto / 100), 2);
    $pdo->prepare(
        'INSERT INTO vendas (empresa_id, usuario_id, caixa_id, cliente_id, canal, status, total_original, desconto, total_final, forma_pagamento)
         VALUES (:empresa_id,:usuario_id,:caixa_id,:cliente_id,:canal,:status,:total_original,:desconto,:total_final,:forma)'
    )->execute([
        'empresa_id' => $empresaId,
        'usuario_id' => $usuario['id'],
        'caixa_id' => $caixaId,
        'cliente_id' => $clienteId,
        'canal' => $canal,
        'status' => 'confirmada',
        'total_original' => $total,
        'desconto' => $desconto,
        'total_final' => $totalFinal,
        'forma' => $forma,
    ]);
    $vendaId = (int) $pdo->lastInsertId();

    $itemStmt = $pdo->prepare('INSERT INTO venda_itens (venda_id, produto_id, quantidade, preco_unitario, custo_unitario, total) VALUES (:venda_id,:produto_id,:quantidade,:preco,:custo,:total)');
    $estoqueStmt = $pdo->prepare('UPDATE produtos SET estoque_atual = estoque_atual - :qtd_sub, atualizado_em = CURRENT_TIMESTAMP WHERE id=:id AND empresa_id=:empresa_id AND estoque_atual >= :qtd_min');
    $movStmt = $pdo->prepare('INSERT INTO movimentacoes_estoque (empresa_id, produto_id, usuario_id, tipo, quantidade, motivo) VALUES (:empresa_id,:produto_id,:usuario_id,:tipo,:quantidade,:motivo)');

    foreach ($linhas as $linha) {
        $produto = $linha['produto'];
        $itemStmt->execute([
            'venda_id' => $vendaId,
            'produto_id' => $produto['id'],
            'quantidade' => $linha['quantidade'],
            'preco' => $linha['preco'],
            'custo' => $linha['custo'],
            'total' => $linha['total'],
        ]);
        $estoqueStmt->execute([
            'qtd_sub' => $linha['quantidade'],
            'qtd_min' => $linha['quantidade'],
            'id' => $produto['id'],
            'empresa_id' => $empresaId,
        ]);
        if ($estoqueStmt->rowCount() !== 1) {
            $pdo->rollBack();
            json_response(['ok' => false, 'mensagem' => 'Estoque alterado durante a venda. Tente novamente.'], 409);
        }
        $movStmt->execute([
            'empresa_id' => $empresaId,
            'produto_id' => $produto['id'],
            'usuario_id' => $usuario['id'],
            'tipo' => 'saida',
            'quantidade' => $linha['quantidade'],
            'motivo' => 'Venda #' . $vendaId,
        ]);
    }

    if ($caixaId !== null) {
        $pdo->prepare('UPDATE caixas SET total_vendas = total_vendas + :valor WHERE id=:cid AND empresa_id=:empresa_id')
            ->execute(['valor' => $totalFinal, 'cid' => $caixaId, 'empresa_id' => $empresaId]);
    }

    if ($reservaId !== null) {
        $pdo->prepare("UPDATE reservas_estoque SET status='convertida' WHERE id=:rid AND empresa_id=:empresa_id AND status='ativa'")
            ->execute(['rid' => $reservaId, 'empresa_id' => $empresaId]);
    }
    if ($conversaId !== null) {
        $pdo->prepare("UPDATE whatsapp_conversas SET status='encerrado', atualizado_em=CURRENT_TIMESTAMP WHERE id=:cid AND empresa_id=:empresa_id")
            ->execute(['cid' => $conversaId, 'empresa_id' => $empresaId]);
    }

    $pdo->commit();
    registrar_auditoria($usuario, 'VENDA_CRIADA', 'venda', $vendaId, [
        'total' => $totalFinal,
        'itens' => count($linhas),
        'caixa_id' => $caixaId,
        'cliente_id' => $clienteId,
        'canal' => $canal,
    ]);
    json_response([
        'ok' => true,
        'id' => $vendaId,
        'caixa_id' => $caixaId,
        'cliente_id' => $clienteId,
        'total_original' => $total,
        'desconto' => $desconto,
        'total_final' => $totalFinal,
    ], 201);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    throw $e;
}
