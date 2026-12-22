<?php
declare(strict_types=1);

require_once __DIR__ . '/../_bootstrap.php';
require_once __DIR__ . '/../../includes/assistente_service.php';

$usuario = exigir_login();
$pdo = box_db();
$empresaId = empresa_id_autorizada($usuario, $_REQUEST['empresa_id'] ?? null);
$method = $_SERVER['REQUEST_METHOD'];

if (box_empresa_config($empresaId)['recurso_whatsapp'] !== 1) {
    if ($method === 'GET') {
        json_response(['ok' => true, 'recurso_desativado' => true, 'conversas' => [], 'reservas' => [], 'canal' => null]);
    }
    box_exigir_recurso($empresaId, 'whatsapp');
}

if ($method === 'GET') {
    assistente_expirar_reservas($pdo, $empresaId);

    $convStmt = $pdo->prepare(
        "SELECT c.*, u.nome AS atribuido_nome
         FROM whatsapp_conversas c
         LEFT JOIN usuarios u ON u.id = c.atribuido_usuario_id
         WHERE c.empresa_id = :empresa_id
         ORDER BY CASE WHEN c.status='aguardando_humano' THEN 0 WHEN c.status='em_atendimento' THEN 1 WHEN c.status='bot' THEN 2 ELSE 3 END, c.atualizado_em DESC
         LIMIT 100"
    );
    $convStmt->execute(['empresa_id' => $empresaId]);
    $conversas = array_map(static function (array $c): array {
        $c['id'] = (int) $c['id'];
        $c['empresa_id'] = (int) $c['empresa_id'];
        $c['contexto'] = json_decode((string) ($c['contexto'] ?? '{}'), true) ?: [];
        return $c;
    }, $convStmt->fetchAll());

    $resStmt = $pdo->prepare(
        "SELECT r.*, p.codigo AS produto_codigo, p.nome AS produto_nome, p.preco_venda, p.unidade
         FROM reservas_estoque r
         JOIN produtos p ON p.id = r.produto_id
         WHERE r.empresa_id = :empresa_id AND r.status = 'ativa'
         ORDER BY r.expira_em ASC"
    );
    $resStmt->execute(['empresa_id' => $empresaId]);
    $reservas = array_map(static function (array $r): array {
        $r['id'] = (int) $r['id'];
        $r['produto_id'] = (int) $r['produto_id'];
        $r['conversa_id'] = $r['conversa_id'] !== null ? (int) $r['conversa_id'] : null;
        $r['quantidade'] = (float) $r['quantidade'];
        $r['preco_venda'] = (float) $r['preco_venda'];
        return $r;
    }, $resStmt->fetchAll());

    $canal = null;
    if (($usuario['perfil'] ?? '') === 'gestor') {
        $cStmt = $pdo->prepare('SELECT id, empresa_id, ativo, phone_number_id, waba_id, verify_token, mensagem_boas_vindas, horario_atendimento, numero_transbordo, reserva_ttl_minutos, CASE WHEN access_token IS NOT NULL AND access_token <> \'\' THEN 1 ELSE 0 END AS tem_access_token, CASE WHEN app_secret IS NOT NULL AND app_secret <> \'\' THEN 1 ELSE 0 END AS tem_app_secret FROM whatsapp_canais WHERE empresa_id=:empresa_id LIMIT 1');
        $cStmt->execute(['empresa_id' => $empresaId]);
        $canal = $cStmt->fetch() ?: null;
    }

    json_response([
        'ok' => true,
        'conversas' => $conversas,
        'reservas' => $reservas,
        'canal' => $canal,
    ]);
}

if ($method !== 'POST') {
    json_response(['ok' => false, 'mensagem' => 'Método não permitido.'], 405);
}

$body = request_json();
$empresaId = empresa_id_autorizada($usuario, $body['empresa_id'] ?? $_REQUEST['empresa_id'] ?? null);
$acao = texto($body['acao'] ?? '', 30);

if ($acao === 'assumir' || $acao === 'devolver_bot' || $acao === 'encerrar') {
    $id = (int) ($body['id'] ?? 0);
    if ($id <= 0) {
        json_response(['ok' => false, 'mensagem' => 'Atendimento inválido.'], 422);
    }
    $novoStatus = $acao === 'assumir' ? 'em_atendimento' : ($acao === 'devolver_bot' ? 'bot' : 'encerrado');
    $atribuido = $acao === 'assumir' ? (int) $usuario['id'] : null;
    $stmt = $pdo->prepare('UPDATE whatsapp_conversas SET status=:status, atribuido_usuario_id=:uid, atualizado_em=CURRENT_TIMESTAMP WHERE id=:id AND empresa_id=:empresa_id');
    $stmt->execute(['status' => $novoStatus, 'uid' => $atribuido, 'id' => $id, 'empresa_id' => $empresaId]);
    if ($stmt->rowCount() === 0) {
        json_response(['ok' => false, 'mensagem' => 'Atendimento não encontrado.'], 404);
    }
    registrar_auditoria($usuario, 'WHATSAPP_' . strtoupper($acao), 'whatsapp_conversa', $id);
    json_response(['ok' => true, 'status' => $novoStatus]);
}

if ($acao === 'cancelar_reserva') {
    $id = (int) ($body['id'] ?? 0);
    $stmt = $pdo->prepare("UPDATE reservas_estoque SET status='cancelada' WHERE id=:id AND empresa_id=:empresa_id AND status='ativa'");
    $stmt->execute(['id' => $id, 'empresa_id' => $empresaId]);
    if ($stmt->rowCount() === 0) {
        json_response(['ok' => false, 'mensagem' => 'Reserva ativa não encontrada.'], 404);
    }
    registrar_auditoria($usuario, 'RESERVA_CANCELADA', 'reserva_estoque', $id);
    json_response(['ok' => true]);
}

// Simulador interno para testar o atendente virtual, memória e reservas direto dentro do BOX
if ($acao === 'simular') {
    $mensagem = texto($body['mensagem'] ?? '', 500);
    $telefone = texto($body['telefone'] ?? '5500999990000', 40) ?: '5500999990000';
    $nomeContato = texto($body['nome_contato'] ?? 'Cliente Simulador', 120) ?: 'Cliente Simulador';
    if ($mensagem === '') {
        json_response(['ok' => false, 'mensagem' => 'Digite uma mensagem para testar o assistente.'], 422);
    }

    $canalStmt = $pdo->prepare('SELECT * FROM whatsapp_canais WHERE empresa_id=:empresa_id LIMIT 1');
    $canalStmt->execute(['empresa_id' => $empresaId]);
    $canal = $canalStmt->fetch() ?: ['reserva_ttl_minutos' => 20, 'mensagem_boas_vindas' => ''];

    $convStmt = $pdo->prepare('SELECT * FROM whatsapp_conversas WHERE empresa_id=:empresa_id AND telefone=:telefone LIMIT 1');
    $convStmt->execute(['empresa_id' => $empresaId, 'telefone' => $telefone]);
    $conv = $convStmt->fetch();
    if (!$conv) {
        $pdo->prepare("INSERT INTO whatsapp_conversas (empresa_id, telefone, nome_contato, status, contexto, ultima_mensagem) VALUES (:empresa_id,:telefone,:nome,'bot','{}',:msg)")
            ->execute(['empresa_id' => $empresaId, 'telefone' => $telefone, 'nome' => $nomeContato, 'msg' => $mensagem]);
        $conversaId = (int) $pdo->lastInsertId();
        $contexto = [];
    } else {
        $conversaId = (int) $conv['id'];
        $contexto = json_decode((string) ($conv['contexto'] ?? '{}'), true);
        if (!is_array($contexto)) {
            $contexto = [];
        }
    }

    $resultado = assistente_processar_mensagem($pdo, $empresaId, $mensagem, $contexto, $canal, $conversaId, $telefone);
    $novoStatus = !empty($resultado['transferir_humano']) ? 'aguardando_humano' : 'bot';
    $pdo->prepare(
        'UPDATE whatsapp_conversas SET nome_contato=:nome, status=:status, contexto=:contexto, ultima_mensagem=:msg, ultima_resposta=:resp, atualizado_em=CURRENT_TIMESTAMP WHERE id=:id'
    )->execute([
        'nome' => $nomeContato,
        'status' => $novoStatus,
        'contexto' => json_encode($resultado['contexto'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        'msg' => $mensagem,
        'resp' => (string) ($resultado['resposta'] ?? ''),
        'id' => $conversaId,
    ]);
    $resultado['conversa_id'] = $conversaId;
    json_response($resultado);
}

if ($acao === 'configurar_canal') {
    exigir_gestor();
    $ativo = !empty($body['ativo']) ? 1 : 0;
    $phoneNumberId = texto($body['phone_number_id'] ?? '', 120);
    $wabaId = texto($body['waba_id'] ?? '', 120);
    $accessToken = trim((string) ($body['access_token'] ?? ''));
    $verifyToken = texto($body['verify_token'] ?? '', 120);
    $appSecret = trim((string) ($body['app_secret'] ?? ''));
    $boasVindas = texto($body['mensagem_boas_vindas'] ?? '', 1000);
    $horario = texto($body['horario_atendimento'] ?? '', 200);
    $transbordo = texto($body['numero_transbordo'] ?? '', 40);
    $ttl = max(5, min(240, (int) ($body['reserva_ttl_minutos'] ?? 20)));

    $chk = $pdo->prepare('SELECT id, access_token, app_secret FROM whatsapp_canais WHERE empresa_id=:empresa_id LIMIT 1');
    $chk->execute(['empresa_id' => $empresaId]);
    $existente = $chk->fetch();

    $tokenFinal = $accessToken !== '' ? $accessToken : (string) ($existente['access_token'] ?? '');
    $secretFinal = $appSecret !== '' ? $appSecret : (string) ($existente['app_secret'] ?? '');

    if ($existente) {
        $pdo->prepare(
            'UPDATE whatsapp_canais
             SET ativo=:ativo, phone_number_id=:pid, waba_id=:waba, access_token=:token, verify_token=:verify,
                 app_secret=:secret, mensagem_boas_vindas=:boas, horario_atendimento=:horario,
                 numero_transbordo=:transbordo, reserva_ttl_minutos=:ttl, atualizado_em=CURRENT_TIMESTAMP
             WHERE empresa_id=:empresa_id'
        )->execute([
            'ativo' => $ativo,
            'pid' => $phoneNumberId,
            'waba' => $wabaId,
            'token' => $tokenFinal,
            'verify' => $verifyToken,
            'secret' => $secretFinal,
            'boas' => $boasVindas,
            'horario' => $horario,
            'transbordo' => $transbordo,
            'ttl' => $ttl,
            'empresa_id' => $empresaId,
        ]);
    } else {
        $pdo->prepare(
            'INSERT INTO whatsapp_canais (empresa_id, ativo, phone_number_id, waba_id, access_token, verify_token, app_secret, mensagem_boas_vindas, horario_atendimento, numero_transbordo, reserva_ttl_minutos)
             VALUES (:empresa_id,:ativo,:pid,:waba,:token,:verify,:secret,:boas,:horario,:transbordo,:ttl)'
        )->execute([
            'empresa_id' => $empresaId,
            'ativo' => $ativo,
            'pid' => $phoneNumberId,
            'waba' => $wabaId,
            'token' => $tokenFinal,
            'verify' => $verifyToken,
            'secret' => $secretFinal,
            'boas' => $boasVindas,
            'horario' => $horario,
            'transbordo' => $transbordo,
            'ttl' => $ttl,
        ]);
    }

    registrar_auditoria($usuario, 'WHATSAPP_CANAL_CONFIGURADO', 'whatsapp_canal', $empresaId, ['ativo' => $ativo, 'phone_number_id' => $phoneNumberId]);
    json_response(['ok' => true, 'mensagem' => 'Configuração do canal WhatsApp salva com sucesso.']);
}

json_response(['ok' => false, 'mensagem' => 'Ação inválida.'], 422);
