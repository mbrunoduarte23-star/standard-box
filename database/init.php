<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    exit('Execução permitida apenas via CLI.');
}

require_once __DIR__ . '/../config/conexao.php';

$driver = box_db_driver();
$schemaFile = $driver === 'pgsql' ? __DIR__ . '/schema.pgsql.sql' : __DIR__ . '/schema.sqlite.sql';
$schema = file_get_contents($schemaFile);
if ($schema === false) {
    throw new RuntimeException('Não foi possível ler o esquema do banco de dados.');
}

$pdo = box_db();
$pdo->beginTransaction();
try {
    $statements = preg_split('/;\s*(?:\R|$)/', trim($schema)) ?: [];
    foreach ($statements as $statement) {
        $statement = trim($statement);
        if ($statement !== '') {
            $pdo->exec($statement);
        }
    }

    // Backfill de slugs únicos para empresas já existentes
    $empresasSemSlug = $pdo->query("SELECT id, nome FROM empresas WHERE slug IS NULL OR TRIM(slug) = '' ORDER BY id")->fetchAll();
    foreach ($empresasSemSlug as $emp) {
        $base = box_slugify((string) $emp['nome']);
        $candidato = $base;
        $sufixo = 1;
        while (true) {
            $chk = $pdo->prepare('SELECT id FROM empresas WHERE LOWER(slug)=LOWER(:slug) AND id<>:id LIMIT 1');
            $chk->execute(['slug' => $candidato, 'id' => (int) $emp['id']]);
            if (!$chk->fetch()) {
                break;
            }
            $sufixo++;
            $candidato = $base . '-' . $sufixo;
        }
        $upd = $pdo->prepare('UPDATE empresas SET slug=:slug WHERE id=:id');
        $upd->execute(['slug' => $candidato, 'id' => (int) $emp['id']]);
    }

    $pdo->commit();
    echo "Esquema {$driver} pronto.\n";
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, "Falha ao inicializar banco ({$driver}): {$e->getMessage()}\n");
    exit(1);
}
