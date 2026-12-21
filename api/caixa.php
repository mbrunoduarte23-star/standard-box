<?php
declare(strict_types=1);

require_once __DIR__ . '/_bootstrap.php';

$usuario = exigir_login();
$pdo = box_db();
$empresaId = empresa_id_autorizada($usuario, $_REQUEST['empresa_id'] ?? null);

function caixa_resumo(PDO $pdo, int $empresaId, array $caixa): array
{
    $caixaId = (int) $caixa['id'];
    $vendasStmt = $pdo->prepare(
        "SELECT forma_pagamento, COUNT(*) AS qtd, COALESCE(SUM(total_final), 0) AS total
         FROM vendas
         WHERE empresa_id=:empresa_id AND caixa_id=:caixa_id AND status='confirmada'
         GROUP BY forma_pagamento"
    );
    $vendasStmt->execute(['empresa_id' => $empresaId, 'caixa_id' => $caixaId]);
    $porForma = [];
    $totalVendas = 0.0;
    $vendasDinheiro = 0.0;
    $qtdVendas = 0;
    foreach ($vendasStmt->fetchAll() as $row) {
        $forma = (string) ($row['forma_pagamento'] ?: 'Outro');
        $val = (float) $row['total'];
        $qtd = (int) $row['qtd'];
        $porForma[$forma] = ['qtd' => $qtd, 'total' => round($val, 2)];
        $totalVendas += $val;
        $qtdVendas += $qtd;
        if (mb_strtolower($forma, 'UTF-8') === 'dinheiro') {
            $vendasDinheiro += $val;
        }
    }

    $movStmt = $pdo->prepare(
        'SELECT m.*, u.nome AS usuario_nome
         FROM caixa_movimentacoes m
         LEFT JOIN usuarios u ON u.id = m.usuario_id
         WHERE m.empresa_id=:empresa_id AND m.caixa_id=:caixa_id
         ORDER BY m.id DESC'
    );
    $movStmt->execute(['empresa_id' => $empresaId, 'caixa_id' => $caixaId]);
    $movs = $movStmt->fetchAll();
    $suprimentos = 0.0;
    $sangrias = 0.0;
    foreach ($movs as &$m) {
        $m['id'] = (int) $m['id'];
        $m['valor'] = (float) $m['valor'];
        if ($m['tipo'] === 'suprimento') {
            $suprimentos += $m['valor'];
        } elseif ($m['tipo'] === 'sangria') {
            $sangrias += $m['valor'];
        }
    }
    unset($m);

    $saldoInicial = (float) $caixa['saldo_inicial'];
    $saldoEsperadoDinheiro = round($saldoInicial + $vendasDinheiro + $suprimentos - $sangrias, 2);

    $caixa['id'] = $caixaId;
    $caixa['saldo_inicial'] = $saldoInicial;
    $caixa['total_vendas'] = round($totalVendas, 2);
    $caixa['qtd_vendas'] = $qtdVendas;
    $caixa['vendas_dinheiro'] = round($vendasDinheiro, 2);
    $caixa['por_forma'] = $porForma;
    $caixa['total_suprimentos'] = round($suprimentos, 2);
    $caixa['total_sangrias'] = round($sangrias, 2);
    $caixa['saldo_esperado_dinheiro'] = $saldoEsperadoDinheiro;
    $caixa['movimentacoes'] = $movs;
    return $caixa;
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $stmt = $pdo->prepare(
        "SELECT c.*, ua.nome AS usuario_abertura_nome
         FROM caixas c
         LEFT JOIN usuarios ua ON ua.id = c.usuario_abertura
         WHERE c.empresa_id=:empresa AND c.status='aberto'
         ORDER BY c.id DESC LIMIT 1"
    );
    $stmt->execute(['empresa' => $empresaId]);
    $aberto = $stmt->fetch();
    $caixaDetalhado = $aberto ? caixa_resumo($pdo, $empresaId, $aberto) : null;

    $histStmt = $pdo->prepare(
        "SELECT c.*, ua.nome AS usuario_abertura_nome, uf.nome AS usuario_fechamento_nome
         FROM caixas c
         LEFT JOIN usuarios ua ON ua.id = c.usuario_abertura
         LEFT JOIN usuarios uf ON uf.id = c.usuario_fechamento
         WHERE c.empresa_id=:empresa AND c.status='fechado'
         ORDER BY c.id DESC LIMIT 20"
    );
    $histStmt->execute(['empresa' => $empresaId]);
    $historico = array_map(static function (array $row): array {
        $row['id'] = (int) $row['id'];
        $row['saldo_inicial'] = (float) $row['saldo_inicial'];
        $row['total_vendas'] = (float) $row['total_vendas'];
        $row['saldo_esperado'] = $row['saldo_esperado'] !== null ? (float) $row['saldo_esperado'] : null;
        $row['valor_fechamento'] = $row['valor_fechamento'] !== null ? (float) $row['valor_fechamento'] : null;
        $row['diferenca_fechamento'] = $row['diferenca_fechamento'] !== null ? (float) $row['diferenca_fechamento'] : null;
        return $row;
    }, $histStmt->fetchAll());

    json_response([
        'ok' => true,
        'caixa' => $caixaDetalhado,
        'historico' => $historico,
        'exigir_caixa_aberto' => (int) ($usuario['exigir_caixa_aberto'] ?? 0),
    ]);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_response(['ok' => false, 'mensagem' => 'Método não permitido.'], 405);
}

exigir_gestor();
$body = request_json();
$empresaId = empresa_id_autorizada($usuario, $body['empresa_id'] ?? $_REQUEST['empresa_id'] ?? null);
$acao = texto($body['acao'] ?? '', 30);

if ($acao === 'configurar') {
    $exigir = !empty($body['exigir_caixa_aberto']) ? 1 : 0;
    $pdo->prepare('UPDATE empresas SET exigir_caixa_aberto=:exigir WHERE id=:empresa')
        ->execute(['exigir' => $exigir, 'empresa' => $empresaId]);
    $_SESSION['box_usuario']['exigir_caixa_aberto'] = $exigir;
    registrar_auditoria($usuario, 'CAIXA_CONFIGURADO', 'empresa', $empresaId, ['exigir_caixa_aberto' => $exigir]);
    json_response(['ok' => true, 'exigir_caixa_aberto' => $exigir]);
}

if ($acao === 'abrir') {
    $check = $pdo->prepare("SELECT id FROM caixas WHERE empresa_id=:empresa AND status='aberto' LIMIT 1");
    $check->execute(['empresa' => $empresaId]);
    if ($check->fetch()) {
        json_response(['ok' => false, 'mensagem' => 'Já existe um caixa aberto.'], 409);
    }
    $saldo = max(0.0, (float) ($body['saldo_inicial'] ?? 0));
    $pdo->prepare('INSERT INTO caixas (empresa_id, usuario_abertura, saldo_inicial) VALUES (:empresa,:usuario,:saldo)')
        ->execute(['empresa' => $empresaId, 'usuario' => $usuario['id'], 'saldo' => $saldo]);
    $id = (int) $pdo->lastInsertId();
    registrar_auditoria($usuario, 'CAIXA_ABERTO', 'caixa', $id, ['saldo_inicial' => $saldo]);
    json_response(['ok' => true, 'id' => $id], 201);
}

if ($acao === 'sangria' || $acao === 'suprimento') {
    $valor = round((float) ($body['valor'] ?? 0), 2);
    $motivo = texto($body['motivo'] ?? '', 255);
    if ($valor <= 0 || $motivo === '') {
        json_response(['ok' => false, 'mensagem' => 'Informe valor positivo e motivo da movimentação.'], 422);
    }
    $cxStmt = $pdo->prepare("SELECT * FROM caixas WHERE empresa_id=:empresa AND status='aberto' ORDER BY id DESC LIMIT 1");
    $cxStmt->execute(['empresa' => $empresaId]);
    $cx = $cxStmt->fetch();
    if (!$cx) {
        json_response(['ok' => false, 'mensagem' => 'Abra o caixa antes de registrar sangria ou suprimento.'], 409);
    }
    $pdo->prepare('INSERT INTO caixa_movimentacoes (empresa_id, caixa_id, usuario_id, tipo, valor, motivo) VALUES (:empresa,:caixa,:usuario,:tipo,:valor,:motivo)')
        ->execute([
            'empresa' => $empresaId,
            'caixa' => (int) $cx['id'],
            'usuario' => $usuario['id'],
            'tipo' => $acao,
            'valor' => $valor,
            'motivo' => $motivo,
        ]);
    $movId = (int) $pdo->lastInsertId();
    registrar_auditoria($usuario, strtoupper('CAIXA_' . $acao), 'caixa', (int) $cx['id'], ['valor' => $valor, 'motivo' => $motivo]);
    json_response(['ok' => true, 'id' => $movId], 201);
}

if ($acao === 'fechar') {
    $id = (int) ($body['id'] ?? 0);
    $valor = max(0.0, round((float) ($body['valor_fechamento'] ?? 0), 2));
    $obs = texto($body['observacoes'] ?? '', 1000);

    $cxStmt = $pdo->prepare("SELECT * FROM caixas WHERE id=:id AND empresa_id=:empresa AND status='aberto' LIMIT 1");
    $cxStmt->execute(['id' => $id, 'empresa' => $empresaId]);
    $cx = $cxStmt->fetch();
    if (!$cx) {
        json_response(['ok' => false, 'mensagem' => 'Caixa aberto não encontrado.'], 404);
    }
    $resumo = caixa_resumo($pdo, $empresaId, $cx);
    $esperado = (float) $resumo['saldo_esperado_dinheiro'];
    $diferenca = round($valor - $esperado, 2);

    $stmt = $pdo->prepare(
        "UPDATE caixas
         SET status='fechado', usuario_fechamento=:usuario, total_vendas=:total_vendas,
             saldo_esperado=:esperado, valor_fechamento=:valor, diferenca_fechamento=:diferenca,
             observacoes=:obs, fechado_em=CURRENT_TIMESTAMP
         WHERE id=:id AND empresa_id=:empresa AND status='aberto'"
    );
    $stmt->execute([
        'usuario' => $usuario['id'],
        'total_vendas' => (float) $resumo['total_vendas'],
        'esperado' => $esperado,
        'valor' => $valor,
        'diferenca' => $diferenca,
        'obs' => $obs,
        'id' => $id,
        'empresa' => $empresaId,
    ]);
    if ($stmt->rowCount() !== 1) {
        json_response(['ok' => false, 'mensagem' => 'Caixa aberto não encontrado.'], 404);
    }
    registrar_auditoria($usuario, 'CAIXA_FECHADO', 'caixa', $id, [
        'valor_fechamento' => $valor,
        'saldo_esperado' => $esperado,
        'diferenca' => $diferenca,
        'total_vendas' => (float) $resumo['total_vendas'],
    ]);
    json_response([
        'ok' => true,
        'resumo' => [
            'saldo_inicial' => (float) $resumo['saldo_inicial'],
            'total_vendas' => (float) $resumo['total_vendas'],
            'vendas_dinheiro' => (float) $resumo['vendas_dinheiro'],
            'total_suprimentos' => (float) $resumo['total_suprimentos'],
            'total_sangrias' => (float) $resumo['total_sangrias'],
            'saldo_esperado' => $esperado,
            'valor_fechamento' => $valor,
            'diferenca_fechamento' => $diferenca,
        ],
    ]);
}

json_response(['ok' => false, 'mensagem' => 'Ação de caixa inválida.'], 422);
