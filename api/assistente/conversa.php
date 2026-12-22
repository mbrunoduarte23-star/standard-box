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

$body = request_json();
$mensagem = texto($body['mensagem'] ?? '', 500);
if ($mensagem === '') {
    json_response(['ok' => false, 'mensagem' => 'Envie uma mensagem para o assistente.'], 422);
}

$empresaId = (int) ($_SERVER['HTTP_X_BOX_EMPRESA_ID'] ?? $body['empresa_id'] ?? getenv('BOX_ASSISTENTE_EMPRESA_ID') ?: 0);
if ($empresaId <= 0) {
    json_response(['ok' => false, 'mensagem' => 'Empresa do assistente não configurada.'], 503);
}

$contexto = is_array($body['contexto'] ?? null) ? $body['contexto'] : [];
$telefone = texto($body['telefone'] ?? '', 40);

$resultado = assistente_processar_mensagem(box_db(), $empresaId, $mensagem, $contexto, [], null, $telefone);
json_response($resultado);
