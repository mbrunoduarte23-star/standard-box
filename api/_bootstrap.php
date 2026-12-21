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

if (!empty($_SESSION['box_atividade']) && time() - (int) $_SESSION['box_atividade'] > 28800) {
    $_SESSION = [];
    session_destroy();
    session_start();
}
$_SESSION['box_atividade'] = time();

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: strict-origin-when-cross-origin');
header('Permissions-Policy: camera=(), microphone=(), geolocation=()');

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
    if (!isset($_SESSION['box_usuario']) || !is_array($_SESSION['box_usuario'])) return null;
    $sessao = $_SESSION['box_usuario'];
    try {
        $stmt = box_db()->prepare('SELECT id, empresa_id, nome, login, perfil, limite_desconto, ativo FROM usuarios WHERE id=:id AND empresa_id=:empresa_id LIMIT 1');
        $stmt->execute(['id' => (int)($sessao['id'] ?? 0), 'empresa_id' => (int)($sessao['empresa_id'] ?? 0)]);
        $atual = $stmt->fetch();
        if (!$atual || (int)$atual['ativo'] !== 1) {
            $_SESSION = [];
            return null;
        }
        $atual['id'] = (int)$atual['id'];
        $atual['empresa_id'] = (int)$atual['empresa_id'];
        $atual['limite_desconto'] = (float)$atual['limite_desconto'];
        $_SESSION['box_usuario'] = $atual;
        return $atual;
    } catch (Throwable $e) {
        return $sessao;
    }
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

function registrar_auditoria(array $usuario, string $acao, string $entidade = '', ?int $entidadeId = null, array $detalhes = []): void
{
    try {
        $stmt = box_db()->prepare('INSERT INTO auditoria (empresa_id, usuario_id, acao, entidade, entidade_id, detalhes, ip) VALUES (:empresa,:usuario,:acao,:entidade,:entidade_id,:detalhes,:ip)');
        $stmt->execute(['empresa'=>(int)$usuario['empresa_id'], 'usuario'=>(int)$usuario['id'], 'acao'=>$acao, 'entidade'=>$entidade ?: null, 'entidade_id'=>$entidadeId, 'detalhes'=>json_encode($detalhes, JSON_UNESCAPED_UNICODE), 'ip'=>$_SERVER['REMOTE_ADDR'] ?? null]);
    } catch (Throwable $e) { error_log('Falha ao registrar auditoria: '.$e->getMessage()); }
}

function texto(mixed $value, int $max = 255): string
{
    return mb_substr(trim((string) ($value ?? '')), 0, $max);
}

function senha_forte(string $senha): bool
{
    return strlen($senha) >= 10
        && preg_match('/[a-z]/', $senha)
        && preg_match('/[A-Z]/', $senha)
        && preg_match('/[0-9]/', $senha);
}
