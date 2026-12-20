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

    $sql = 'SELECT p.*, COALESCE(img.url, NULL) AS imagem_principal_url
            FROM produtos p
            LEFT JOIN produto_imagens img ON img.produto_id = p.id AND img.principal = 1
            WHERE p.empresa_id = :empresa_id' . ($incluirInativos ? '' : ' AND p.ativo = 1');
    $params = ['empresa_id' => $empresaId];
    if ($id > 0) {
        $sql .= ' AND p.id = :id';
        $params['id'] = $id;
    }
    if ($busca !== '') {
        $sql .= ' AND (p.nome LIKE :busca OR p.codigo LIKE :busca OR p.marca LIKE :busca OR p.categoria LIKE :busca)';
        $params['busca'] = "%{$busca}%";
    }
    $sql .= ' ORDER BY p.nome';

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $produtos = $stmt->fetchAll();
    $imagemStmt = $pdo->prepare('SELECT id, produto_id, url, ordem, principal, criado_em FROM produto_imagens WHERE produto_id=:produto_id ORDER BY principal DESC, ordem ASC, id ASC');
    foreach ($produtos as &$produto) {
        $produto['id'] = (int) $produto['id'];
        $produto['empresa_id'] = (int) $produto['empresa_id'];
        $produto['ativo'] = (int) $produto['ativo'];
        $produto['preco_custo'] = (float) $produto['preco_custo'];
        $produto['preco_venda'] = (float) $produto['preco_venda'];
        $produto['estoque_atual'] = (float) $produto['estoque_atual'];
        $produto['estoque_minimo'] = (float) $produto['estoque_minimo'];
        $produto['lote'] = (string) ($produto['lote'] ?? '');
        $produto['data_vencimento'] = $produto['data_vencimento'] ?: null;
        $imagemStmt->execute(['produto_id' => $produto['id']]);
        $produto['imagens'] = array_map(static function (array $imagem): array {
            $imagem['id'] = (int) $imagem['id'];
            $imagem['produto_id'] = (int) $imagem['produto_id'];
            $imagem['ordem'] = (int) $imagem['ordem'];
            $imagem['principal'] = (int) $imagem['principal'];
            return $imagem;
        }, $imagemStmt->fetchAll());
    }
    unset($produto);
    json_response(['ok' => true, 'produtos' => $produtos]);
}

if ($method === 'POST') {
    exigir_gestor();
    $body = request_json();
    $id = (int) ($body['id'] ?? 0);
    $codigo = texto($body['codigo'] ?? '', 80);
    $nome = texto($body['nome'] ?? '', 180);
    if ($codigo === '' || $nome === '') {
        json_response(['ok' => false, 'mensagem' => 'Código e nome são obrigatórios.'], 422);
    }

    $dados = [
        'empresa_id' => $empresaId,
        'codigo' => $codigo,
        'nome' => $nome,
        'marca' => texto($body['marca'] ?? '', 120),
        'categoria' => texto($body['categoria'] ?? '', 120),
        'preco_custo' => max(0, (float) ($body['preco_custo'] ?? 0)),
        'preco_venda' => max(0, (float) ($body['preco_venda'] ?? 0)),
        'estoque_atual' => (float) ($body['estoque_atual'] ?? 0),
        'estoque_minimo' => max(0, (float) ($body['estoque_minimo'] ?? 0)),
        'unidade' => texto($body['unidade'] ?? 'un', 20) ?: 'un',
        'descricao' => texto($body['descricao'] ?? '', 5000),
        'beneficios' => texto($body['beneficios'] ?? '', 5000),
        'observacoes' => texto($body['observacoes'] ?? '', 5000),
        'lote' => texto($body['lote'] ?? '', 120),
        'data_vencimento' => texto($body['data_vencimento'] ?? '', 10) ?: null,
        'ativo' => !empty($body['ativo']) ? 1 : 0,
    ];

    if ($id > 0) {
        $stmt = $pdo->prepare('UPDATE produtos SET codigo=:codigo, nome=:nome, marca=:marca, categoria=:categoria,
            preco_custo=:preco_custo, preco_venda=:preco_venda, estoque_atual=:estoque_atual,
            estoque_minimo=:estoque_minimo, unidade=:unidade, descricao=:descricao, beneficios=:beneficios,
            observacoes=:observacoes, lote=:lote, data_vencimento=:data_vencimento, ativo=:ativo
            WHERE id=:id AND empresa_id=:empresa_id');
        $stmt->execute($dados + ['id' => $id]);
        if ($stmt->rowCount() === 0) {
            $check = $pdo->prepare('SELECT id FROM produtos WHERE id=:id AND empresa_id=:empresa_id');
            $check->execute(['id' => $id, 'empresa_id' => $empresaId]);
            if (!$check->fetch()) json_response(['ok' => false, 'mensagem' => 'Produto não encontrado.'], 404);
        }
        registrar_auditoria($usuario, $id > 0 ? 'PRODUTO_EDITADO' : 'PRODUTO_CRIADO', 'produto', $id, ['codigo'=>$codigo]);
        json_response(['ok' => true, 'id' => $id, 'codigo' => $codigo]);
    }

    try {
        $stmt = $pdo->prepare('INSERT INTO produtos
            (empresa_id, codigo, nome, marca, categoria, preco_custo, preco_venda, estoque_atual, estoque_minimo, unidade, descricao, beneficios, observacoes, lote, data_vencimento, ativo)
            VALUES (:empresa_id, :codigo, :nome, :marca, :categoria, :preco_custo, :preco_venda, :estoque_atual, :estoque_minimo, :unidade, :descricao, :beneficios, :observacoes, :lote, :data_vencimento, :ativo)');
        $stmt->execute($dados);
        json_response(['ok' => true, 'id' => (int) $pdo->lastInsertId(), 'codigo' => $codigo], 201);
    } catch (PDOException $e) {
        if ($e->getCode() === '23000') {
            json_response(['ok' => false, 'mensagem' => 'Já existe um produto com este código nesta empresa.'], 409);
        }
        throw $e;
    }
}

if ($method === 'DELETE') {
    exigir_gestor();
    $id = (int) ($_GET['id'] ?? 0);
    if ($id <= 0) json_response(['ok' => false, 'mensagem' => 'Produto inválido.'], 422);
    $stmt = $pdo->prepare('UPDATE produtos SET ativo = 0 WHERE id = :id AND empresa_id = :empresa_id');
    $stmt->execute(['id' => $id, 'empresa_id' => $empresaId]);
    if ($stmt->rowCount() === 0) json_response(['ok' => false, 'mensagem' => 'Produto não encontrado.'], 404);
    json_response(['ok' => true]);
}

json_response(['ok' => false, 'mensagem' => 'Método não permitido.'], 405);
