<?php
declare(strict_types=1);

require_once __DIR__ . '/_bootstrap.php';

$usuario = exigir_login();
$pdo = box_db();
$empresaId = empresa_id_autorizada($usuario, $_REQUEST['empresa_id'] ?? null);
$method = $_SERVER['REQUEST_METHOD'];

if ($method === 'GET') {
    $stmt = $pdo->prepare(
        "SELECT c.*,
                (SELECT COUNT(*) FROM vendas v WHERE v.cliente_id = c.id AND v.empresa_id = c.empresa_id AND v.status = 'confirmada') AS total_compras,
                (SELECT COALESCE(SUM(v.total_final), 0) FROM vendas v WHERE v.cliente_id = c.id AND v.empresa_id = c.empresa_id AND v.status = 'confirmada') AS total_gasto,
                (SELECT MAX(v.criado_em) FROM vendas v WHERE v.cliente_id = c.id AND v.empresa_id = c.empresa_id AND v.status = 'confirmada') AS ultima_compra
         FROM clientes_loja c
         WHERE c.empresa_id = :empresa_id AND c.ativo = 1
         ORDER BY c.nome"
    );
    $stmt->execute(['empresa_id' => $empresaId]);
    $clientes = array_map(static function (array $c): array {
        $c['id'] = (int) $c['id'];
        $c['empresa_id'] = (int) $c['empresa_id'];
        $c['ativo'] = (int) $c['ativo'];
        $c['total_compras'] = (int) $c['total_compras'];
        $c['total_gasto'] = round((float) $c['total_gasto'], 2);
        return $c;
    }, $stmt->fetchAll());

    json_response(['ok' => true, 'clientes' => $clientes]);
}

if ($method === 'POST') {
    $body = request_json();
    $empresaId = empresa_id_autorizada($usuario, $body['empresa_id'] ?? $_REQUEST['empresa_id'] ?? null);
    $id = (int) ($body['id'] ?? 0);
    $nome = texto($body['nome'] ?? '', 160);
    $telefone = texto($body['telefone'] ?? '', 40);
    $email = texto($body['email'] ?? '', 180);
    $documento = texto($body['documento'] ?? '', 40);
    $observacoes = texto($body['observacoes'] ?? '', 2000);

    if ($nome === '') {
        json_response(['ok' => false, 'mensagem' => 'Nome do cliente é obrigatório.'], 422);
    }
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        json_response(['ok' => false, 'mensagem' => 'E-mail do cliente inválido.'], 422);
    }

    if ($id > 0) {
        $stmt = $pdo->prepare(
            'UPDATE clientes_loja
             SET nome=:nome, telefone=:telefone, email=:email, documento=:documento, observacoes=:observacoes, atualizado_em=CURRENT_TIMESTAMP
             WHERE id=:id AND empresa_id=:empresa_id'
        );
        $stmt->execute([
            'nome' => $nome,
            'telefone' => $telefone,
            'email' => $email,
            'documento' => $documento,
            'observacoes' => $observacoes,
            'id' => $id,
            'empresa_id' => $empresaId,
        ]);
        if ($stmt->rowCount() === 0) {
            json_response(['ok' => false, 'mensagem' => 'Cliente não encontrado.'], 404);
        }
        registrar_auditoria($usuario, 'CLIENTE_LOJA_EDITADO', 'cliente_loja', $id, ['nome' => $nome]);
        json_response(['ok' => true, 'id' => $id]);
    }

    $stmt = $pdo->prepare(
        'INSERT INTO clientes_loja (empresa_id, nome, telefone, email, documento, observacoes, ativo)
         VALUES (:empresa_id,:nome,:telefone,:email,:documento,:observacoes,1)'
    );
    $stmt->execute([
        'empresa_id' => $empresaId,
        'nome' => $nome,
        'telefone' => $telefone,
        'email' => $email,
        'documento' => $documento,
        'observacoes' => $observacoes,
    ]);
    $novoId = (int) $pdo->lastInsertId();
    registrar_auditoria($usuario, 'CLIENTE_LOJA_CRIADO', 'cliente_loja', $novoId, ['nome' => $nome]);
    json_response(['ok' => true, 'id' => $novoId], 201);
}

if ($method === 'DELETE') {
    exigir_gestor();
    $id = (int) ($_GET['id'] ?? 0);
    if ($id <= 0) {
        json_response(['ok' => false, 'mensagem' => 'Cliente inválido.'], 422);
    }
    $stmt = $pdo->prepare('UPDATE clientes_loja SET ativo=0, atualizado_em=CURRENT_TIMESTAMP WHERE id=:id AND empresa_id=:empresa_id');
    $stmt->execute(['id' => $id, 'empresa_id' => $empresaId]);
    if ($stmt->rowCount() === 0) {
        json_response(['ok' => false, 'mensagem' => 'Cliente não encontrado.'], 404);
    }
    registrar_auditoria($usuario, 'CLIENTE_LOJA_DESATIVADO', 'cliente_loja', $id);
    json_response(['ok' => true]);
}

json_response(['ok' => false, 'mensagem' => 'Método não permitido.'], 405);
