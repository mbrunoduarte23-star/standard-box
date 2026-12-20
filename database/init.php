<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/conexao.php';

$schema = file_get_contents(__DIR__ . '/schema.pgsql.sql');
if ($schema === false) {
    throw new RuntimeException('Não foi possível ler o esquema PostgreSQL.');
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
    $pdo->exec('ALTER TABLE produtos ADD COLUMN IF NOT EXISTS lote TEXT');
    $pdo->exec('ALTER TABLE produtos ADD COLUMN IF NOT EXISTS data_vencimento DATE');
    $pdo->exec('ALTER TABLE venda_itens ADD COLUMN IF NOT EXISTS custo_unitario NUMERIC(14,2) NOT NULL DEFAULT 0');
    $pdo->commit();
    echo "Esquema PostgreSQL pronto.\n";
} catch (Throwable $e) {
    $pdo->rollBack();
    fwrite(STDERR, "Falha ao inicializar PostgreSQL: {$e->getMessage()}\n");
    exit(1);
}
