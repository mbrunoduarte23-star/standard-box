<?php
declare(strict_types=1);

define('BOX_SKIP_ORIGIN_CHECK', true);
require_once __DIR__ . '/../_bootstrap.php';
require_once __DIR__ . '/../../includes/assistente_service.php';

function whatsapp_resposta_texto(string $texto, int $status = 200): never
{
    header('Content-Type: text/plain; charset=utf-8');
    http_response_code($status);
    echo $texto;
    exit;
}

function whatsapp_buscar_canal_por_phone(PDO $pdo, string $phoneNumberId): ?array
{
    if ($phoneNumberId !== '') {
        $stmt = $pdo->prepare('SELECT * FROM whatsapp_canais WHERE phone_number_id=:pid AND ativo=1 LIMIT 1');
        $stmt->execute(['pid' => $phoneNumberId]);
        $canal = $stmt->fetch();
        if ($canal) {
            return $canal;
        }
    }
    $envEmpresa = (int) (getenv('BOX_ASSISTENTE_EMPRESA_ID') ?: 0);
    if ($envEmpresa > 0) {
        return [
            'empresa_id' => $envEmpresa,
            'phone_number_id' => (string) (getenv('WHATSAPP_PHONE_NUMBER_ID') ?: ''),
            'access_token' => (string) (getenv('WHATSAPP_ACCESS_TOKEN') ?: ''),
            'verify_token' => (string) (getenv('WHATSAPP_VERIFY_TOKEN') ?: ''),
            'app_secret' => (string) (getenv('WHATSAPP_APP_SECRET') ?: ''),
            'mensagem_boas_vindas' => '',
            'reserva_ttl_minutos' => 20,
        ];
    }
    return null;
}

function whatsapp_requisicao_meta(string $url, string $accessToken, array $payload): array
{
    $contexto = stream_context_create(['http' => [
        'method' => 'POST',
        'header' => "Authorization: Bearer {$accessToken}\r\nContent-Type: application/json\r\n",
        'content' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        'ignore_errors' => true,
        'timeout' => 20,
    ]]);
    $resposta = @file_get_contents($url, false, $contexto);
    $status = (int) (($http_response_header[0] ?? '') ? preg_replace('/^HTTP\/\S+\s+(\d+).*$/', '$1', $http_response_header[0]) : 0);
    $dados = json_decode($resposta ?: '', true);
    return ['status' => $status, 'dados' => is_array($dados) ? $dados : []];
}

function whatsapp_enviar_texto(array $canal, string $destinatario, string $texto): array
{
    $versao = getenv('WHATSAPP_GRAPH_VERSION') ?: 'v23.0';
    $id = rawurlencode((string) ($canal['phone_number_id'] ?? ''));
    $token = (string) ($canal['access_token'] ?? '');
    if ($id === '' || $token === '') {
        return ['status' => 0, 'dados' => []];
    }
    return whatsapp_requisicao_meta("https://graph.facebook.com/{$versao}/{$id}/messages", $token, [
        'messaging_product' => 'whatsapp',
        'to' => $destinatario,
        'type' => 'text',
        'text' => ['preview_url' => false, 'body' => $texto],
    ]);
}

function whatsapp_enviar_imagem(array $canal, string $destinatario, string $url, string $legenda = ''): array
{
    $versao = getenv('WHATSAPP_GRAPH_VERSION') ?: 'v23.0';
    $id = rawurlencode((string) ($canal['phone_number_id'] ?? ''));
    $token = (string) ($canal['access_token'] ?? '');
    if ($id === '' || $token === '') {
        return ['status' => 0, 'dados' => []];
    }
    $imagem = ['link' => $url];
    if ($legenda !== '') {
        $imagem['caption'] = $legenda;
    }
    return whatsapp_requisicao_meta("https://graph.facebook.com/{$versao}/{$id}/messages", $token, [
        'messaging_product' => 'whatsapp',
        'to' => $destinatario,
        'type' => 'image',
        'image' => $imagem,
    ]);
}

$pdo = box_db();

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $modo = (string) ($_GET['hub_mode'] ?? $_GET['hub.mode'] ?? '');
    $token = (string) ($_GET['hub_verify_token'] ?? $_GET['hub.verify_token'] ?? '');
    $desafio = (string) ($_GET['hub_challenge'] ?? $_GET['hub.challenge'] ?? '');

    $tokensValidos = [];
    $envToken = (string) (getenv('WHATSAPP_VERIFY_TOKEN') ?: '');
    if ($envToken !== '') {
        $tokensValidos[] = $envToken;
    }
    try {
        foreach ($pdo->query("SELECT verify_token FROM whatsapp_canais WHERE ativo=1 AND verify_token IS NOT NULL AND verify_token <> ''")->fetchAll() as $row) {
            $tokensValidos[] = (string) $row['verify_token'];
        }
    } catch (Throwable $e) {
    }

    if ($modo === 'subscribe' && $token !== '') {
        foreach ($tokensValidos as $esperado) {
            if (hash_equals($esperado, $token)) {
                whatsapp_resposta_texto($desafio);
            }
        }
    }
    whatsapp_resposta_texto('Token de verificação inválido.', 403);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_response(['ok' => false, 'mensagem' => 'Método não permitido.'], 405);
}

$rawBody = file_get_contents('php://input') ?: '';
$assinatura = (string) ($_SERVER['HTTP_X_HUB_SIGNATURE_256'] ?? '');
$evento = json_decode($rawBody, true);
if (!is_array($evento)) {
    json_response(['ok' => false, 'mensagem' => 'JSON inválido.'], 400);
}

// Identifica canal pelo phone_number_id para validar o app_secret correspondente (multi-tenant)
$primeiroPhoneId = (string) ($evento['entry'][0]['changes'][0]['value']['metadata']['phone_number_id'] ?? '');
$canal = whatsapp_buscar_canal_por_phone($pdo, $primeiroPhoneId);
$segredo = (string) (($canal['app_secret'] ?? '') ?: (getenv('WHATSAPP_APP_SECRET') ?: ''));
if (
    $segredo === ''
    || !preg_match('/^sha256=([a-f0-9]{64})$/i', $assinatura, $partes)
    || !hash_equals(strtolower($partes[1]), hash_hmac('sha256', $rawBody, $segredo))
) {
    whatsapp_resposta_texto('Assinatura inválida.', 403);
}

if (($evento['object'] ?? '') !== 'whatsapp_business_account') {
    json_response(['ok' => true, 'ignorado' => true]);
}
if (!$canal || empty($canal['empresa_id'])) {
    json_response(['ok' => true, 'ignorado' => true, 'motivo' => 'canal_nao_encontrado']);
}

$empresaId = (int) $canal['empresa_id'];
$recursoStmt = $pdo->prepare('SELECT ativo, recurso_whatsapp FROM empresas WHERE id=:id LIMIT 1');
$recursoStmt->execute(['id' => $empresaId]);
$empresaCanal = $recursoStmt->fetch();
if (!$empresaCanal || (int) $empresaCanal['ativo'] !== 1 || (int) ($empresaCanal['recurso_whatsapp'] ?? 1) !== 1) {
    json_response(['ok' => true, 'ignorado' => true, 'motivo' => 'recurso_desativado']);
}
$processadas = 0;
$erros = [];

foreach ($evento['entry'] ?? [] as $entrada) {
    foreach ($entrada['changes'] ?? [] as $mudanca) {
        $valor = $mudanca['value'] ?? [];
        $contatos = [];
        foreach ($valor['contacts'] ?? [] as $c) {
            if (!empty($c['wa_id'])) {
                $contatos[(string) $c['wa_id']] = (string) ($c['profile']['name'] ?? '');
            }
        }

        foreach ($valor['messages'] ?? [] as $mensagem) {
            $tipo = (string) ($mensagem['type'] ?? '');
            $de = texto($mensagem['from'] ?? '', 40);
            $mensagemId = texto($mensagem['id'] ?? '', 200);
            if ($mensagemId !== '') {
                $registro = $pdo->prepare('INSERT INTO whatsapp_eventos (mensagem_id, remetente, payload) VALUES (:id,:remetente,:payload) ON CONFLICT (mensagem_id) DO NOTHING');
                $registro->execute([
                    'id' => $mensagemId,
                    'remetente' => $de,
                    'payload' => json_encode($mensagem, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                ]);
                if ($registro->rowCount() === 0) {
                    continue;
                }
            }

            $texto = '';
            if ($tipo === 'text') {
                $texto = trim((string) ($mensagem['text']['body'] ?? ''));
            } elseif ($tipo === 'button') {
                $texto = trim((string) ($mensagem['button']['text'] ?? ''));
            } elseif ($tipo === 'interactive') {
                $texto = trim((string) ($mensagem['interactive']['button_reply']['title'] ?? $mensagem['interactive']['list_reply']['title'] ?? ''));
            }
            if ($de === '' || $texto === '') {
                continue;
            }

            // Carrega ou cria estado persistente da conversa (memória + controle bot/humano)
            $convStmt = $pdo->prepare('SELECT * FROM whatsapp_conversas WHERE empresa_id=:empresa_id AND telefone=:telefone LIMIT 1');
            $convStmt->execute(['empresa_id' => $empresaId, 'telefone' => $de]);
            $conv = $convStmt->fetch();
            $nomeContato = texto($contatos[$de] ?? ($conv['nome_contato'] ?? ''), 120);

            if (!$conv) {
                $pdo->prepare(
                    "INSERT INTO whatsapp_conversas (empresa_id, telefone, nome_contato, status, contexto, ultima_mensagem)
                     VALUES (:empresa_id,:telefone,:nome,'bot','{}',:msg)"
                )->execute([
                    'empresa_id' => $empresaId,
                    'telefone' => $de,
                    'nome' => $nomeContato,
                    'msg' => $texto,
                ]);
                $conversaId = (int) $pdo->lastInsertId();
                $statusAtual = 'bot';
                $contextoAtual = [];
            } else {
                $conversaId = (int) $conv['id'];
                $statusAtual = (string) $conv['status'];
                $contextoAtual = json_decode((string) ($conv['contexto'] ?? '{}'), true);
                if (!is_array($contextoAtual)) {
                    $contextoAtual = [];
                }
                if ($statusAtual === 'encerrado') {
                    $statusAtual = 'bot';
                    $contextoAtual = [];
                }
            }

            // Se já está com atendente humano, registra a mensagem sem interromper (a menos que o cliente peça #bot)
            $norm = assistente_normalizar($texto);
            if (in_array($statusAtual, ['aguardando_humano', 'em_atendimento'], true) && $norm !== '#bot' && $norm !== 'voltar ao menu') {
                $pdo->prepare('UPDATE whatsapp_conversas SET nome_contato=:nome, ultima_mensagem=:msg, atualizado_em=CURRENT_TIMESTAMP WHERE id=:id')
                    ->execute(['nome' => $nomeContato, 'msg' => $texto, 'id' => $conversaId]);
                $processadas++;
                continue;
            }

            // Chamada interna direta ao serviço PHP (sem loopback HTTP)
            $resposta = assistente_processar_mensagem($pdo, $empresaId, $texto, $contextoAtual, $canal, $conversaId, $de);
            $textoResposta = (string) ($resposta['resposta'] ?? 'Não consegui consultar o catálogo agora. Vou encaminhar seu atendimento para a equipe.');
            $novoStatus = !empty($resposta['transferir_humano']) ? 'aguardando_humano' : 'bot';
            $novoContexto = is_array($resposta['contexto'] ?? null) ? $resposta['contexto'] : [];

            $pdo->prepare(
                'UPDATE whatsapp_conversas
                 SET nome_contato=:nome, status=:status, contexto=:contexto, ultima_mensagem=:msg, ultima_resposta=:resp, atualizado_em=CURRENT_TIMESTAMP
                 WHERE id=:id'
            )->execute([
                'nome' => $nomeContato,
                'status' => $novoStatus,
                'contexto' => json_encode($novoContexto, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'msg' => $texto,
                'resp' => $textoResposta,
                'id' => $conversaId,
            ]);

            if (!empty($canal['phone_number_id']) && !empty($canal['access_token'])) {
                $envio = whatsapp_enviar_texto($canal, $de, $textoResposta);
                if (($envio['status'] ?? 0) < 200 || ($envio['status'] ?? 0) >= 300) {
                    $erros[] = 'falha ao enviar texto';
                }
                if (!empty($resposta['enviar_imagens']) && !empty($resposta['produtos'][0]['imagens'])) {
                    $imagensEnviar = array_slice($resposta['produtos'][0]['imagens'], 0, 3);
                    foreach ($imagensEnviar as $idxImg => $imagem) {
                        if (empty($imagem['url'])) {
                            continue;
                        }
                        $legenda = $idxImg === 0 ? ($resposta['produtos'][0]['nome'] . ' · ' . $resposta['produtos'][0]['preco_formatado']) : '';
                        $envioImagem = whatsapp_enviar_imagem($canal, $de, (string) $imagem['url'], $legenda);
                        if (($envioImagem['status'] ?? 0) < 200 || ($envioImagem['status'] ?? 0) >= 300) {
                            $erros[] = 'falha ao enviar imagem';
                        }
                    }
                }
            }
            $processadas++;
        }
    }
}

json_response(['ok' => true, 'processadas' => $processadas, 'erros' => $erros]);
