<?php
declare(strict_types=1);
require_once __DIR__ . '/../_bootstrap.php';

function whatsapp_resposta_texto(string $texto, int $status = 200): never
{
    header('Content-Type: text/plain; charset=utf-8');
    http_response_code($status);
    echo $texto;
    exit;
}

function whatsapp_verificar_configuracao(): bool
{
    return (getenv('WHATSAPP_VERIFY_TOKEN') ?: '') !== ''
        && (getenv('WHATSAPP_ACCESS_TOKEN') ?: '') !== ''
        && (getenv('WHATSAPP_PHONE_NUMBER_ID') ?: '') !== '';
}

function whatsapp_requisicao_meta(string $url, array $payload): array
{
    $contexto = stream_context_create(['http' => [
        'method' => 'POST',
        'header' => "Authorization: Bearer " . getenv('WHATSAPP_ACCESS_TOKEN') . "\r\nContent-Type: application/json\r\n",
        'content' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        'ignore_errors' => true,
        'timeout' => 20,
    ]]);
    $resposta = file_get_contents($url, false, $contexto);
    $status = (int) (($http_response_header[0] ?? '') ? preg_replace('/^HTTP\/\S+\s+(\d+).*$/', '$1', $http_response_header[0]) : 0);
    $dados = json_decode($resposta ?: '', true);
    return ['status' => $status, 'dados' => is_array($dados) ? $dados : []];
}

function whatsapp_enviar_texto(string $destinatario, string $texto): array
{
    $versao = getenv('WHATSAPP_GRAPH_VERSION') ?: 'v23.0';
    $id = rawurlencode((string) getenv('WHATSAPP_PHONE_NUMBER_ID'));
    return whatsapp_requisicao_meta("https://graph.facebook.com/{$versao}/{$id}/messages", [
        'messaging_product' => 'whatsapp',
        'to' => $destinatario,
        'type' => 'text',
        'text' => ['preview_url' => false, 'body' => $texto],
    ]);
}

function whatsapp_enviar_imagem(string $destinatario, string $url, string $legenda = ''): array
{
    $versao = getenv('WHATSAPP_GRAPH_VERSION') ?: 'v23.0';
    $id = rawurlencode((string) getenv('WHATSAPP_PHONE_NUMBER_ID'));
    $imagem = ['link' => $url];
    if ($legenda !== '') $imagem['caption'] = $legenda;
    return whatsapp_requisicao_meta("https://graph.facebook.com/{$versao}/{$id}/messages", [
        'messaging_product' => 'whatsapp',
        'to' => $destinatario,
        'type' => 'image',
        'image' => $imagem,
    ]);
}

function whatsapp_consultar_conversa(string $mensagem, array $contexto): array
{
    $base = rtrim((string) (getenv('BOX_PUBLIC_URL') ?: ''), '/');
    $url = $base . '/api/assistente/conversa.php';
    $payload = json_encode(['mensagem' => $mensagem, 'contexto' => $contexto], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $context = stream_context_create(['http' => [
        'method' => 'POST',
        'header' => "X-Box-Assistant-Key: " . getenv('BOX_ASSISTENTE_API_KEY') . "\r\nContent-Type: application/json\r\n",
        'content' => $payload,
        'ignore_errors' => true,
        'timeout' => 15,
    ]]);
    $resposta = file_get_contents($url, false, $context);
    $dados = json_decode($resposta ?: '', true);
    return is_array($dados) ? $dados : ['ok' => false];
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $modo = $_GET['hub_mode'] ?? $_GET['hub.mode'] ?? '';
    $token = $_GET['hub_verify_token'] ?? $_GET['hub.verify_token'] ?? '';
    $desafio = $_GET['hub_challenge'] ?? $_GET['hub.challenge'] ?? '';
    $esperado = (string) (getenv('WHATSAPP_VERIFY_TOKEN') ?: '');
    if ($modo === 'subscribe' && $esperado !== '' && hash_equals($esperado, (string) $token)) {
        whatsapp_resposta_texto((string) $desafio);
    }
    whatsapp_resposta_texto('Token de verificação inválido.', 403);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_response(['ok' => false, 'mensagem' => 'Método não permitido.'], 405);
}

$rawBody = file_get_contents('php://input') ?: '';
$assinatura = $_SERVER['HTTP_X_HUB_SIGNATURE_256'] ?? '';
$segredo = getenv('WHATSAPP_APP_SECRET') ?: '';
if ($segredo === '' || !preg_match('/^sha256=([a-f0-9]{64})$/i', $assinatura, $partes) || !hash_equals(strtolower($partes[1]), hash_hmac('sha256', $rawBody, $segredo))) {
    whatsapp_resposta_texto('Assinatura inválida.', 403);
}
$evento = json_decode($rawBody, true);
if (!is_array($evento)) json_response(['ok' => false, 'mensagem' => 'JSON inválido.'], 400);
if (($evento['object'] ?? '') !== 'whatsapp_business_account') {
    json_response(['ok' => true, 'ignorado' => true]);
}

$processadas = 0;
$erros = [];
foreach ($evento['entry'] ?? [] as $entrada) {
    foreach ($entrada['changes'] ?? [] as $mudanca) {
        $valor = $mudanca['value'] ?? [];
        foreach ($valor['messages'] ?? [] as $mensagem) {
            $tipo = (string) ($mensagem['type'] ?? '');
            $de = (string) ($mensagem['from'] ?? '');
            $mensagemId = texto($mensagem['id'] ?? '', 200);
            if ($mensagemId !== '') {
                $registro = box_db()->prepare('INSERT INTO whatsapp_eventos (mensagem_id, remetente, payload) VALUES (:id,:remetente,:payload) ON CONFLICT (mensagem_id) DO NOTHING');
                $registro->execute(['id'=>$mensagemId, 'remetente'=>$de, 'payload'=>json_encode($mensagem, JSON_UNESCAPED_UNICODE)]);
                if ($registro->rowCount() === 0) continue;
            }
            $texto = $tipo === 'text' ? trim((string) ($mensagem['text']['body'] ?? '')) : '';
            if ($de === '' || $texto === '') continue;
            $resposta = whatsapp_consultar_conversa($texto, []);
            $textoResposta = (string) ($resposta['resposta'] ?? 'Não consegui consultar o catálogo agora. Vou encaminhar seu atendimento para a equipe.');
            if (whatsapp_verificar_configuracao()) {
                $envio = whatsapp_enviar_texto($de, $textoResposta);
                if (($envio['status'] ?? 0) < 200 || ($envio['status'] ?? 0) >= 300) $erros[] = 'falha ao enviar texto';
                if (!empty($resposta['enviar_imagens']) && !empty($resposta['produtos'][0]['imagens'][0]['url'])) {
                    $imagem = $resposta['produtos'][0]['imagens'][0];
                    $envioImagem = whatsapp_enviar_imagem($de, $imagem['url']);
                    if (($envioImagem['status'] ?? 0) < 200 || ($envioImagem['status'] ?? 0) >= 300) $erros[] = 'falha ao enviar imagem';
                }
            }
            $processadas++;
        }
    }
}

json_response(['ok' => true, 'processadas' => $processadas, 'erros' => $erros]);
