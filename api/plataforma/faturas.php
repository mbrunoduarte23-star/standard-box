<?php
declare(strict_types=1);

require_once __DIR__ . '/_bootstrap.php';

$op = exigir_operador();
$pdo = box_db();
$hoje = date('Y-m-d');

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $empresaId = (int) ($_GET['empresa_id'] ?? 0);
    $sql = 'SELECT f.*, e.nome AS empresa_nome, e.plano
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
    $diaVenc = max(1, min(28, (int) ($body['dia_vencimento'] ?? 10)));
    $vencimento = sprintf('%s-%02d', $competencia, $diaVenc);

    $clientes = $pdo->query('SELECT id, nome, valor_mensal FROM empresas WHERE ativo=1 AND valor_mensal > 0')->fetchAll();
    $chk = $pdo->prepare('SELECT id FROM plataforma_faturas WHERE empresa_id=:empresa_id AND competencia=:comp LIMIT 1');
    $ins = $pdo->prepare("INSERT INTO plataforma_faturas (empresa_id, competencia, valor, vencimento, status) VALUES (:empresa_id,:comp,:valor,:venc,'pendente')");
    $criadas = 0;
    foreach ($clientes as $c) {
        $chk->execute(['empresa_id' => (int) $c['id'], 'comp' => $competencia]);
        if ($chk->fetch()) {
            continue;
        }
        $ins->execute([
            'empresa_id' => (int) $c['id'],
            'comp' => $competencia,
            'valor' => round((float) $c['valor_mensal'], 2),
            'venc' => $vencimento,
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
    $stmt = $pdo->prepare('UPDATE plataforma_faturas SET status=:status, pago_em=:pago_em WHERE id=:id');
    $stmt->execute(['status' => $status, 'pago_em' => $pagoEm, 'id' => $id]);
    if ($stmt->rowCount() === 0) {
        json_response(['ok' => false, 'mensagem' => 'Fatura não encontrada.'], 404);
    }
    registrar_evento_plataforma($op, 'FATURA_STATUS_ATUALIZADO', null, ['fatura_id' => $id, 'status' => $status]);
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
