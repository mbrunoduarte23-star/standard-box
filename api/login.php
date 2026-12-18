<?php
declare(strict_types=1);
require_once __DIR__ . '/_bootstrap.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_response(['ok' => false, 'mensagem' => 'Método não permitido.'], 405);
}

$body = request_json();
$empresaId = (int) ($body['empresa_id'] ?? 0);
$login = texto($body['login'] ?? $body['usuario'] ?? '', 120);
$senha = (string) ($body['senha'] ?? '');

if ($empresaId <= 0 || $login === '' || $senha === '') {
    json_response(['ok' => false, 'mensagem' => 'Empresa, usuário e senha são obrigatórios.'], 422);
}

$stmt = box_db()->prepare(
    'SELECT id, empresa_id, nome, login, senha_hash, perfil, limite_desconto
     FROM usuarios
     WHERE empresa_id = :empresa_id AND login = :login AND ativo = 1
     LIMIT 1'
);
$stmt->execute(['empresa_id' => $empresaId, 'login' => $login]);
$usuario = $stmt->fetch();

if (!$usuario || !password_verify($senha, $usuario['senha_hash'])) {
    usleep(250000);
    json_response(['ok' => false, 'mensagem' => 'Usuário ou senha inválidos.'], 401);
}

session_regenerate_id(true);
unset($usuario['senha_hash']);
$usuario['id'] = (int) $usuario['id'];
$usuario['empresa_id'] = (int) $usuario['empresa_id'];
$usuario['limite_desconto'] = (float) $usuario['limite_desconto'];
$_SESSION['box_usuario'] = $usuario;

json_response(['ok' => true, 'usuario' => $usuario]);
