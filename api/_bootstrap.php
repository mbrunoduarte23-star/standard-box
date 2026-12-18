<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/conexao.php';

if (session_status() !== PHP_SESSION_ACTIVE) {
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
    session_set_cookie_params([
        'httponly' => true,
        'secure'   => $https,
        'samesite' => 'Lax',
        'path'     => '/',
    ]);
    session_start();
}

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

function json_response(array $data, int $status = 200): never
{
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function request_json(): array
{
    $raw = file_get_contents('php://input') ?: '';
    $data = json_decode($raw, true);
    return is_array($data) ? $data : [];
}

function usuario_atual(): ?array
{
    return isset($_SESSION['box_usuario']) && is_array($_SESSION['box_usuario'])
        ? $_SESSION['box_usuario']
        : null;
}

function exigir_login(): array
{
    $usuario = usuario_atual();
    if (!$usuario) {
        json_response(['ok' => false, 'mensagem' => 'Sessão não autenticada.'], 401);
    }
    return $usuario;
}

function exigir_gestor(): array
{
    $usuario = exigir_login();
    if (($usuario['perfil'] ?? '') !== 'gestor') {
        json_response(['ok' => false, 'mensagem' => 'Acesso restrito a gestores.'], 403);
    }
    return $usuario;
}

function empresa_id_autorizada(array $usuario, mixed $informada = null): int
{
    $empresaId = (int) ($usuario['empresa_id'] ?? 0);
    if ($empresaId <= 0 || ($informada !== null && (int) $informada !== $empresaId)) {
        json_response(['ok' => false, 'mensagem' => 'Empresa não autorizada.'], 403);
    }
    return $empresaId;
}

function texto(mixed $value, int $max = 255): string
{
    return mb_substr(trim((string) ($value ?? '')), 0, $max);
}
