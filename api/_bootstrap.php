<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/conexao.php';

function box_is_https(): bool
{
    if (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off') {
        return true;
    }
    $proto = strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''));
    return str_contains($proto, 'https');
}

function box_client_ip(): string
{
    $forwarded = trim((string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ''));
    if ($forwarded !== '') {
        $partes = array_map('trim', explode(',', $forwarded));
        foreach ($partes as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP)) {
                return $ip;
            }
        }
    }
    $remote = trim((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
    return filter_var($remote, FILTER_VALIDATE_IP) ? $remote : '0.0.0.0';
}

if (session_status() !== PHP_SESSION_ACTIVE) {
    $https = box_is_https();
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

if (empty($_SESSION['box_csrf']) || !is_string($_SESSION['box_csrf'])) {
    $_SESSION['box_csrf'] = bin2hex(random_bytes(32));
}

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: strict-origin-when-cross-origin');
header('Permissions-Policy: camera=(self), microphone=(), geolocation=()');
header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'");
if (box_is_https()) {
    header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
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

function box_csrf_token(): string
{
    return (string) ($_SESSION['box_csrf'] ?? '');
}

function box_validar_origem(): void
{
    if (defined('BOX_SKIP_ORIGIN_CHECK') && BOX_SKIP_ORIGIN_CHECK === true) {
        return;
    }
    $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    if (in_array($method, ['GET', 'HEAD', 'OPTIONS'], true)) {
        return;
    }

    $hostsPermitidos = [];
    $httpHost = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
    if ($httpHost !== '') {
        $hostsPermitidos[] = $httpHost;
        $hostsPermitidos[] = explode(':', $httpHost)[0];
    }
    $publicUrl = trim((string) (getenv('BOX_PUBLIC_URL') ?: ''));
    if ($publicUrl !== '') {
        $parsedPublic = parse_url($publicUrl);
        if (!empty($parsedPublic['host'])) {
            $pubHost = strtolower((string) $parsedPublic['host']);
            $hostsPermitidos[] = $pubHost;
            if (!empty($parsedPublic['port'])) {
                $hostsPermitidos[] = $pubHost . ':' . $parsedPublic['port'];
            }
        }
    }
    $hostsPermitidos = array_values(array_unique(array_filter($hostsPermitidos)));

    $origin = trim((string) ($_SERVER['HTTP_ORIGIN'] ?? ''));
    $referer = trim((string) ($_SERVER['HTTP_REFERER'] ?? ''));
    $origemChecar = $origin !== '' ? $origin : $referer;
    if ($origemChecar !== '' && $hostsPermitidos) {
        $parsed = parse_url($origemChecar);
        $hostOrigem = strtolower((string) ($parsed['host'] ?? ''));
        $hostComPorta = $hostOrigem . (!empty($parsed['port']) ? ':' . $parsed['port'] : '');
        if ($hostOrigem === '' || (!in_array($hostOrigem, $hostsPermitidos, true) && !in_array($hostComPorta, $hostsPermitidos, true))) {
            json_response(['ok' => false, 'mensagem' => 'Origem da requisição não autorizada.'], 403);
        }
    }
}

function box_validar_csrf(): void
{
    if (defined('BOX_SKIP_ORIGIN_CHECK') && BOX_SKIP_ORIGIN_CHECK === true) {
        return;
    }
    $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    if (in_array($method, ['GET', 'HEAD', 'OPTIONS'], true)) {
        return;
    }
    $esperado = box_csrf_token();
    $informado = trim((string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''));
    if ($esperado === '' || $informado === '' || !hash_equals($esperado, $informado)) {
        json_response(['ok' => false, 'mensagem' => 'Token de segurança inválido ou expirado. Recarregue a página.'], 403);
    }
}

box_validar_origem();

function box_rate_limit_check(string $chave, int $maxTentativas = 5, int $janelaSegundos = 300, int $bloqueioSegundos = 60): void
{
    $agora = time();
    try {
        $pdo = box_db();
        $stmt = $pdo->prepare('SELECT tentativas, janela_inicio, bloqueado_ate FROM rate_limits WHERE chave = :chave LIMIT 1');
        $stmt->execute(['chave' => $chave]);
        $row = $stmt->fetch();
        if ($row && (int) $row['bloqueado_ate'] > $agora) {
            $restante = (int) $row['bloqueado_ate'] - $agora;
            json_response(['ok' => false, 'mensagem' => "Muitas tentativas. Aguarde {$restante} segundo(s) e tente novamente."], 429);
        }
    } catch (Throwable $e) {
        // Fallback em sessão caso a tabela ainda não exista durante uma migração inicial
        $keySess = 'rl_' . md5($chave);
        if (!empty($_SESSION[$keySess]['bloqueado_ate']) && $agora < (int) $_SESSION[$keySess]['bloqueado_ate']) {
            json_response(['ok' => false, 'mensagem' => 'Muitas tentativas. Aguarde alguns segundos e tente novamente.'], 429);
        }
    }
}

function box_rate_limit_hit(string $chave, int $maxTentativas = 5, int $janelaSegundos = 300, int $bloqueioSegundos = 60): void
{
    $agora = time();
    try {
        $pdo = box_db();
        $stmt = $pdo->prepare('SELECT tentativas, janela_inicio FROM rate_limits WHERE chave = :chave LIMIT 1');
        $stmt->execute(['chave' => $chave]);
        $row = $stmt->fetch();
        if (!$row || ($agora - (int) $row['janela_inicio']) > $janelaSegundos) {
            $tentativas = 1;
            $janela = $agora;
        } else {
            $tentativas = (int) $row['tentativas'] + 1;
            $janela = (int) $row['janela_inicio'];
        }
        $bloqueadoAte = $tentativas >= $maxTentativas ? ($agora + $bloqueioSegundos) : 0;
        if ($tentativas >= $maxTentativas) {
            $tentativas = 0;
            $janela = $agora;
        }
        $upsert = $pdo->prepare(
            'INSERT INTO rate_limits (chave, tentativas, janela_inicio, bloqueado_ate)
             VALUES (:chave, :tentativas, :janela, :bloqueado)
             ON CONFLICT (chave) DO UPDATE SET tentativas = EXCLUDED.tentativas, janela_inicio = EXCLUDED.janela_inicio, bloqueado_ate = EXCLUDED.bloqueado_ate'
        );
        $upsert->execute([
            'chave' => $chave,
            'tentativas' => $tentativas,
            'janela' => $janela,
            'bloqueado' => $bloqueadoAte,
        ]);
    } catch (Throwable $e) {
        $keySess = 'rl_' . md5($chave);
        $atual = (int) ($_SESSION[$keySess]['tentativas'] ?? 0) + 1;
        $_SESSION[$keySess] = [
            'tentativas' => $atual >= $maxTentativas ? 0 : $atual,
            'bloqueado_ate' => $atual >= $maxTentativas ? ($agora + $bloqueioSegundos) : 0,
        ];
    }
}

function box_rate_limit_clear(string $chave): void
{
    try {
        box_db()->prepare('DELETE FROM rate_limits WHERE chave = :chave')->execute(['chave' => $chave]);
    } catch (Throwable $e) {
        unset($_SESSION['rl_' . md5($chave)]);
    }
}

function usuario_atual(): ?array
{
    if (!isset($_SESSION['box_usuario']) || !is_array($_SESSION['box_usuario'])) {
        return null;
    }
    $sessao = $_SESSION['box_usuario'];
    try {
        $stmt = box_db()->prepare(
            'SELECT u.id, u.empresa_id, u.nome, u.login, u.perfil, u.limite_desconto, u.ativo, u.sessao_versao,
                    e.nome AS empresa_nome, e.slug AS empresa_slug, e.ativo AS empresa_ativo, e.exigir_caixa_aberto,
                    e.recurso_whatsapp, e.recurso_importacao, e.aviso_cliente
             FROM usuarios u
             JOIN empresas e ON e.id = u.empresa_id
             WHERE u.id = :id AND u.empresa_id = :empresa_id
             LIMIT 1'
        );
        $stmt->execute([
            'id' => (int) ($sessao['id'] ?? 0),
            'empresa_id' => (int) ($sessao['empresa_id'] ?? 0),
        ]);
        $atual = $stmt->fetch();
        $versaoSessao = (int) ($sessao['sessao_versao'] ?? 1);
        if (
            !$atual
            || (int) $atual['ativo'] !== 1
            || (int) $atual['empresa_ativo'] !== 1
            || (int) ($atual['sessao_versao'] ?? 1) !== $versaoSessao
        ) {
            unset($_SESSION['box_usuario']);
            return null;
        }
        $atual['id'] = (int) $atual['id'];
        $atual['empresa_id'] = (int) $atual['empresa_id'];
        $atual['limite_desconto'] = (float) $atual['limite_desconto'];
        $atual['ativo'] = (int) $atual['ativo'];
        $atual['sessao_versao'] = (int) ($atual['sessao_versao'] ?? 1);
        $atual['exigir_caixa_aberto'] = (int) ($atual['exigir_caixa_aberto'] ?? 0);
        $atual['recurso_whatsapp'] = (int) ($atual['recurso_whatsapp'] ?? 1);
        $atual['recurso_importacao'] = (int) ($atual['recurso_importacao'] ?? 1);
        $atual['aviso_cliente'] = (string) ($atual['aviso_cliente'] ?? '');
        unset($atual['empresa_ativo']);

        // Modo suporte (operador da plataforma acessando o BOX do cliente): exige operador ainda válido
        $atual['suporte'] = null;
        if (isset($_SESSION['box_suporte']) && is_array($_SESSION['box_suporte'])) {
            $sup = $_SESSION['box_suporte'];
            $opStmt = box_db()->prepare('SELECT id, nome, ativo, sessao_versao FROM plataforma_operadores WHERE id=:id LIMIT 1');
            $opStmt->execute(['id' => (int) ($sup['operador_id'] ?? 0)]);
            $op = $opStmt->fetch();
            $platSessao = $_SESSION['box_plataforma'] ?? null;
            if (
                !$op || (int) $op['ativo'] !== 1
                || (int) ($sup['empresa_id'] ?? 0) !== $atual['empresa_id']
                || !is_array($platSessao)
                || (int) ($platSessao['id'] ?? 0) !== (int) $op['id']
                || (int) ($platSessao['sessao_versao'] ?? 1) !== (int) ($op['sessao_versao'] ?? 1)
            ) {
                unset($_SESSION['box_usuario'], $_SESSION['box_suporte']);
                return null;
            }
            $atual['suporte'] = [
                'operador_id' => (int) $op['id'],
                'operador_nome' => (string) $op['nome'],
                'iniciado_em' => (string) ($sup['iniciado_em'] ?? ''),
            ];
        }

        $_SESSION['box_usuario'] = $atual;
        return $atual;
    } catch (Throwable $e) {
        error_log('Falha ao validar sessão do usuário: ' . $e->getMessage());
        return null;
    }
}

/**
 * Configuração comercial da empresa (limites do plano e recursos liberados pela plataforma).
 */
function box_empresa_config(int $empresaId): array
{
    $stmt = box_db()->prepare('SELECT id, limite_usuarios, limite_produtos, recurso_whatsapp, recurso_importacao FROM empresas WHERE id=:id LIMIT 1');
    $stmt->execute(['id' => $empresaId]);
    $cfg = $stmt->fetch() ?: [];
    return [
        'limite_usuarios' => (int) ($cfg['limite_usuarios'] ?? 0),
        'limite_produtos' => (int) ($cfg['limite_produtos'] ?? 0),
        'recurso_whatsapp' => (int) ($cfg['recurso_whatsapp'] ?? 1),
        'recurso_importacao' => (int) ($cfg['recurso_importacao'] ?? 1),
    ];
}

function box_exigir_recurso(int $empresaId, string $recurso): void
{
    $cfg = box_empresa_config($empresaId);
    $chave = 'recurso_' . $recurso;
    if (array_key_exists($chave, $cfg) && (int) $cfg[$chave] !== 1) {
        $nomes = ['whatsapp' => 'Atendimento WhatsApp', 'importacao' => 'Importação de planilhas'];
        $nome = $nomes[$recurso] ?? $recurso;
        json_response(['ok' => false, 'mensagem' => "O recurso \"{$nome}\" não está liberado no plano da sua empresa. Fale com o suporte StandardBox."], 403);
    }
}

/**
 * Garante que a empresa não ultrapasse o limite contratado (0 = ilimitado).
 */
function box_verificar_limite(int $empresaId, string $tipo, int $novos = 1): void
{
    $cfg = box_empresa_config($empresaId);
    if ($tipo === 'usuarios') {
        $limite = $cfg['limite_usuarios'];
        $sql = 'SELECT COUNT(*) FROM usuarios WHERE empresa_id=:id AND ativo=1';
        $rotulo = 'usuários ativos';
    } else {
        $limite = $cfg['limite_produtos'];
        $sql = 'SELECT COUNT(*) FROM produtos WHERE empresa_id=:id AND ativo=1';
        $rotulo = 'produtos ativos';
    }
    if ($limite <= 0) {
        return;
    }
    $stmt = box_db()->prepare($sql);
    $stmt->execute(['id' => $empresaId]);
    $atual = (int) $stmt->fetchColumn();
    if ($atual + $novos > $limite) {
        json_response(['ok' => false, 'mensagem' => "Limite do plano atingido: {$limite} {$rotulo} (atualmente {$atual}). Fale com o suporte StandardBox para ampliar o plano."], 403);
    }
}

function exigir_login(): array
{
    $usuario = usuario_atual();
    if (!$usuario) {
        json_response(['ok' => false, 'mensagem' => 'Sessão não autenticada ou empresa suspensa.'], 401);
    }
    box_validar_csrf();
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
    if ($empresaId <= 0 || ($informada !== null && $informada !== '' && (int) $informada !== $empresaId)) {
        json_response(['ok' => false, 'mensagem' => 'Empresa não autorizada.'], 403);
    }
    return $empresaId;
}

function registrar_auditoria(array $usuario, string $acao, string $entidade = '', ?int $entidadeId = null, array $detalhes = []): void
{
    try {
        $stmt = box_db()->prepare(
            'INSERT INTO auditoria (empresa_id, usuario_id, acao, entidade, entidade_id, detalhes, ip)
             VALUES (:empresa, :usuario, :acao, :entidade, :entidade_id, :detalhes, :ip)'
        );
        $stmt->execute([
            'empresa' => (int) $usuario['empresa_id'],
            'usuario' => (int) $usuario['id'],
            'acao' => $acao,
            'entidade' => $entidade ?: null,
            'entidade_id' => $entidadeId,
            'detalhes' => json_encode($detalhes, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'ip' => box_client_ip(),
        ]);
    } catch (Throwable $e) {
        error_log('Falha ao registrar auditoria: ' . $e->getMessage());
    }
}

function texto(mixed $value, int $max = 255): string
{
    return mb_substr(trim((string) ($value ?? '')), 0, $max);
}

function box_parse_date(mixed $value): ?string
{
    $raw = trim((string) ($value ?? ''));
    if ($raw === '') {
        return null;
    }
    if (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $raw, $m)) {
        if (checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return "{$m[1]}-{$m[2]}-{$m[3]}";
        }
        return null;
    }
    if (preg_match('/^(\d{2})\/(\d{2})\/(\d{4})$/', $raw, $m)) {
        if (checkdate((int) $m[2], (int) $m[1], (int) $m[3])) {
            return "{$m[3]}-{$m[2]}-{$m[1]}";
        }
        return null;
    }
    return null;
}

function senha_forte(string $senha): bool
{
    return strlen($senha) >= 10
        && preg_match('/[a-z]/', $senha)
        && preg_match('/[A-Z]/', $senha)
        && preg_match('/[0-9]/', $senha);
}
