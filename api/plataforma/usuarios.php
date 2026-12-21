<?php
declare(strict_types=1);

require_once __DIR__ . '/_bootstrap.php';

$operador = exigir_operador();
$pdo = box_db();

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $empresaId = (int) ($_GET['empresa_id'] ?? 0);
    if ($empresaId <= 0) {
        json_response(['ok' => false, 'mensagem' => 'Empresa inválida.'], 422);
    }
    $stmt = $pdo->prepare('SELECT id, empresa_id, nome, login, perfil, limite_desconto, ativo, criado_em FROM usuarios WHERE empresa_id=:empresa ORDER BY nome');
    $stmt->execute(['empresa' => $empresaId]);
    $usuarios = array_map(static function (array $u): array {
        $u['id'] = (int) $u['id'];
        $u['empresa_id'] = (int) $u['empresa_id'];
        $u['limite_desconto'] = (float) $u['limite_desconto'];
        $u['ativo'] = (int) $u['ativo'];
        return $u;
    }, $stmt->fetchAll());
    json_response(['ok' => true, 'usuarios' => $usuarios]);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_response(['ok' => false, 'mensagem' => 'Método não permitido.'], 405);
}

$body = request_json();
$acao = texto($body['acao'] ?? 'redefinir_senha', 30);

// Criar usuário (gestor ou funcionário) diretamente pelo painel da plataforma
if ($acao === 'criar') {
    $empresaId = (int) ($body['empresa_id'] ?? 0);
    $nome = texto($body['nome'] ?? '', 160);
    $login = texto($body['login'] ?? '', 120);
    $perfil = texto($body['perfil'] ?? 'gestor', 20);
    $limite = max(0.0, min(100.0, (float) ($body['limite_desconto'] ?? ($perfil === 'gestor' ? 100 : 10))));
    $senha = (string) ($body['senha'] ?? '');

    if ($empresaId <= 0 || $nome === '' || $login === '' || !in_array($perfil, ['gestor', 'funcionario'], true)) {
        json_response(['ok' => false, 'mensagem' => 'Empresa, nome, login e perfil válidos são obrigatórios.'], 422);
    }
    if (!senha_forte($senha)) {
        json_response(['ok' => false, 'mensagem' => 'A senha deve ter pelo menos 10 caracteres, uma letra maiúscula, uma minúscula e um número.'], 422);
    }
    $emp = $pdo->prepare('SELECT id FROM empresas WHERE id=:id LIMIT 1');
    $emp->execute(['id' => $empresaId]);
    if (!$emp->fetch()) {
        json_response(['ok' => false, 'mensagem' => 'Empresa não encontrada.'], 404);
    }
    try {
        $pdo->prepare('INSERT INTO usuarios (empresa_id, nome, login, senha_hash, perfil, limite_desconto, ativo) VALUES (:empresa,:nome,:login,:senha,:perfil,:limite,1)')
            ->execute([
                'empresa' => $empresaId,
                'nome' => $nome,
                'login' => $login,
                'senha' => password_hash($senha, PASSWORD_DEFAULT),
                'perfil' => $perfil,
                'limite' => $limite,
            ]);
        $novoId = (int) $pdo->lastInsertId();
        registrar_evento_plataforma($operador, 'USUARIO_CRIADO_PLATAFORMA', $empresaId, ['usuario_id' => $novoId, 'login' => $login, 'perfil' => $perfil]);
        json_response(['ok' => true, 'mensagem' => 'Usuário criado com sucesso.', 'id' => $novoId], 201);
    } catch (PDOException $e) {
        if (box_is_unique_violation($e)) {
            json_response(['ok' => false, 'mensagem' => 'Este login já existe nesta empresa.'], 409);
        }
        throw $e;
    }
}

// Ativar/desativar usuário pelo painel da plataforma (invalida sessões ativas)
if ($acao === 'toggle') {
    $id = (int) ($body['id'] ?? 0);
    $stmt = $pdo->prepare('SELECT id, empresa_id, nome, login, perfil, ativo FROM usuarios WHERE id=:id LIMIT 1');
    $stmt->execute(['id' => $id]);
    $alvo = $stmt->fetch();
    if (!$alvo) {
        json_response(['ok' => false, 'mensagem' => 'Usuário não encontrado.'], 404);
    }
    $novoStatus = ((int) $alvo['ativo']) ? 0 : 1;
    $pdo->prepare('UPDATE usuarios SET ativo=:ativo, sessao_versao = sessao_versao + 1 WHERE id=:id')
        ->execute(['ativo' => $novoStatus, 'id' => $id]);
    registrar_evento_plataforma($operador, 'USUARIO_STATUS_PLATAFORMA', (int) $alvo['empresa_id'], ['usuario_id' => $id, 'ativo' => $novoStatus]);
    json_response(['ok' => true, 'ativo' => $novoStatus]);
}

// Redefinir senha (inclusive gestores) e derrubar sessões ativas
$id = (int) ($body['id'] ?? 0);
$senha = (string) ($body['senha'] ?? '');
if ($id <= 0 || !senha_forte($senha)) {
    json_response(['ok' => false, 'mensagem' => 'A senha deve ter pelo menos 10 caracteres, uma letra maiúscula, uma minúscula e um número.'], 422);
}
$stmt = $pdo->prepare('SELECT id, empresa_id, nome, login, perfil FROM usuarios WHERE id=:id');
$stmt->execute(['id' => $id]);
$alvo = $stmt->fetch();
if (!$alvo) {
    json_response(['ok' => false, 'mensagem' => 'Usuário não encontrado.'], 404);
}

$pdo->prepare('UPDATE usuarios SET senha_hash=:senha, sessao_versao = sessao_versao + 1 WHERE id=:id')
    ->execute(['senha' => password_hash($senha, PASSWORD_DEFAULT), 'id' => $id]);
registrar_evento_plataforma($operador, 'SENHA_USUARIO_REDEFINIDA', (int) $alvo['empresa_id'], ['usuario_id' => $id, 'perfil' => $alvo['perfil']]);

json_response([
    'ok' => true,
    'mensagem' => 'Senha redefinida e sessões antigas encerradas com sucesso.',
    'usuario' => [
        'id' => (int) $alvo['id'],
        'nome' => $alvo['nome'],
        'login' => $alvo['login'],
        'perfil' => $alvo['perfil'],
    ],
]);
