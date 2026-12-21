<?php
declare(strict_types=1);
require_once __DIR__ . '/_bootstrap.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_response(['ok' => false, 'mensagem' => 'Método não permitido.'], 405);
}

$body = request_json();
$agora = time();
if (!empty($_SESSION['box_login_bloqueado_ate']) && $agora < (int)$_SESSION['box_login_bloqueado_ate']) {
    json_response(['ok' => false, 'mensagem' => 'Muitas tentativas. Aguarde alguns segundos e tente novamente.'], 429);
}
if (!isset($_SESSION['box_login_falhas'])) $_SESSION['box_login_falhas'] = 0;
$empresaId = (int) ($body['empresa_id'] ?? 0);
$login = texto($body['login'] ?? $body['usuario'] ?? '', 120);
$senha = (string) ($body['senha'] ?? '');

if ($empresaId <= 0 || $login === '' || $senha === '') {
    json_response(['ok' => false, 'mensagem' => 'Empresa, usuário e senha são obrigatórios.'], 422);
}

$stmt = box_db()->prepare(
    'SELECT u.id, u.empresa_id, u.nome, u.login, u.senha_hash, u.perfil, u.limite_desconto
     FROM usuarios u JOIN empresas e ON e.id = u.empresa_id
     WHERE u.empresa_id = :empresa_id AND u.login = :login AND u.ativo = 1 AND e.ativo = 1
     LIMIT 1'
);
$stmt->execute(['empresa_id' => $empresaId, 'login' => $login]);
$usuario = $stmt->fetch();

if (!$usuario || !password_verify($senha, $usuario['senha_hash'])) {
    $_SESSION['box_login_falhas'] = (int)$_SESSION['box_login_falhas'] + 1;
    if ($_SESSION['box_login_falhas'] >= 5) { $_SESSION['box_login_bloqueado_ate'] = time() + 30; $_SESSION['box_login_falhas'] = 0; }
    usleep(350000);
    json_response(['ok' => false, 'mensagem' => 'Usuário ou senha inválidos.'], 401);
}

$_SESSION['box_login_falhas'] = 0;
unset($_SESSION['box_login_bloqueado_ate']);
session_regenerate_id(true);
unset($usuario['senha_hash']);
$usuario['id'] = (int) $usuario['id'];
$usuario['empresa_id'] = (int) $usuario['empresa_id'];
$usuario['limite_desconto'] = (float) $usuario['limite_desconto'];
$_SESSION['box_usuario'] = $usuario;

$pdoAtualizacao = box_db()->prepare('UPDATE empresas SET ultimo_acesso=CURRENT_TIMESTAMP WHERE id=:empresa_id');
$pdoAtualizacao->execute(['empresa_id' => $usuario['empresa_id']]);

json_response(['ok' => true, 'usuario' => $usuario]);
