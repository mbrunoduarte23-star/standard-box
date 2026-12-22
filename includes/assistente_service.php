<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/conexao.php';

function assistente_normalizar(string $texto): string
{
    $texto = mb_strtolower(trim($texto), 'UTF-8');
    $normalizado = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $texto);
    return trim(preg_replace('/[^a-z0-9\s_-]/', ' ', ($normalizado !== false ? $normalizado : $texto)) ?: '');
}

function assistente_tokens(string $texto): array
{
    $ignoradas = [
        'a', 'ao', 'aos', 'as', 'com', 'da', 'das', 'de', 'do', 'dos', 'e', 'em', 'eu', 'me',
        'na', 'nas', 'no', 'nos', 'o', 'os', 'para', 'por', 'que', 'tem', 'tenho', 'um', 'uma',
        'voce', 'voces', 'qual', 'quanto', 'quero', 'preciso', 'ola', 'oi', 'bom', 'dia', 'boa',
        'tarde', 'noite', 'por', 'favor', 'manda', 'enviar', 'envia', 'ver', 'mostrar', 'mostra',
        'foto', 'fotos', 'imagem', 'imagens', 'preco', 'valor', 'custa', 'estoque', 'disponivel',
        'esse', 'essa', 'este', 'esta', 'dele', 'dela', 'desse', 'dessa', 'produto', 'produtos',
    ];
    $tamanhosCurtos = ['p', 'm', 'g', 'pp', 'gg', 'xg', 'xl', 'xs', 's', 'l'];
    $tokens = preg_split('/\s+/', assistente_normalizar($texto), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $filtrados = [];
    foreach ($tokens as $token) {
        if (in_array($token, $ignoradas, true)) {
            continue;
        }
        // Mantém tokens >= 3 chars OU tamanhos (P/M/G/GG) OU unidades numéricas (1L, 2L, 50, etc.)
        if (strlen($token) >= 3 || in_array($token, $tamanhosCurtos, true) || preg_match('/^\d+[a-z]{0,3}$/', $token)) {
            $filtrados[] = $token;
        }
    }
    return array_values(array_unique($filtrados));
}

function assistente_dinheiro(float $valor): string
{
    return 'R$ ' . number_format($valor, 2, ',', '.');
}

function assistente_url_publica(string $url): string
{
    if ($url === '' || preg_match('#^https?://#i', $url)) {
        return $url;
    }
    $base = rtrim((string) (getenv('BOX_PUBLIC_URL') ?: ''), '/');
    if ($base !== '') {
        return $base . '/' . ltrim($url, '/');
    }
    $https = (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off')
        || str_contains(strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')), 'https');
    $scheme = $https ? 'https' : 'http';
    return $scheme . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . '/' . ltrim($url, '/');
}

function assistente_expirar_reservas(PDO $pdo, int $empresaId): void
{
    $agora = date('Y-m-d H:i:s');
    $pdo->prepare("UPDATE reservas_estoque SET status='expirada' WHERE empresa_id=:empresa_id AND status='ativa' AND expira_em < :agora")
        ->execute(['empresa_id' => $empresaId, 'agora' => $agora]);
}

function assistente_carregar_imagens_lote(PDO $pdo, array $produtoIds): array
{
    if (!$produtoIds) {
        return [];
    }
    $ids = array_values(array_unique(array_map('intval', $produtoIds)));
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $pdo->prepare("SELECT produto_id, url, ordem, principal FROM produto_imagens WHERE produto_id IN ({$placeholders}) ORDER BY principal DESC, ordem ASC, id ASC");
    $stmt->execute($ids);
    $mapa = [];
    foreach ($stmt->fetchAll() as $img) {
        $pid = (int) $img['produto_id'];
        $mapa[$pid][] = [
            'url' => assistente_url_publica((string) $img['url']),
            'ordem' => (int) $img['ordem'],
            'principal' => (bool) $img['principal'],
        ];
    }
    return $mapa;
}

function assistente_reservas_ativas_por_produto(PDO $pdo, int $empresaId, array $produtoIds): array
{
    if (!$produtoIds) {
        return [];
    }
    assistente_expirar_reservas($pdo, $empresaId);
    $ids = array_values(array_unique(array_map('intval', $produtoIds)));
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $pdo->prepare(
        "SELECT produto_id, COALESCE(SUM(quantidade), 0) AS reservado
         FROM reservas_estoque
         WHERE empresa_id = ? AND status = 'ativa' AND produto_id IN ({$placeholders})
         GROUP BY produto_id"
    );
    $stmt->execute(array_merge([$empresaId], $ids));
    $mapa = [];
    foreach ($stmt->fetchAll() as $row) {
        $mapa[(int) $row['produto_id']] = (float) $row['reservado'];
    }
    return $mapa;
}

function assistente_produto_publico(array $produto, array $imagens, float $reservado = 0.0): array
{
    $estoqueTotal = (float) $produto['estoque_atual'];
    $estoqueDisponivel = max(0.0, round($estoqueTotal - $reservado, 3));
    return [
        'id' => (int) $produto['id'],
        'codigo' => (string) $produto['codigo'],
        'nome' => (string) $produto['nome'],
        'marca' => (string) ($produto['marca'] ?? ''),
        'categoria' => (string) ($produto['categoria'] ?? ''),
        'preco' => (float) $produto['preco_venda'],
        'preco_formatado' => assistente_dinheiro((float) $produto['preco_venda']),
        'estoque' => $estoqueDisponivel,
        'estoque_total' => $estoqueTotal,
        'reservado' => $reservado,
        'unidade' => (string) ($produto['unidade'] ?: 'un'),
        'disponivel' => $estoqueDisponivel > 0,
        'descricao' => (string) ($produto['descricao'] ?? ''),
        'beneficios' => (string) ($produto['beneficios'] ?? ''),
        'imagens' => $imagens,
    ];
}

function assistente_fonetico(string $palavra): string
{
    $p = assistente_normalizar($palavra);
    $p = str_replace(['sh', 'ch'], 'x', $p);
    $p = str_replace('ph', 'f', $p);
    $p = str_replace(['oo', 'ou'], 'u', $p);
    $p = preg_replace('/c(?=[ei])/', 's', $p) ?: $p;
    $p = str_replace(['z', 'ç'], 's', $p);
    $p = str_replace(['w', 'y'], ['v', 'i'], $p);
    $p = preg_replace('/([a-z])\1+/', '$1', $p) ?: $p;
    return $p;
}

function assistente_buscar_produtos(PDO $pdo, int $empresaId, string $busca = '', string $codigo = '', int $limite = 10): array
{
    $limite = max(1, min(20, $limite));
    if ($codigo !== '') {
        $stmt = $pdo->prepare(
            'SELECT id, codigo, nome, marca, categoria, preco_venda, estoque_atual, estoque_minimo, unidade, descricao, beneficios
             FROM produtos WHERE empresa_id=:empresa_id AND ativo=1 AND LOWER(codigo)=LOWER(:codigo) LIMIT 1'
        );
        $stmt->execute(['empresa_id' => $empresaId, 'codigo' => $codigo]);
        $encontrados = $stmt->fetchAll();
    } else {
        // Sem LIMIT 100 arbitrário: carrega catálogo ativo completo da empresa para ranqueamento preciso + tolerância a erros de digitação
        $stmt = $pdo->prepare(
            'SELECT id, codigo, nome, marca, categoria, preco_venda, estoque_atual, estoque_minimo, unidade, descricao, beneficios
             FROM produtos WHERE empresa_id=:empresa_id AND ativo=1 ORDER BY nome'
        );
        $stmt->execute(['empresa_id' => $empresaId]);
        $todos = $stmt->fetchAll();

        if ($busca === '') {
            $encontrados = array_slice($todos, 0, $limite);
        } else {
            $buscaNorm = assistente_normalizar($busca);
            $tokens = assistente_tokens($busca);
            $pontuados = [];

            foreach ($todos as $p) {
                $codNorm = assistente_normalizar((string) $p['codigo']);
                $nomeNorm = assistente_normalizar((string) $p['nome']);
                $marcaNorm = assistente_normalizar((string) ($p['marca'] ?? ''));
                $catNorm = assistente_normalizar((string) ($p['categoria'] ?? ''));
                $textoCompleto = trim("{$codNorm} {$nomeNorm} {$marcaNorm} {$catNorm}");
                $palavrasProd = preg_split('/\s+/', $textoCompleto, -1, PREG_SPLIT_NO_EMPTY) ?: [];

                $score = 0;
                if ($codNorm !== '' && $buscaNorm === $codNorm) {
                    $score += 20;
                }
                if ($buscaNorm !== '' && str_contains($nomeNorm, $buscaNorm)) {
                    $score += 8;
                }

                foreach ($tokens as $tok) {
                    if ($codNorm !== '' && $tok === $codNorm) {
                        $score += 12;
                        continue;
                    }
                    if (strlen($tok) <= 2) {
                        if (in_array($tok, $palavrasProd, true)) {
                            $score += 3;
                        }
                        continue;
                    }
                    if (str_contains($nomeNorm, $tok)) {
                        $score += 4;
                        continue;
                    }
                    if (str_contains($marcaNorm, $tok) || str_contains($catNorm, $tok)) {
                        $score += 2;
                        continue;
                    }
                    // Tolerância fonética e a erros de digitação comuns no WhatsApp (ex.: "xampu" -> "shampoo", "parafuzo" -> "parafuso")
                    if (strlen($tok) >= 4) {
                        $tokFon = assistente_fonetico($tok);
                        $maxDist = strlen($tok) >= 7 ? 2 : 1;
                        foreach ($palavrasProd as $pw) {
                            $pwFon = assistente_fonetico($pw);
                            if (
                                ($tokFon !== '' && $tokFon === $pwFon)
                                || (abs(strlen($pw) - strlen($tok)) <= $maxDist && levenshtein($tok, $pw) <= $maxDist)
                                || (abs(strlen($pwFon) - strlen($tokFon)) <= 1 && levenshtein($tokFon, $pwFon) <= 1)
                            ) {
                                $score += 2;
                                break;
                            }
                        }
                    }
                }
                if ($score > 0) {
                    $pontuados[] = ['score' => $score, 'produto' => $p];
                }
            }

            usort($pontuados, static fn (array $a, array $b): int => $b['score'] <=> $a['score']);
            $encontrados = array_map(static fn (array $item): array => $item['produto'], array_slice($pontuados, 0, $limite));
        }
    }

    if (!$encontrados) {
        return [];
    }

    $ids = array_map(static fn (array $p): int => (int) $p['id'], $encontrados);
    $imagensMapa = assistente_carregar_imagens_lote($pdo, $ids);
    $reservasMapa = assistente_reservas_ativas_por_produto($pdo, $empresaId, $ids);

    $resultados = [];
    foreach ($encontrados as $p) {
        $pid = (int) $p['id'];
        $resultados[] = assistente_produto_publico($p, $imagensMapa[$pid] ?? [], $reservasMapa[$pid] ?? 0.0);
    }
    return $resultados;
}

function assistente_criar_reserva(PDO $pdo, int $empresaId, ?int $conversaId, int $produtoId, string $telefone, float $quantidade = 1.0, int $ttlMinutos = 20): ?array
{
    $ttlMinutos = max(5, min(240, $ttlMinutos));
    $quantidade = max(1.0, $quantidade);
    assistente_expirar_reservas($pdo, $empresaId);

    $pStmt = $pdo->prepare('SELECT id, nome, estoque_atual, unidade, preco_venda FROM produtos WHERE id=:id AND empresa_id=:empresa_id AND ativo=1 LIMIT 1');
    $pStmt->execute(['id' => $produtoId, 'empresa_id' => $empresaId]);
    $produto = $pStmt->fetch();
    if (!$produto) {
        return null;
    }

    $resMapa = assistente_reservas_ativas_por_produto($pdo, $empresaId, [$produtoId]);
    $disponivel = max(0.0, (float) $produto['estoque_atual'] - ($resMapa[$produtoId] ?? 0.0));
    if ($disponivel < $quantidade) {
        return ['ok' => false, 'mensagem' => "No momento temos apenas {$disponivel} {$produto['unidade']} disponível(is) de {$produto['nome']}."];
    }

    $expiraEm = date('Y-m-d H:i:s', time() + ($ttlMinutos * 60));
    $pdo->prepare(
        "INSERT INTO reservas_estoque (empresa_id, conversa_id, produto_id, telefone_cliente, quantidade, status, expira_em)
         VALUES (:empresa_id,:conversa_id,:produto_id,:telefone,:quantidade,'ativa',:expira_em)"
    )->execute([
        'empresa_id' => $empresaId,
        'conversa_id' => $conversaId,
        'produto_id' => $produtoId,
        'telefone' => $telefone !== '' ? $telefone : null,
        'quantidade' => $quantidade,
        'expira_em' => $expiraEm,
    ]);

    return [
        'ok' => true,
        'id' => (int) $pdo->lastInsertId(),
        'produto_id' => $produtoId,
        'produto_nome' => (string) $produto['nome'],
        'quantidade' => $quantidade,
        'expira_em' => $expiraEm,
        'ttl_minutos' => $ttlMinutos,
    ];
}

function assistente_processar_mensagem(PDO $pdo, int $empresaId, string $mensagem, array $contexto = [], array $opcoesCanal = [], ?int $conversaId = null, string $telefone = ''): array
{
    $normalizada = assistente_normalizar($mensagem);
    $saudacoes = ['oi', 'ola', 'bom dia', 'boa tarde', 'boa noite', 'menu', 'inicio', 'voltar ao menu', '#bot'];
    if (in_array($normalizada, $saudacoes, true)) {
        $boasVindas = trim((string) ($opcoesCanal['mensagem_boas_vindas'] ?? ''));
        if ($boasVindas === '') {
            $boasVindas = 'Olá! Sou o assistente virtual da loja. Me diga o nome, marca ou código do produto que você procura para consultar preço, estoque e fotos.';
        }
        return [
            'ok' => true,
            'tipo' => 'boas_vindas',
            'resposta' => $boasVindas,
            'produtos' => [],
            'enviar_imagens' => false,
            'transferir_humano' => false,
            'reserva' => null,
            'contexto' => [],
        ];
    }

    $produtoIdContexto = (int) ($contexto['produto_id'] ?? 0);
    $opcoesAnteriores = is_array($contexto['opcoes'] ?? null) ? $contexto['opcoes'] : [];

    // 1. Intenção de reserva ou fechamento de pedido com produto no contexto
    $querReservar = (bool) preg_match('/\b(reservar|reserva|separa|separar|garantir|quero esse|quero essa|fechar|comprar|finalizar)\b/', $normalizada);
    $querHumano = (bool) preg_match('/\b(humano|atendente|vendedor|vendedora|pessoa|falar com alguem|suporte)\b/', $normalizada);

    if ($querReservar && $produtoIdContexto > 0) {
        $qtdSolicitada = 1.0;
        if (preg_match('/\b(\d+)\s*(un|unid|unidade|unidades|cx|caixas|pc|pecas)?\b/', $normalizada, $mQtd)) {
            $qtdSolicitada = max(1.0, (float) $mQtd[1]);
        }
        $ttl = (int) ($opcoesCanal['reserva_ttl_minutos'] ?? 20);
        $reserva = assistente_criar_reserva($pdo, $empresaId, $conversaId, $produtoIdContexto, $telefone, $qtdSolicitada, $ttl);
        if ($reserva && !empty($reserva['ok'])) {
            $contexto['reserva_id'] = $reserva['id'];
            $msg = "Reservei {$reserva['quantidade']}x {$reserva['produto_nome']} por {$reserva['ttl_minutos']} minutos para você! Já avisei nossa equipe para finalizar o pagamento e entrega.";
            return [
                'ok' => true,
                'tipo' => 'reserva_criada',
                'resposta' => $msg,
                'produtos' => [],
                'enviar_imagens' => false,
                'transferir_humano' => true,
                'reserva' => $reserva,
                'contexto' => $contexto,
            ];
        }
        if ($reserva && empty($reserva['ok'])) {
            return [
                'ok' => true,
                'tipo' => 'estoque_insuficiente',
                'resposta' => $reserva['mensagem'] . ' Vou chamar um atendente para te ajudar.',
                'produtos' => [],
                'enviar_imagens' => false,
                'transferir_humano' => true,
                'reserva' => null,
                'contexto' => $contexto,
            ];
        }
    }

    if ($querHumano || ($querReservar && $produtoIdContexto <= 0)) {
        return [
            'ok' => true,
            'tipo' => 'transferir_humano',
            'resposta' => 'Vou encaminhar seu atendimento agora mesmo para um vendedor da equipe finalizar com você.',
            'produtos' => [],
            'enviar_imagens' => false,
            'transferir_humano' => true,
            'reserva' => null,
            'contexto' => $contexto,
        ];
    }

    $imagemSolicitada = (bool) preg_match('/\b(foto|fotos|imagem|imagens|angulo|angulos|detalhe|detalhes)\b/', $normalizada);
    $produtos = [];

    // 2. Escolha numérica a partir das opções anteriores ("1", "2", "3")
    if ($opcoesAnteriores && preg_match('/^(?:opcao\s*)?([1-5])$/', $normalizada, $mOpt)) {
        $idx = (int) $mOpt[1] - 1;
        if (isset($opcoesAnteriores[$idx]['id'])) {
            $idEscolhido = (int) $opcoesAnteriores[$idx]['id'];
            $pStmt = $pdo->prepare('SELECT id, codigo, nome, marca, categoria, preco_venda, estoque_atual, estoque_minimo, unidade, descricao, beneficios FROM produtos WHERE id=:id AND empresa_id=:empresa_id AND ativo=1 LIMIT 1');
            $pStmt->execute(['id' => $idEscolhido, 'empresa_id' => $empresaId]);
            if ($row = $pStmt->fetch()) {
                $imgs = assistente_carregar_imagens_lote($pdo, [$idEscolhido]);
                $res = assistente_reservas_ativas_por_produto($pdo, $empresaId, [$idEscolhido]);
                $produtos = [assistente_produto_publico($row, $imgs[$idEscolhido] ?? [], $res[$idEscolhido] ?? 0.0)];
            }
        }
    }

    // 3. Busca ativa pelos tokens da mensagem ANTES de travar no contexto anterior (corrige bug de contexto preso!)
    $tokens = assistente_tokens($mensagem);
    if (!$produtos && $tokens) {
        $produtos = assistente_buscar_produtos($pdo, $empresaId, $mensagem, '', 3);
    }

    // 4. Se não houve novo termo de busca (ex.: "manda fotos", "tem estoque?", "qual o preço?"), usa o produto do contexto
    if (!$produtos && $produtoIdContexto > 0) {
        $pStmt = $pdo->prepare('SELECT id, codigo, nome, marca, categoria, preco_venda, estoque_atual, estoque_minimo, unidade, descricao, beneficios FROM produtos WHERE id=:id AND empresa_id=:empresa_id AND ativo=1 LIMIT 1');
        $pStmt->execute(['id' => $produtoIdContexto, 'empresa_id' => $empresaId]);
        if ($row = $pStmt->fetch()) {
            $imgs = assistente_carregar_imagens_lote($pdo, [$produtoIdContexto]);
            $res = assistente_reservas_ativas_por_produto($pdo, $empresaId, [$produtoIdContexto]);
            $produtos = [assistente_produto_publico($row, $imgs[$produtoIdContexto] ?? [], $res[$produtoIdContexto] ?? 0.0)];
        }
    }

    if (!$produtos) {
        return [
            'ok' => true,
            'tipo' => 'nao_encontrado',
            'resposta' => 'Não encontrei esse produto no catálogo. Você pode me informar o nome, marca ou código do item? Se preferir, digite "atendente" para falar com nossa equipe.',
            'produtos' => [],
            'enviar_imagens' => false,
            'transferir_humano' => false,
            'reserva' => null,
            'contexto' => $contexto,
        ];
    }

    if (count($produtos) > 1) {
        $linhas = [];
        $opcoesCtx = [];
        foreach ($produtos as $i => $prod) {
            $num = $i + 1;
            $status = $prod['disponivel'] ? $prod['preco_formatado'] : 'Sem estoque';
            $linhas[] = "{$num}) {$prod['nome']} ({$status})";
            $opcoesCtx[] = ['id' => $prod['id'], 'nome' => $prod['nome']];
        }
        $contexto['opcoes'] = $opcoesCtx;
        unset($contexto['produto_id']);
        return [
            'ok' => true,
            'tipo' => 'opcoes',
            'resposta' => "Encontrei estas opções:\n" . implode("\n", $linhas) . "\nResponda com o número (1, 2 ou 3) ou o nome desejado.",
            'produtos' => $produtos,
            'enviar_imagens' => false,
            'transferir_humano' => false,
            'reserva' => null,
            'contexto' => $contexto,
        ];
    }

    $produto = $produtos[0];
    $disponibilidade = $produto['disponivel']
        ? "Temos {$produto['estoque']} {$produto['unidade']} disponível(is)."
        : 'No momento, esse produto está sem estoque.';
    $resposta = "Encontrei *{$produto['nome']}* por *{$produto['preco_formatado']}*. {$disponibilidade}";
    if ($produto['descricao'] !== '') {
        $resposta .= "\n" . mb_substr($produto['descricao'], 0, 140);
    }
    if ($imagemSolicitada && $produto['imagens']) {
        $resposta .= "\nVou enviar as fotos disponíveis agora.";
    } elseif ($produto['imagens']) {
        $resposta .= "\nDigite *foto* para ver imagens ou *reservar* para garantir o item com um atendente.";
    } elseif ($produto['disponivel']) {
        $resposta .= "\nDigite *reservar* se quiser separar o item e finalizar com um atendente.";
    }

    $contexto['produto_id'] = $produto['id'];
    unset($contexto['opcoes']);

    return [
        'ok' => true,
        'tipo' => 'produto_encontrado',
        'resposta' => $resposta,
        'produtos' => [$produto],
        'enviar_imagens' => $imagemSolicitada,
        'transferir_humano' => false,
        'reserva' => null,
        'contexto' => $contexto,
    ];
}
