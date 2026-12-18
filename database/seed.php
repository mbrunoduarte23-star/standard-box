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
    $hash = password_hash($senha, PASSWORD_DEFAULT);

    if ($usuarioId === 0) {
        $stmt = $pdo->prepare('INSERT INTO usuarios (empresa_id, nome, login, senha_hash, perfil, limite_desconto) VALUES (:empresa_id, :nome, :login, :senha_hash, "gestor", 100)');
        $stmt->execute(['empresa_id' => $empresaId, 'nome' => $nome, 'login' => $login, 'senha_hash' => $hash]);
    } else {
        $stmt = $pdo->prepare('UPDATE usuarios SET nome=:nome, senha_hash=:senha_hash, perfil="gestor", ativo=1 WHERE id=:id AND empresa_id=:empresa_id');
        $stmt->execute(['id' => $usuarioId, 'empresa_id' => $empresaId, 'nome' => $nome, 'senha_hash' => $hash]);
    }

    $pdo->commit();
    printf("Empresa pronta: %s (id %d)\nUsuário gestor pronto: %s\n", $empresaNome, $empresaId, $login);
} catch (Throwable $e) {
    $pdo->rollBack();
    fwrite(STDERR, "Falha no seed: {$e->getMessage()}\n");
    exit(1);
}
