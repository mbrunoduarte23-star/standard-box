<?php
declare(strict_types=1);

/**
 * Trilha de auditoria da plataforma (ações dos operadores), com filtros.
 */

require_once __DIR__ . '/_bootstrap.php';

$op = exigir_operador();
$pdo = box_db();

$where = [];
$params = [];
$empresaId = (int) ($_GET['empresa_id'] ?? 0);
if ($empresaId > 0) {
    $where[] = 'e.empresa_id = :empresa_id';
    $params['empresa_id'] = $empresaId;
}
$operadorId = (int) ($_GET['operador_id'] ?? 0);
if ($operadorId > 0) {
    $where[] = 'e.operador_id = :operador_id';
    $params['operador_id'] = $operadorId;
}
$acao = strtoupper(texto($_GET['acao'] ?? '', 60));
if ($acao !== '') {
    $where[] = 'UPPER(e.acao) LIKE :acao';
    $params['acao'] = '%' . $acao . '%';
}
$limite = max(10, min(500, (int) ($_GET['limite'] ?? 200)));

$sql = 'SELECT e.id, e.acao, e.detalhes, e.criado_em, e.empresa_id, emp.nome AS empresa_nome, o.nome AS operador_nome
        FROM plataforma_eventos e
        LEFT JOIN empresas emp ON emp.id = e.empresa_id
        LEFT JOIN plataforma_operadores o ON o.id = e.operador_id';
if ($where) {
    $sql .= ' WHERE ' . implode(' AND ', $where);
}
$sql .= " ORDER BY e.criado_em DESC, e.id DESC LIMIT {$limite}";
$stmt = $pdo->prepare($sql);
$stmt->execute($params);

json_response(['ok' => true, 'eventos' => $stmt->fetchAll()]);
