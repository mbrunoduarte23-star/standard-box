<?php
declare(strict_types=1);
require_once __DIR__ . '/_bootstrap.php';

$operador = exigir_operador();
$pdo = box_db();

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $empresaId = (int) ($_GET['empresa_id'] ?? 0);
    if ($empresaId <= 0) json_response(['ok' => false, 'mensagem' => 'Empresa inválida.'], 422);
    $stmt = $pdo->prepare('SELECT id, empresa_id, nome, login, perfil, ativo, criado_em FROM usuarios WHERE empresa_id=:empresa ORDER BY nome');
    $stmt->execute(['empresa' => $empresaId]);
    json_response(['ok' => true, 'usuarios' => $stmt->fetchAll()]);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_response(['ok' => false, 'mensagem' => 'Método não permitido.'], 405);
$body = request_json();
$id = (int) ($body['id'] ?? 0);
$senha = (string) ($body['senha'] ?? '');
if ($id <= 0 || !senha_forte($senha)) {
    json_response(['ok' => false, 'mensagem' => 'A senha deve ter pelo menos 10 caracteres, uma letra maiúscula, uma minúscula e um número.'], 422);
}
$stmt = $pdo->prepare('SELECT id, empresa_id, nome, login, perfil FROM usuarios WHERE id=:id');
$stmt->execute(['id' => $id]);
$alvo = $stmt->fetch();
if (!$alvo) json_response(['ok' => false, 'mensagem' => 'Usuário não encontrado.'], 404);

$pdo->prepare('UPDATE usuarios SET senha_hash=:senha WHERE id=:id')->execute(['senha' => password_hash($senha, PASSWORD_DEFAULT), 'id' => $id]);
registrar_evento_plataforma($operador, 'SENHA_USUARIO_REDEFINIDA', (int) $alvo['empresa_id'], ['usuario_id' => $id, 'perfil' => $alvo['perfil']]);
json_response(['ok' => true, 'mensagem' => 'Senha redefinida com sucesso.', 'usuario' => ['id' => (int) $alvo['id'], 'nome' => $alvo['nome'], 'login' => $alvo['login'], 'perfil' => $alvo['perfil']]]);
