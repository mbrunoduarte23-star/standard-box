<?php
declare(strict_types=1);

define('BOX_SKIP_ORIGIN_CHECK', true);
require_once __DIR__ . '/../_bootstrap.php';
require_once __DIR__ . '/../../includes/assistente_service.php';

$configurada = (string) (getenv('BOX_ASSISTENTE_API_KEY') ?: '');
$informada = (string) ($_SERVER['HTTP_X_BOX_ASSISTANT_KEY'] ?? '');
if ($configurada === '' || $informada === '' || !hash_equals($configurada, $informada)) {
    json_response(['ok' => false, 'mensagem' => 'Chave da API do assistente inválida.'], 401);
}

$empresaId = (int) ($_SERVER['HTTP_X_BOX_EMPRESA_ID'] ?? $_GET['empresa_id'] ?? getenv('BOX_ASSISTENTE_EMPRESA_ID') ?: 0);
if ($empresaId <= 0) {
    json_response(['ok' => false, 'mensagem' => 'Empresa do assistente não configurada.'], 503);
}

$busca = texto($_GET['q'] ?? $_GET['busca'] ?? '', 120);
$codigo = texto($_GET['codigo'] ?? '', 80);
$limite = max(1, min(20, (int) ($_GET['limite'] ?? 10)));

$resultados = assistente_buscar_produtos(box_db(), $empresaId, $busca, $codigo, $limite);

json_response([
    'ok' => true,
    'empresa_id' => $empresaId,
    'consulta' => $codigo !== '' ? $codigo : $busca,
    'quantidade' => count($resultados),
    'produtos' => $resultados,
]);
