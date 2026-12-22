<?php
declare(strict_types=1);

require_once __DIR__ . '/_bootstrap.php';

$usuario = exigir_login();
$pdo = box_db();
$empresaId = empresa_id_autorizada($usuario, $_GET['empresa_id'] ?? null);
$method = $_SERVER['REQUEST_METHOD'];

if ($method === 'GET') {
    $id = isset($_GET['id']) ? (int) $_GET['id'] : 0;
    $busca = texto($_GET['busca'] ?? '', 120);
    $incluirInativos = !empty($_GET['incluir_inativos']) && ($usuario['perfil'] ?? '') === 'gestor';

    $sql = 'SELECT p.*
            FROM produtos p
            WHERE p.empresa_id = :empresa_id' . ($incluirInativos ? '' : ' AND p.ativo = 1');
    $params = ['empresa_id' => $empresaId];
    if ($id > 0) {
        $sql .= ' AND p.id = :id';
        $params['id'] = $id;
    }
    if ($busca !== '') {
        $termo = '%' . mb_strtolower($busca, 'UTF-8') . '%';
        $sql .= ' AND (LOWER(p.nome) LIKE :b1 OR LOWER(p.codigo) LIKE :b2 OR LOWER(COALESCE(p.marca, \'\')) LIKE :b3 OR LOWER(COALESCE(p.categoria, \'\')) LIKE :b4)';
        $params['b1'] = $termo;
        $params['b2'] = $termo;
        $params['b3'] = $termo;
        $params['b4'] = $termo;
    }
    $sql .= ' ORDER BY p.nome';

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $produtos = $stmt->fetchAll();

    // Carrega todas as imagens em uma única consulta (elimina N+1)
    $imagensPorProduto = [];
    if ($produtos) {
        $ids = array_map(static fn (array $p): int => (int) $p['id'], $produtos);
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $imgStmt = $pdo->prepare("SELECT id, produto_id, url, ordem, principal, criado_em FROM produto_imagens WHERE produto_id IN ({$placeholders}) ORDER BY principal DESC, ordem ASC, id ASC");
        $imgStmt->execute($ids);
        foreach ($imgStmt->fetchAll() as $imagem) {
            $pid = (int) $imagem['produto_id'];
            $imagensPorProduto[$pid][] = [
                'id' => (int) $imagem['id'],
                'produto_id' => $pid,
                'url' => (string) $imagem['url'],
                'ordem' => (int) $imagem['ordem'],
                'principal' => (int) $imagem['principal'],
                'criado_em' => $imagem['criado_em'] ?? null,
            ];
        }
    }

    foreach ($produtos as &$produto) {
        $pid = (int) $produto['id'];
        $imgs = $imagensPorProduto[$pid] ?? [];
        $principalUrl = null;
        foreach ($imgs as $im) {
            if ($im['principal'] === 1) {
                $principalUrl = $im['url'];
                break;
            }
        }
        if ($principalUrl === null && isset($imgs[0])) {
            $principalUrl = $imgs[0]['url'];
        }
        $produto['id'] = $pid;
        $produto['empresa_id'] = (int) $produto['empresa_id'];
        $produto['ativo'] = (int) $produto['ativo'];
        $produto['preco_custo'] = (float) $produto['preco_custo'];
        $produto['preco_venda'] = (float) $produto['preco_venda'];
        $produto['estoque_atual'] = (float) $produto['estoque_atual'];
        $produto['estoque_minimo'] = (float) $produto['estoque_minimo'];
        $produto['lote'] = (string) ($produto['lote'] ?? '');
        $produto['data_vencimento'] = $produto['data_vencimento'] ?: null;
        $produto['imagem_principal_url'] = $principalUrl;
        $produto['imagens'] = $imgs;
    }
    unset($produto);
    json_response(['ok' => true, 'produtos' => $produtos]);
}

if ($method === 'POST') {
    exigir_gestor();
    $body = request_json();
    $empresaId = empresa_id_autorizada($usuario, $body['empresa_id'] ?? $_GET['empresa_id'] ?? null);
    $acao = texto($body['acao'] ?? '', 40);

    // Renomeação em massa atômica de marca ou categoria
    if ($acao === 'renomear_classificacao') {
        $campo = texto($body['campo'] ?? '', 20);
        $antigo = texto($body['antigo'] ?? '', 120);
        $novo = texto($body['novo'] ?? '', 120);
        if (!in_array($campo, ['marca', 'categoria'], true) || $antigo === '' || $novo === '' || $antigo === $novo) {
            json_response(['ok' => false, 'mensagem' => 'Informe campo, valor atual e novo valor válidos.'], 422);
        }
        $sql = $campo === 'marca'
            ? 'UPDATE produtos SET marca=:novo, atualizado_em=CURRENT_TIMESTAMP WHERE empresa_id=:empresa_id AND marca=:antigo'
            : 'UPDATE produtos SET categoria=:novo, atualizado_em=CURRENT_TIMESTAMP WHERE empresa_id=:empresa_id AND categoria=:antigo';
        $stmt = $pdo->prepare($sql);
        $stmt->execute(['novo' => $novo, 'empresa_id' => $empresaId, 'antigo' => $antigo]);
        $afetados = $stmt->rowCount();
        registrar_auditoria($usuario, 'CLASSIFICACAO_RENOMEADA', 'produto', null, ['campo' => $campo, 'antigo' => $antigo, 'novo' => $novo, 'afetados' => $afetados]);
        json_response(['ok' => true, 'afetados' => $afetados]);
    }

    $id = (int) ($body['id'] ?? 0);
    $codigo = texto($body['codigo'] ?? '', 80);
    $nome = texto($body['nome'] ?? '', 180);
    if ($codigo === '' || $nome === '') {
        json_response(['ok' => false, 'mensagem' => 'Código e nome são obrigatórios.'], 422);
    }

    $validadeRaw = trim((string) ($body['data_vencimento'] ?? ''));
    $dataVencimento = null;
    if ($validadeRaw !== '') {
        $dataVencimento = box_parse_date($validadeRaw);
        if ($dataVencimento === null) {
            json_response(['ok' => false, 'mensagem' => 'Data de vencimento inválida. Use AAAA-MM-DD ou DD/MM/AAAA.'], 422);
        }
    }

    $dados = [
        'empresa_id' => $empresaId,
        'codigo' => $codigo,
        'nome' => $nome,
        'marca' => texto($body['marca'] ?? '', 120),
        'categoria' => texto($body['categoria'] ?? '', 120),
        'preco_custo' => max(0.0, (float) ($body['preco_custo'] ?? 0)),
        'preco_venda' => max(0.0, (float) ($body['preco_venda'] ?? 0)),
        'estoque_minimo' => max(0.0, (float) ($body['estoque_minimo'] ?? 0)),
        'unidade' => texto($body['unidade'] ?? 'un', 20) ?: 'un',
        'descricao' => texto($body['descricao'] ?? '', 5000),
        'beneficios' => texto($body['beneficios'] ?? '', 5000),
        'observacoes' => texto($body['observacoes'] ?? '', 5000),
        'lote' => texto($body['lote'] ?? '', 120),
        'data_vencimento' => $dataVencimento,
        'ativo' => !isset($body['ativo']) || !empty($body['ativo']) ? 1 : 0,
    ];

    try {
        if ($id > 0) {
            $pdo->beginTransaction();
            $check = $pdo->prepare('SELECT id, estoque_atual FROM produtos WHERE id=:id AND empresa_id=:empresa_id' . box_for_update());
            $check->execute(['id' => $id, 'empresa_id' => $empresaId]);
            $atual = $check->fetch();
            if (!$atual) {
                $pdo->rollBack();
                json_response(['ok' => false, 'mensagem' => 'Produto não encontrado.'], 404);
            }

            // Só altera estoque_atual na edição se explicitamente solicitado, registrando movimentação auditável
            $alterarEstoque = array_key_exists('ajustar_estoque', $body) && !empty($body['ajustar_estoque']) && array_key_exists('estoque_atual', $body);
            $novoEstoque = $alterarEstoque ? max(0.0, (float) $body['estoque_atual']) : (float) $atual['estoque_atual'];

            $stmt = $pdo->prepare(
                'UPDATE produtos SET codigo=:codigo, nome=:nome, marca=:marca, categoria=:categoria,
                 preco_custo=:preco_custo, preco_venda=:preco_venda, estoque_atual=:estoque_atual,
                 estoque_minimo=:estoque_minimo, unidade=:unidade, descricao=:descricao, beneficios=:beneficios,
                 observacoes=:observacoes, lote=:lote, data_vencimento=:data_vencimento, ativo=:ativo,
                 atualizado_em=CURRENT_TIMESTAMP
                 WHERE id=:id AND empresa_id=:empresa_id'
            );
            $stmt->execute($dados + ['estoque_atual' => $novoEstoque, 'id' => $id]);

            if ($alterarEstoque && abs($novoEstoque - (float) $atual['estoque_atual']) > 0.0001) {
                $pdo->prepare('INSERT INTO movimentacoes_estoque (empresa_id, produto_id, usuario_id, tipo, quantidade, motivo) VALUES (:empresa_id,:produto_id,:usuario_id,:tipo,:quantidade,:motivo)')
                    ->execute([
                        'empresa_id' => $empresaId,
                        'produto_id' => $id,
                        'usuario_id' => $usuario['id'],
                        'tipo' => 'ajuste',
                        'quantidade' => $novoEstoque,
                        'motivo' => 'Ajuste via edição de produto (anterior: ' . (float) $atual['estoque_atual'] . ')',
                    ]);
            }
            $pdo->commit();
            registrar_auditoria($usuario, 'PRODUTO_EDITADO', 'produto', $id, ['codigo' => $codigo, 'estoque_ajustado' => $alterarEstoque]);
            json_response(['ok' => true, 'id' => $id, 'codigo' => $codigo, 'estoque_atual' => $novoEstoque]);
        }

        box_verificar_limite($empresaId, 'produtos');
        $estoqueInicial = max(0.0, (float) ($body['estoque_atual'] ?? 0));
        $pdo->beginTransaction();
        $stmt = $pdo->prepare(
            'INSERT INTO produtos
             (empresa_id, codigo, nome, marca, categoria, preco_custo, preco_venda, estoque_atual, estoque_minimo, unidade, descricao, beneficios, observacoes, lote, data_vencimento, ativo)
             VALUES (:empresa_id, :codigo, :nome, :marca, :categoria, :preco_custo, :preco_venda, :estoque_atual, :estoque_minimo, :unidade, :descricao, :beneficios, :observacoes, :lote, :data_vencimento, :ativo)'
        );
        $stmt->execute($dados + ['estoque_atual' => $estoqueInicial]);
        $novoId = (int) $pdo->lastInsertId();
        if ($estoqueInicial > 0) {
            $pdo->prepare('INSERT INTO movimentacoes_estoque (empresa_id, produto_id, usuario_id, tipo, quantidade, motivo) VALUES (:empresa_id,:produto_id,:usuario_id,:tipo,:quantidade,:motivo)')
                ->execute([
                    'empresa_id' => $empresaId,
                    'produto_id' => $novoId,
                    'usuario_id' => $usuario['id'],
                    'tipo' => 'entrada',
                    'quantidade' => $estoqueInicial,
                    'motivo' => 'Estoque inicial no cadastro',
                ]);
        }
        $pdo->commit();
        registrar_auditoria($usuario, 'PRODUTO_CRIADO', 'produto', $novoId, ['codigo' => $codigo, 'estoque_inicial' => $estoqueInicial]);
        json_response(['ok' => true, 'id' => $novoId, 'codigo' => $codigo, 'estoque_atual' => $estoqueInicial], 201);
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if (box_is_unique_violation($e)) {
            json_response(['ok' => false, 'mensagem' => 'Já existe um produto com este código nesta empresa.'], 409);
        }
        throw $e;
    }
}

if ($method === 'DELETE') {
    exigir_gestor();
    $id = (int) ($_GET['id'] ?? 0);
    if ($id <= 0) {
        json_response(['ok' => false, 'mensagem' => 'Produto inválido.'], 422);
    }
    $stmt = $pdo->prepare('UPDATE produtos SET ativo = 0, atualizado_em = CURRENT_TIMESTAMP WHERE id = :id AND empresa_id = :empresa_id');
    $stmt->execute(['id' => $id, 'empresa_id' => $empresaId]);
    if ($stmt->rowCount() === 0) {
        json_response(['ok' => false, 'mensagem' => 'Produto não encontrado.'], 404);
    }
    registrar_auditoria($usuario, 'PRODUTO_DESATIVADO', 'produto', $id);
    json_response(['ok' => true]);
}

json_response(['ok' => false, 'mensagem' => 'Método não permitido.'], 405);
