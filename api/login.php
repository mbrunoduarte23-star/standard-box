<?php
declare(strict_types=1);

require_once __DIR__ . '/_bootstrap.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_response(['ok' => false, 'mensagem' => 'Método não permitido.'], 405);
}

$ip = box_client_ip();
$body = request_json();
$empresaId = (int) ($body['empresa_id'] ?? 0);
$empresaCodigo = texto($body['empresa_slug'] ?? $body['empresa'] ?? '', 120);
$login = texto($body['login'] ?? $body['usuario'] ?? '', 120);
$senha = (string) ($body['senha'] ?? '');

if (($empresaId <= 0 && $empresaCodigo === '') || $login === '' || $senha === '') {
    json_response(['ok' => false, 'mensagem' => 'Código da empresa, usuário e senha são obrigatórios.'], 422);
}

$chaveIp = 'login:ip:' . $ip;
$chaveConta = 'login:conta:' . mb_strtolower(($empresaCodigo !== '' ? $empresaCodigo : (string) $empresaId) . ':' . $login, 'UTF-8');
box_rate_limit_check($chaveIp, 15, 300, 60);
box_rate_limit_check($chaveConta, 5, 300, 60);

$pdo = box_db();
if ($empresaId > 0) {
    $empStmt = $pdo->prepare('SELECT id, nome, slug, ativo, exigir_caixa_aberto, recurso_whatsapp, recurso_importacao, aviso_cliente, motivo_suspensao FROM empresas WHERE id = :id LIMIT 1');
    $empStmt->execute(['id' => $empresaId]);
} else {
    $slugNormalizado = box_slugify($empresaCodigo);
    $empStmt = $pdo->prepare(
        'SELECT id, nome, slug, ativo, exigir_caixa_aberto, recurso_whatsapp, recurso_importacao, aviso_cliente, motivo_suspensao FROM empresas
         WHERE LOWER(COALESCE(slug, \'\')) = LOWER(:slug) OR LOWER(nome) = LOWER(:nome)
         LIMIT 1'
    );
    $empStmt->execute(['slug' => $slugNormalizado, 'nome' => $empresaCodigo]);
}
$empresa = $empStmt->fetch();

$usuario = false;
if ($empresa && (int) $empresa['ativo'] === 1) {
    $stmt = $pdo->prepare(
        'SELECT id, empresa_id, nome, login, senha_hash, perfil, limite_desconto, ativo, sessao_versao
         FROM usuarios
         WHERE empresa_id = :empresa_id AND LOWER(login) = LOWER(:login) AND ativo = 1
         LIMIT 1'
    );
    $stmt->execute(['empresa_id' => (int) $empresa['id'], 'login' => $login]);
    $usuario = $stmt->fetch();
}

if (!$empresa || (int) $empresa['ativo'] !== 1 || !$usuario || !password_verify($senha, (string) $usuario['senha_hash'])) {
    box_rate_limit_hit($chaveIp, 15, 300, 60);
    box_rate_limit_hit($chaveConta, 5, 300, 60);
    usleep(350000);
    if ($empresa && (int) $empresa['ativo'] !== 1) {
        $extra = !empty($empresa['motivo_suspensao']) ? ' Motivo: ' . $empresa['motivo_suspensao'] : '';
        json_response(['ok' => false, 'mensagem' => 'Acesso desta empresa está suspenso.' . $extra . ' Contate o suporte StandardBox.'], 403);
    }
    json_response(['ok' => false, 'mensagem' => 'Empresa, usuário ou senha inválidos.'], 401);
}

box_rate_limit_clear($chaveConta);
session_regenerate_id(true);
$_SESSION['box_csrf'] = bin2hex(random_bytes(32));
unset($_SESSION['box_plataforma'], $_SESSION['box_suporte']);

unset($usuario['senha_hash']);
$usuario['id'] = (int) $usuario['id'];
$usuario['empresa_id'] = (int) $usuario['empresa_id'];
$usuario['limite_desconto'] = (float) $usuario['limite_desconto'];
$usuario['ativo'] = (int) $usuario['ativo'];
$usuario['sessao_versao'] = (int) ($usuario['sessao_versao'] ?? 1);
$usuario['empresa_nome'] = (string) $empresa['nome'];
$usuario['empresa_slug'] = (string) ($empresa['slug'] ?: box_slugify((string) $empresa['nome']));
$usuario['exigir_caixa_aberto'] = (int) ($empresa['exigir_caixa_aberto'] ?? 0);
$usuario['recurso_whatsapp'] = (int) ($empresa['recurso_whatsapp'] ?? 1);
$usuario['recurso_importacao'] = (int) ($empresa['recurso_importacao'] ?? 1);
$usuario['aviso_cliente'] = (string) ($empresa['aviso_cliente'] ?? '');
$usuario['suporte'] = null;
$_SESSION['box_usuario'] = $usuario;

$pdo->prepare('UPDATE empresas SET ultimo_acesso = CURRENT_TIMESTAMP WHERE id = :empresa_id')
    ->execute(['empresa_id' => $usuario['empresa_id']]);
registrar_auditoria($usuario, 'LOGIN', 'usuario', $usuario['id']);

json_response([
    'ok' => true,
    'usuario' => $usuario,
    'csrf_token' => box_csrf_token(),
]);
