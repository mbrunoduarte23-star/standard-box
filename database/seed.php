<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/conexao.php';

$empresaNome = getenv('BOX_SEED_EMPRESA') ?: 'Standard';
$login = getenv('BOX_SEED_LOGIN') ?: 'admin';
$senha = getenv('BOX_SEED_PASSWORD') ?: '';
$nome = getenv('BOX_SEED_NOME') ?: 'Administrador';

if ($senha === '') {
    fwrite(STDERR, "Defina BOX_SEED_PASSWORD antes de executar o seed.\n");
    exit(1);
}

$pdo = box_db();
$pdo->beginTransaction();
try {
    $stmt = $pdo->prepare('SELECT id FROM empresas WHERE nome = :nome LIMIT 1');
    $stmt->execute(['nome' => $empresaNome]);
    $empresaId = (int) ($stmt->fetchColumn() ?: 0);

    if ($empresaId === 0) {
        $stmt = $pdo->prepare('INSERT INTO empresas (nome) VALUES (:nome)');
        $stmt->execute(['nome' => $empresaNome]);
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

    $platformLogin = getenv('BOX_PLATFORM_LOGIN') ?: '';
    $platformPassword = getenv('BOX_PLATFORM_PASSWORD') ?: '';
    $platformName = getenv('BOX_PLATFORM_NAME') ?: 'Administrador da plataforma';
    if ($platformLogin !== '' && $platformPassword !== '') {
        if (strlen($platformPassword) < 10 || !preg_match('/[a-z]/', $platformPassword) || !preg_match('/[A-Z]/', $platformPassword) || !preg_match('/[0-9]/', $platformPassword)) {
            throw new RuntimeException('BOX_PLATFORM_PASSWORD deve ter 10+ caracteres, maiúscula, minúscula e número.');
        }
        $stmt = $pdo->prepare('SELECT id FROM plataforma_operadores WHERE login=:login LIMIT 1');
        $stmt->execute(['login' => $platformLogin]);
        $platformId = (int) ($stmt->fetchColumn() ?: 0);
        if ($platformId === 0) {
            $stmt = $pdo->prepare('INSERT INTO plataforma_operadores (nome, login, senha_hash, ativo) VALUES (:nome,:login,:senha_hash,1)');
            $stmt->execute(['nome'=>$platformName, 'login'=>$platformLogin, 'senha_hash'=>password_hash($platformPassword, PASSWORD_DEFAULT)]);
        } else {
            $stmt = $pdo->prepare('UPDATE plataforma_operadores SET nome=:nome, ativo=1 WHERE id=:id');
            $stmt->execute(['nome'=>$platformName, 'id'=>$platformId]);
        }
    }

    $pdo->commit();
    printf("Empresa pronta: %s (id %d)\nUsuário gestor pronto: %s\n", $empresaNome, $empresaId, $login);
} catch (Throwable $e) {
    $pdo->rollBack();
    fwrite(STDERR, "Falha no seed: {$e->getMessage()}\n");
    exit(1);
}
