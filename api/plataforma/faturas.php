<?php
declare(strict_types=1);

require_once __DIR__ . '/_bootstrap.php';

$op = exigir_operador();
$pdo = box_db();
$hoje = date('Y-m-d');

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $empresaId = (int) ($_GET['empresa_id'] ?? 0);
    $sql = 'SELECT f.*, e.nome AS empresa_nome, e.slug AS empresa_slug, e.plano, e.telefone_contato AS empresa_telefone, e.email_contato AS empresa_email
            FROM plataforma_faturas f
            JOIN empresas e ON e.id = f.empresa_id';
    $params = [];
    if ($empresaId > 0) {
        $sql .= ' WHERE f.empresa_id = :empresa_id';
        $params['empresa_id'] = $empresaId;
    }
    $sql .= ' ORDER BY f.vencimento DESC, f.id DESC LIMIT 300';
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $faturas = array_map(static function (array $f) use ($hoje): array {
        $status = (string) $f['status'];
        if ($status === 'pendente' && !empty($f['vencimento']) && (string) $f['vencimento'] < $hoje) {
            $status = 'atrasado';
        }
        $f['id'] = (int) $f['id'];
        $f['empresa_id'] = (int) $f['empresa_id'];
        $f['valor'] = round((float) $f['valor'], 2);
        $f['status_efetivo'] = $status;
        return $f;
    }, $stmt->fetchAll());

    json_response(['ok' => true, 'faturas' => $faturas]);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_response(['ok' => false, 'mensagem' => 'Método não permitido.'], 405);
}

$body = request_json();
$acao = texto($body['acao'] ?? 'criar', 30);

if ($acao === 'gerar_mes') {
    $competencia = texto($body['competencia'] ?? date('Y-m'), 7);
    if (!preg_match('/^\d{4}-\d{2}$/', $competencia)) {
        json_response(['ok' => false, 'mensagem' => 'Competência inválida. Use AAAA-MM.'], 422);
    }
    // Sem dia informado, usa o dia de vencimento configurado em cada cliente
    $diaFixo = isset($body['dia_vencimento']) && (int) $body['dia_vencimento'] > 0 ? max(1, min(28, (int) $body['dia_vencimento'])) : 0;

    $clientes = $pdo->query('SELECT id, nome, valor_mensal, dia_vencimento FROM empresas WHERE ativo=1 AND valor_mensal > 0')->fetchAll();
    $chk = $pdo->prepare('SELECT id FROM plataforma_faturas WHERE empresa_id=:empresa_id AND competencia=:comp LIMIT 1');
    $ins = $pdo->prepare("INSERT INTO plataforma_faturas (empresa_id, competencia, valor, vencimento, status) VALUES (:empresa_id,:comp,:valor,:venc,'pendente')");
    $criadas = 0;
    foreach ($clientes as $c) {
        $chk->execute(['empresa_id' => (int) $c['id'], 'comp' => $competencia]);
        if ($chk->fetch()) {
            continue;
        }
        $dia = $diaFixo ?: max(1, min(28, (int) ($c['dia_vencimento'] ?? 10) ?: 10));
        $ins->execute([
            'empresa_id' => (int) $c['id'],
            'comp' => $competencia,
            'valor' => round((float) $c['valor_mensal'], 2),
            'venc' => sprintf('%s-%02d', $competencia, $dia),
        ]);
        $criadas++;
    }
    registrar_evento_plataforma($op, 'FATURAS_MES_GERADAS', null, ['competencia' => $competencia, 'criadas' => $criadas]);
    json_response(['ok' => true, 'criadas' => $criadas]);
}

if ($acao === 'status') {
    $id = (int) ($body['id'] ?? 0);
    $status = texto($body['status'] ?? '', 20);
    if ($id <= 0 || !in_array($status, ['pendente', 'pago', 'atrasado', 'cancelado'], true)) {
        json_response(['ok' => false, 'mensagem' => 'Fatura ou status inválido.'], 422);
    }
    $pagoEm = $status === 'pago' ? date('Y-m-d H:i:s') : null;
    $forma = $status === 'pago' ? (texto($body['forma_pagamento'] ?? '', 40) ?: null) : null;
    $empStmt = $pdo->prepare('SELECT empresa_id FROM plataforma_faturas WHERE id=:id');
    $empStmt->execute(['id' => $id]);
    $empresaFatura = $empStmt->fetchColumn();
    if ($empresaFatura === false) {
        json_response(['ok' => false, 'mensagem' => 'Fatura não encontrada.'], 404);
    }
    $stmt = $pdo->prepare('UPDATE plataforma_faturas SET status=:status, pago_em=:pago_em, forma_pagamento=:forma WHERE id=:id');
    $stmt->execute(['status' => $status, 'pago_em' => $pagoEm, 'forma' => $forma, 'id' => $id]);
    registrar_evento_plataforma($op, 'FATURA_STATUS_ATUALIZADO', (int) $empresaFatura, ['fatura_id' => $id, 'status' => $status, 'forma_pagamento' => $forma]);
    json_response(['ok' => true]);
}

if ($acao === 'editar') {
    $id = (int) ($body['id'] ?? 0);
    $valor = round((float) ($body['valor'] ?? 0), 2);
    $vencimento = box_parse_date($body['vencimento'] ?? '');
    $competencia = texto($body['competencia'] ?? '', 20);
    if ($id <= 0 || $valor <= 0 || $vencimento === null || $competencia === '') {
        json_response(['ok' => false, 'mensagem' => 'Informe competência, valor positivo e vencimento válido.'], 422);
    }
    $stmt = $pdo->prepare('UPDATE plataforma_faturas SET valor=:v, vencimento=:venc, competencia=:c, observacoes=:o WHERE id=:id');
    $stmt->execute(['v' => $valor, 'venc' => $vencimento, 'c' => $competencia, 'o' => texto($body['observacoes'] ?? '', 1000), 'id' => $id]);
    if ($stmt->rowCount() === 0) {
        $chk = $pdo->prepare('SELECT id FROM plataforma_faturas WHERE id=:id');
        $chk->execute(['id' => $id]);
        if (!$chk->fetch()) {
            json_response(['ok' => false, 'mensagem' => 'Fatura não encontrada.'], 404);
        }
    }
    registrar_evento_plataforma($op, 'FATURA_EDITADA', null, ['fatura_id' => $id, 'valor' => $valor, 'vencimento' => $vencimento]);
    json_response(['ok' => true]);
}

if ($acao === 'excluir') {
    $id = (int) ($body['id'] ?? 0);
    $chk = $pdo->prepare('SELECT empresa_id, status FROM plataforma_faturas WHERE id=:id');
    $chk->execute(['id' => $id]);
    $fat = $chk->fetch();
    if (!$fat) {
        json_response(['ok' => false, 'mensagem' => 'Fatura não encontrada.'], 404);
    }
    if ($fat['status'] === 'pago') {
        json_response(['ok' => false, 'mensagem' => 'Faturas pagas não podem ser excluídas. Estorne o pagamento (volte para pendente) antes.'], 409);
    }
    $pdo->prepare('DELETE FROM plataforma_faturas WHERE id=:id')->execute(['id' => $id]);
    registrar_evento_plataforma($op, 'FATURA_EXCLUIDA', (int) $fat['empresa_id'], ['fatura_id' => $id]);
    json_response(['ok' => true]);
}

// Criar fatura avulsa
$empresaId = (int) ($body['empresa_id'] ?? 0);
$competencia = texto($body['competencia'] ?? date('Y-m'), 20);
$valor = max(0.0, round((float) ($body['valor'] ?? 0), 2));
$vencimento = box_parse_date($body['vencimento'] ?? '');
$observacoes = texto($body['observacoes'] ?? '', 1000);
if ($empresaId <= 0 || $competencia === '' || $valor <= 0 || $vencimento === null) {
    json_response(['ok' => false, 'mensagem' => 'Informe empresa, competência, valor positivo e vencimento válido.'], 422);
}
$stmt = $pdo->prepare("INSERT INTO plataforma_faturas (empresa_id, competencia, valor, vencimento, status, observacoes) VALUES (:empresa_id,:comp,:valor,:venc,'pendente',:obs)");
$stmt->execute([
    'empresa_id' => $empresaId,
    'comp' => $competencia,
    'valor' => $valor,
    'venc' => $vencimento,
    'obs' => $observacoes,
]);
$id = (int) $pdo->lastInsertId();
registrar_evento_plataforma($op, 'FATURA_CRIADA', $empresaId, ['fatura_id' => $id, 'valor' => $valor, 'competencia' => $competencia]);
json_response(['ok' => true, 'id' => $id], 201);
