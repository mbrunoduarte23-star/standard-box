<?php
declare(strict_types=1);

require_once __DIR__ . '/_bootstrap.php';

$usuarioAtual = exigir_gestor();
$pdo = box_db();
$empresaId = empresa_id_autorizada($usuarioAtual, $_REQUEST['empresa_id'] ?? null);
$method = $_SERVER['REQUEST_METHOD'];

function usuario_publico(array $u): array
{
    return [
        'id' => (int) $u['id'],
        'empresa_id' => (int) $u['empresa_id'],
        'nome' => $u['nome'],
        'login' => $u['login'],
        'perfil' => $u['perfil'],
        'limite_desconto' => (float) $u['limite_desconto'],
        'ativo' => (int) $u['ativo'],
        'criado_em' => $u['criado_em'] ?? null,
    ];
}

if ($method === 'GET') {
    $stmt = $pdo->prepare('SELECT id, empresa_id, nome, login, perfil, limite_desconto, ativo, criado_em FROM usuarios WHERE empresa_id=:empresa_id ORDER BY nome');
    $stmt->execute(['empresa_id' => $empresaId]);
    json_response(['ok' => true, 'usuarios' => array_map('usuario_publico', $stmt->fetchAll())]);
}

if ($method !== 'POST') {
    json_response(['ok' => false, 'mensagem' => 'Método não permitido.'], 405);
}

$body = request_json();
$empresaId = empresa_id_autorizada($usuarioAtual, $body['empresa_id'] ?? $_REQUEST['empresa_id'] ?? null);
$acao = texto($body['acao'] ?? '', 20);
$id = (int) ($body['id'] ?? 0);

if ($acao === 'toggle') {
    if ($id <= 0 || $id === (int) $usuarioAtual['id']) {
        json_response(['ok' => false, 'mensagem' => 'Não é possível alterar o próprio usuário por esta ação.'], 422);
    }
    $stmt = $pdo->prepare('SELECT ativo, login FROM usuarios WHERE id=:id AND empresa_id=:empresa_id');
    $stmt->execute(['id' => $id, 'empresa_id' => $empresaId]);
    $alvo = $stmt->fetch();
    if (!$alvo) {
        json_response(['ok' => false, 'mensagem' => 'Usuário não encontrado.'], 404);
    }
    $novoStatus = ((int) $alvo['ativo']) ? 0 : 1;
    if ($novoStatus === 1) {
        box_verificar_limite($empresaId, 'usuarios');
    }
    $pdo->prepare('UPDATE usuarios SET ativo=:ativo, sessao_versao = sessao_versao + 1 WHERE id=:id AND empresa_id=:empresa_id')
        ->execute(['ativo' => $novoStatus, 'id' => $id, 'empresa_id' => $empresaId]);
    registrar_auditoria($usuarioAtual, 'USUARIO_STATUS_ALTERADO', 'usuario', $id, ['login' => $alvo['login'], 'ativo' => $novoStatus]);
    json_response(['ok' => true, 'ativo' => $novoStatus]);
}

$nome = texto($body['nome'] ?? '', 160);
$login = texto($body['login'] ?? '', 120);
$perfil = texto($body['perfil'] ?? 'funcionario', 20);
$limite = max(0.0, min(100.0, (float) ($body['limite_desconto'] ?? 0)));
$senha = (string) ($body['senha'] ?? '');
if ($nome === '' || $login === '' || !in_array($perfil, ['gestor', 'funcionario'], true)) {
    json_response(['ok' => false, 'mensagem' => 'Nome, login e perfil válidos são obrigatórios.'], 422);
}
if (($id <= 0 || $senha !== '') && !senha_forte($senha)) {
    json_response(['ok' => false, 'mensagem' => 'A senha deve ter pelo menos 10 caracteres, uma letra maiúscula, uma minúscula e um número.'], 422);
}

$criando = $id <= 0;
try {
    if (!$criando) {
        $sql = 'UPDATE usuarios SET nome=:nome, login=:login, perfil=:perfil, limite_desconto=:limite';
        $params = ['nome' => $nome, 'login' => $login, 'perfil' => $perfil, 'limite' => $limite, 'id' => $id, 'empresa_id' => $empresaId];
        if ($senha !== '') {
            $sql .= ', senha_hash=:senha_hash, sessao_versao = sessao_versao + 1';
            $params['senha_hash'] = password_hash($senha, PASSWORD_DEFAULT);
        }
        $sql .= ' WHERE id=:id AND empresa_id=:empresa_id';
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        if ($stmt->rowCount() === 0) {
            $check = $pdo->prepare('SELECT id FROM usuarios WHERE id=:id AND empresa_id=:empresa_id');
            $check->execute(['id' => $id, 'empresa_id' => $empresaId]);
            if (!$check->fetch()) {
                json_response(['ok' => false, 'mensagem' => 'Usuário não encontrado.'], 404);
            }
        }
        // Mantém a própria sessão válida se o gestor trocou a própria senha
        if ($senha !== '' && $id === (int) $usuarioAtual['id']) {
            $_SESSION['box_usuario']['sessao_versao'] = (int) ($usuarioAtual['sessao_versao'] ?? 1) + 1;
        }
        registrar_auditoria($usuarioAtual, 'USUARIO_EDITADO', 'usuario', $id, ['login' => $login, 'perfil' => $perfil, 'senha_alterada' => $senha !== '']);
    } else {
        box_verificar_limite($empresaId, 'usuarios');
        $stmt = $pdo->prepare('INSERT INTO usuarios (empresa_id, nome, login, senha_hash, perfil, limite_desconto, ativo) VALUES (:empresa_id,:nome,:login,:senha_hash,:perfil,:limite,1)');
        $stmt->execute([
            'empresa_id' => $empresaId,
            'nome' => $nome,
            'login' => $login,
            'senha_hash' => password_hash($senha, PASSWORD_DEFAULT),
            'perfil' => $perfil,
            'limite' => $limite,
        ]);
        $id = (int) $pdo->lastInsertId();
        registrar_auditoria($usuarioAtual, 'USUARIO_CRIADO', 'usuario', $id, ['login' => $login, 'perfil' => $perfil]);
    }
    $stmt = $pdo->prepare('SELECT id, empresa_id, nome, login, perfil, limite_desconto, ativo, criado_em FROM usuarios WHERE id=:id AND empresa_id=:empresa_id');
    $stmt->execute(['id' => $id, 'empresa_id' => $empresaId]);
    json_response(['ok' => true, 'usuario' => usuario_publico($stmt->fetch())], $criando ? 201 : 200);
} catch (PDOException $e) {
    if (box_is_unique_violation($e)) {
        json_response(['ok' => false, 'mensagem' => 'Este login já existe nesta empresa.'], 409);
    }
    throw $e;
}
