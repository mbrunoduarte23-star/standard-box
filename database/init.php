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
    if ($driver === 'sqlite') {
        // Migração incremental para bancos SQLite já existentes (SQLite não tem ADD COLUMN IF NOT EXISTS)
        $colunasNovas = [
            'empresas' => [
                'responsavel_nome' => 'TEXT',
                'limite_usuarios' => 'INTEGER NOT NULL DEFAULT 0',
                'limite_produtos' => 'INTEGER NOT NULL DEFAULT 0',
                'recurso_whatsapp' => 'INTEGER NOT NULL DEFAULT 1',
                'recurso_importacao' => 'INTEGER NOT NULL DEFAULT 1',
                'aviso_cliente' => 'TEXT',
                'motivo_suspensao' => 'TEXT',
                'suspensa_em' => 'TEXT',
                'dia_vencimento' => 'INTEGER NOT NULL DEFAULT 10',
            ],
            'plataforma_faturas' => [
                'forma_pagamento' => 'TEXT',
            ],
        ];
        foreach ($colunasNovas as $tabela => $colunas) {
            $existe = $pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name=" . $pdo->quote($tabela))->fetch();
            if (!$existe) {
                continue;
            }
            $atuais = array_column($pdo->query("PRAGMA table_info({$tabela})")->fetchAll(), 'name');
            foreach ($colunas as $coluna => $definicao) {
                if (!in_array($coluna, $atuais, true)) {
                    $pdo->exec("ALTER TABLE {$tabela} ADD COLUMN {$coluna} {$definicao}");
                }
            }
        }
    }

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
