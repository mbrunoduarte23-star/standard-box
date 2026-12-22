<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    exit('Execução permitida apenas via CLI.');
}

require_once __DIR__ . '/../config/conexao.php';

function seed_senha_forte(string $senha): bool
{
    return strlen($senha) >= 10
        && preg_match('/[a-z]/', $senha)
        && preg_match('/[A-Z]/', $senha)
        && preg_match('/[0-9]/', $senha);
}

function seed_operador(PDO $pdo, string $login, string $senha, string $nome): void
{
    if (!seed_senha_forte($senha)) {
        throw new RuntimeException("Senha do operador '{$login}' deve ter 10+ caracteres, maiúscula, minúscula e número.");
    }
    $stmt = $pdo->prepare('SELECT id FROM plataforma_operadores WHERE login=:login LIMIT 1');
    $stmt->execute(['login' => $login]);
    $platformId = (int) ($stmt->fetchColumn() ?: 0);
    if ($platformId === 0) {
        $pdo->prepare('INSERT INTO plataforma_operadores (nome, login, senha_hash, ativo) VALUES (:nome,:login,:senha_hash,1)')
            ->execute(['nome' => $nome, 'login' => $login, 'senha_hash' => password_hash($senha, PASSWORD_DEFAULT)]);
    } else {
        $pdo->prepare('UPDATE plataforma_operadores SET nome=:nome, ativo=1 WHERE id=:id')
            ->execute(['nome' => $nome, 'id' => $platformId]);
    }
}

$empresaNome = getenv('BOX_SEED_EMPRESA') ?: 'Standard';
$login = getenv('BOX_SEED_LOGIN') ?: 'admin';
$senha = getenv('BOX_SEED_PASSWORD') ?: '';
$nome = getenv('BOX_SEED_NOME') ?: 'Administrador';

$platformLogin = getenv('BOX_PLATFORM_LOGIN') ?: '';
$platformPassword = getenv('BOX_PLATFORM_PASSWORD') ?: '';
$platformName = getenv('BOX_PLATFORM_NAME') ?: 'Administrador da plataforma';

$platformLogin2 = getenv('BOX_PLATFORM_LOGIN_2') ?: '';
$platformPassword2 = getenv('BOX_PLATFORM_PASSWORD_2') ?: '';
$platformName2 = getenv('BOX_PLATFORM_NAME_2') ?: 'Operador da plataforma';

$platformListJson = getenv('BOX_PLATFORM_OPERATORS') ?: '';
$platformList = $platformListJson !== '' ? json_decode($platformListJson, true) : [];
if (!is_array($platformList)) {
    $platformList = [];
}

if ($senha === '' && $platformPassword === '' && $platformPassword2 === '' && !$platformList) {
    fwrite(STDERR, "Nenhuma credencial de seed definida (BOX_SEED_PASSWORD ou BOX_PLATFORM_PASSWORD).\n");
    exit(0);
}

$pdo = box_db();
$pdo->beginTransaction();
try {
    if ($senha !== '') {
        $slug = box_slugify($empresaNome);
        $stmt = $pdo->prepare('SELECT id FROM empresas WHERE LOWER(nome) = LOWER(:nome) OR LOWER(slug) = LOWER(:slug) LIMIT 1');
        $stmt->execute(['nome' => $empresaNome, 'slug' => $slug]);
        $empresaId = (int) ($stmt->fetchColumn() ?: 0);

        if ($empresaId === 0) {
            $stmt = $pdo->prepare('INSERT INTO empresas (nome, slug) VALUES (:nome, :slug)');
            $stmt->execute(['nome' => $empresaNome, 'slug' => $slug]);
            $empresaId = (int) $pdo->lastInsertId();
        }

        $stmt = $pdo->prepare('SELECT id FROM usuarios WHERE empresa_id = :empresa_id AND login = :login LIMIT 1');
        $stmt->execute(['empresa_id' => $empresaId, 'login' => $login]);
        $usuarioId = (int) ($stmt->fetchColumn() ?: 0);
        if ($usuarioId === 0) {
            $hash = password_hash($senha, PASSWORD_DEFAULT);
            $stmt = $pdo->prepare("INSERT INTO usuarios (empresa_id, nome, login, senha_hash, perfil, limite_desconto) VALUES (:empresa_id, :nome, :login, :senha_hash, 'gestor', 100)");
            $stmt->execute(['empresa_id' => $empresaId, 'nome' => $nome, 'login' => $login, 'senha_hash' => $hash]);
        } else {
            $stmt = $pdo->prepare("UPDATE usuarios SET nome=:nome, perfil='gestor', ativo=1 WHERE id=:id AND empresa_id=:empresa_id");
            $stmt->execute(['id' => $usuarioId, 'empresa_id' => $empresaId, 'nome' => $nome]);
        }
        printf("Empresa pronta: %s (id %d, slug %s)\nUsuário gestor pronto: %s\n", $empresaNome, $empresaId, $slug, $login);
    }

    if ($platformLogin !== '' && $platformPassword !== '') {
        seed_operador($pdo, $platformLogin, $platformPassword, $platformName);
        printf("Operador plataforma pronto: %s\n", $platformLogin);
    }
    if ($platformLogin2 !== '' && $platformPassword2 !== '') {
        seed_operador($pdo, $platformLogin2, $platformPassword2, $platformName2);
        printf("Operador plataforma pronto: %s\n", $platformLogin2);
    }
    foreach ($platformList as $item) {
        if (!is_array($item)) {
            continue;
        }
        $opLogin = trim((string) ($item['login'] ?? ''));
        $opSenha = (string) ($item['password'] ?? $item['senha'] ?? '');
        $opNome = trim((string) ($item['name'] ?? $item['nome'] ?? $opLogin));
        if ($opLogin !== '' && $opSenha !== '') {
            seed_operador($pdo, $opLogin, $opSenha, $opNome);
            printf("Operador plataforma pronto: %s\n", $opLogin);
        }
    }

    $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, "Falha no seed: {$e->getMessage()}\n");
    exit(1);
}
