<?php
declare(strict_types=1);
require_once __DIR__ . '/../_bootstrap.php';

function conversa_autorizada(): void
{
    $configurada = (string) (getenv('BOX_ASSISTENTE_API_KEY') ?: '');
    $informada = (string) ($_SERVER['HTTP_X_BOX_ASSISTANT_KEY'] ?? '');
    if ($configurada === '' || $informada === '' || !hash_equals($configurada, $informada)) {
        json_response(['ok' => false, 'mensagem' => 'Chave da API do assistente inválida.'], 401);
    }
}

function conversa_normalizar(string $texto): string
{
    $texto = mb_strtolower(trim($texto), 'UTF-8');
    $normalizado = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $texto);
    return preg_replace('/[^a-z0-9\s_-]/', ' ', $normalizado ?: $texto) ?: '';
}

function conversa_tokens(string $texto): array
{
    $ignoradas = ['a', 'ao', 'aos', 'as', 'com', 'da', 'das', 'de', 'do', 'dos', 'e', 'em', 'eu', 'me', 'na', 'nas', 'no', 'nos', 'o', 'os', 'para', 'por', 'que', 'tem', 'tenho', 'um', 'uma', 'voce', 'voces', 'qual', 'quanto', 'quero', 'preciso'];
    $tokens = preg_split('/\s+/', conversa_normalizar($texto), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    return array_values(array_filter($tokens, static fn (string $token): bool => strlen($token) >= 3 && !in_array($token, $ignoradas, true)));
}

function conversa_dinheiro(float $valor): string
{
    return 'R$ ' . number_format($valor, 2, ',', '.');
}

function conversa_imagens(PDO $pdo, int $produtoId): array
{
    $stmt = $pdo->prepare('SELECT url, ordem, principal FROM produto_imagens WHERE produto_id=:produto_id ORDER BY principal DESC, ordem ASC, id ASC');
    $stmt->execute(['produto_id' => $produtoId]);
    $base = rtrim((string) (getenv('BOX_PUBLIC_URL') ?: ''), '/');
    return array_map(static function (array $imagem) use ($base): array {
        $url = (string) $imagem['url'];
        if ($base !== '' && $url !== '' && !preg_match('#^https?://#i', $url)) $url = $base . '/' . ltrim($url, '/');
        return ['url' => $url, 'ordem' => (int) $imagem['ordem'], 'principal' => (bool) $imagem['principal']];
    }, $stmt->fetchAll());
}

function conversa_produto_publico(array $produto, array $imagens): array
{
    $estoque = (float) $produto['estoque_atual'];
    return [
        'id' => (int) $produto['id'],
        'codigo' => $produto['codigo'],
        'nome' => $produto['nome'],
        'marca' => $produto['marca'],
        'categoria' => $produto['categoria'],
        'preco' => (float) $produto['preco_venda'],
        'preco_formatado' => conversa_dinheiro((float) $produto['preco_venda']),
        'estoque' => $estoque,
        'unidade' => $produto['unidade'],
        'disponivel' => $estoque > 0,
        'descricao' => $produto['descricao'],
        'beneficios' => $produto['beneficios'],
        'imagens' => $imagens,
    ];
}

conversa_autorizada();
$body = request_json();
$mensagem = texto($body['mensagem'] ?? '', 500);
if ($mensagem === '') json_response(['ok' => false, 'mensagem' => 'Envie uma mensagem para o assistente.'], 422);

$pdo = box_db();
$empresaId = (int) (getenv('BOX_ASSISTENTE_EMPRESA_ID') ?: 0);
if ($empresaId <= 0) json_response(['ok' => false, 'mensagem' => 'Empresa do assistente não configurada.'], 503);

$normalizada = conversa_normalizar($mensagem);
$contexto = is_array($body['contexto'] ?? null) ? $body['contexto'] : [];
$palavrasHumano = ['humano', 'atendente', 'vendedor', 'pessoa', 'comprar', 'finalizar', 'fechar pedido'];
foreach ($palavrasHumano as $palavra) {
    if (str_contains($normalizada, $palavra)) {
        json_response([
            'ok' => true,
            'tipo' => 'transferir_humano',
            'resposta' => 'Vou encaminhar seu atendimento para uma pessoa da equipe finalizar a compra.',
            'transferir_humano' => true,
            'contexto' => $contexto,
        ]);
    }
}

$imagemSolicitada = (bool) preg_match('/\b(foto|fotos|imagem|imagens|angulo|angulos|detalhe)\b/', $normalizada);
$tokens = conversa_tokens($mensagem);
$produtoIdContexto = (int) ($contexto['produto_id'] ?? 0);
$produtos = [];
if ($produtoIdContexto > 0) {
    $stmt = $pdo->prepare('SELECT id, codigo, nome, marca, categoria, preco_venda, estoque_atual, unidade, descricao, beneficios FROM produtos WHERE id=:id AND empresa_id=:empresa_id AND ativo=1');
    $stmt->execute(['id' => $produtoIdContexto, 'empresa_id' => $empresaId]);
    if ($produto = $stmt->fetch()) $produtos[] = $produto;
}
if (!$produtos && $tokens) {
    $stmt = $pdo->prepare('SELECT id, codigo, nome, marca, categoria, preco_venda, estoque_atual, unidade, descricao, beneficios FROM produtos WHERE empresa_id=:empresa_id AND ativo=1 ORDER BY nome LIMIT 100');
    $stmt->execute(['empresa_id' => $empresaId]);
    $candidatos = $stmt->fetchAll();
    $pontuados = [];
    foreach ($candidatos as $produto) {
        $textoProduto = conversa_normalizar(implode(' ', [(string) $produto['codigo'], (string) $produto['nome'], (string) $produto['marca'], (string) $produto['categoria']]));
        $score = 0;
        foreach ($tokens as $token) {
            if (str_contains($textoProduto, $token)) $score += str_contains(conversa_normalizar((string) $produto['nome']), $token) ? 3 : 1;
        }
        if ($score > 0) $pontuados[] = ['score' => $score, 'produto' => $produto];
    }
    usort($pontuados, static fn (array $a, array $b): int => $b['score'] <=> $a['score']);
    $produtos = array_map(static fn (array $item): array => $item['produto'], array_slice($pontuados, 0, 3));
}

if (!$produtos) {
    json_response([
        'ok' => true,
        'tipo' => 'nao_encontrado',
        'resposta' => 'Não encontrei esse produto no estoque. Você pode me informar o nome, código ou marca do produto?',
        'produtos' => [],
        'transferir_humano' => false,
        'contexto' => $contexto,
    ]);
}

$resultados = [];
foreach ($produtos as $produto) {
    $imagens = conversa_imagens($pdo, (int) $produto['id']);
    $resultados[] = conversa_produto_publico($produto, $imagens);
}

if (count($resultados) > 1) {
    $nomes = implode(', ', array_map(static fn (array $produto): string => $produto['nome'], $resultados));
    $resposta = "Encontrei estas opções: {$nomes}. Qual delas você deseja consultar?";
    $tipo = 'opcoes';
} else {
    $produto = $resultados[0];
    $disponibilidade = $produto['disponivel'] ? "Temos {$produto['estoque']} {$produto['unidade']} disponível(is)." : 'No momento, esse produto está sem estoque.';
    $resposta = "Encontrei {$produto['nome']} por {$produto['preco_formatado']}. {$disponibilidade}";
    if ($imagemSolicitada && $produto['imagens']) $resposta .= ' Vou enviar as imagens disponíveis.';
    elseif ($produto['imagens']) $resposta .= ' Se quiser, posso enviar fotos do produto.';
    $tipo = 'produto_encontrado';
    $contexto['produto_id'] = $produto['id'];
}

json_response([
    'ok' => true,
    'tipo' => $tipo,
    'resposta' => $resposta,
    'produtos' => $resultados,
    'enviar_imagens' => $imagemSolicitada,
    'transferir_humano' => false,
    'contexto' => $contexto,
]);
