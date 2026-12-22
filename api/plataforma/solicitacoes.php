<?php
declare(strict_types=1);
require_once __DIR__ . '/_bootstrap.php';

$operador = exigir_operador();
$pdo = box_db();

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $stmt = $pdo->query(
        "SELECT id, nome, cargo, telefone, email, empresa, confirmou_gestor, status, observacoes, criado_em, atualizado_em
         FROM solicitacoes_acesso ORDER BY CASE WHEN status='pendente' THEN 0 ELSE 1 END, criado_em DESC"
    );
    json_response(['ok' => true, 'solicitacoes' => $stmt->fetchAll()]);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_response(['ok' => false, 'mensagem' => 'Método não permitido.'], 405);
}

$body = request_json();
$id = (int) ($body['id'] ?? 0);
$status = texto($body['status'] ?? '', 20);
$observacoes = texto($body['observacoes'] ?? '', 2000);
if ($id <= 0 || !in_array($status, ['pendente', 'atendida', 'arquivada'], true)) {
    json_response(['ok' => false, 'mensagem' => 'Solicitação ou status inválido.'], 422);
}

// Só sobrescreve as observações quando o campo for enviado (evita apagar anotações ao trocar o status)
if (array_key_exists('observacoes', $body)) {
    $stmt = $pdo->prepare('UPDATE solicitacoes_acesso SET status=:status, observacoes=:observacoes, atualizado_em=CURRENT_TIMESTAMP, atendida_por=:operador WHERE id=:id');
    $stmt->execute(['status' => $status, 'observacoes' => $observacoes, 'operador' => (int) $operador['id'], 'id' => $id]);
} else {
    $stmt = $pdo->prepare('UPDATE solicitacoes_acesso SET status=:status, atualizado_em=CURRENT_TIMESTAMP, atendida_por=:operador WHERE id=:id');
    $stmt->execute(['status' => $status, 'operador' => (int) $operador['id'], 'id' => $id]);
}
if ($stmt->rowCount() === 0) {
    json_response(['ok' => false, 'mensagem' => 'Solicitação não encontrada.'], 404);
}
registrar_evento_plataforma($operador, 'SOLICITACAO_ACESSO_ATUALIZADA', null, ['id' => $id, 'status' => $status]);
json_response(['ok' => true]);
