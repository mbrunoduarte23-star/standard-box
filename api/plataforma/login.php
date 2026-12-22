<?php
declare(strict_types=1);

require_once __DIR__ . '/_bootstrap.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_response(['ok' => false, 'mensagem' => 'Método não permitido.'], 405);
}

$ip = box_client_ip();
$body = request_json();
$login = texto($body['login'] ?? '', 120);
$senha = (string) ($body['senha'] ?? '');
if ($login === '' || $senha === '') {
    json_response(['ok' => false, 'mensagem' => 'Login e senha são obrigatórios.'], 422);
}

$chaveIp = 'platform:ip:' . $ip;
$chaveLogin = 'platform:login:' . mb_strtolower($login, 'UTF-8');
box_rate_limit_check($chaveIp, 10, 300, 120);
box_rate_limit_check($chaveLogin, 5, 300, 120);

$stmt = box_db()->prepare('SELECT id, nome, login, senha_hash, ativo, sessao_versao FROM plataforma_operadores WHERE LOWER(login)=LOWER(:login) AND ativo=1 LIMIT 1');
$stmt->execute(['login' => $login]);
$op = $stmt->fetch();

if (!$op || !password_verify($senha, (string) $op['senha_hash'])) {
    box_rate_limit_hit($chaveIp, 10, 300, 120);
    box_rate_limit_hit($chaveLogin, 5, 300, 120);
    usleep(400000);
    json_response(['ok' => false, 'mensagem' => 'Credenciais inválidas.'], 401);
}

box_rate_limit_clear($chaveLogin);
session_regenerate_id(true);
$_SESSION['box_csrf'] = bin2hex(random_bytes(32));
unset($op['senha_hash']);
$op['id'] = (int) $op['id'];
$op['sessao_versao'] = (int) ($op['sessao_versao'] ?? 1);
$_SESSION['box_plataforma'] = $op;
unset($_SESSION['box_usuario'], $_SESSION['box_suporte']);
registrar_evento_plataforma($op, 'LOGIN_PLATAFORMA', null, ['ip' => $ip]);

json_response([
    'ok' => true,
    'operador' => $op,
    'csrf_token' => box_csrf_token(),
]);
