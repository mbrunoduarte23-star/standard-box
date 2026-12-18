<?php
declare(strict_types=1);
require_once __DIR__ . '/../_bootstrap.php';

function assistente_autorizado(): void
{
    $configurada = (string) (getenv('BOX_ASSISTENTE_API_KEY') ?: '');
    $informada = (string) ($_SERVER['HTTP_X_BOX_ASSISTANT_KEY'] ?? '');
    if ($configurada === '' || $informada === '' || !hash_equals($configurada, $informada)) {
        json_response(['ok' => false, 'mensagem' => 'Chave da API do assistente inválida.'], 401);
    }
}

function url_publica_assistente(string $url): string
{
    if ($url === '' || preg_match('#^https?://#i', $url)) return $url;
    $base = rtrim((string) (getenv('BOX_PUBLIC_URL') ?: ''), '/');
    if ($base !== '') return $base . '/' . ltrim($url, '/');
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    return $scheme . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . '/' . ltrim($url, '/');
}

assistente_autorizado();
$pdo = box_db();
$empresaId = (int) (getenv('BOX_ASSISTENTE_EMPRESA_ID') ?: 0);
if ($empresaId <= 0) json_response(['ok' => false, 'mensagem' => 'Empresa do assistente não configurada.'], 503);

$busca = texto($_GET['q'] ?? $_GET['busca'] ?? '', 120);
$codigo = texto($_GET['codigo'] ?? '', 80);
$limite = max(1, min(20, (int) ($_GET['limite'] ?? 10)));

$sql = 'SELECT p.id, p.codigo, p.nome, p.marca, p.categoria, p.preco_venda, p.estoque_atual, p.estoque_minimo, p.unidade, p.descricao, p.beneficios
        FROM produtos p
        WHERE p.empresa_id=:empresa_id AND p.ativo=1';
$params = ['empresa_id' => $empresaId];
if ($codigo !== '') {
    $sql .= ' AND LOWER(p.codigo)=LOWER(:codigo)';
    $params['codigo'] = $codigo;
} elseif ($busca !== '') {
    $sql .= ' AND (LOWER(p.nome) LIKE LOWER(:busca) OR LOWER(p.codigo) LIKE LOWER(:busca) OR LOWER(COALESCE(p.marca, \'\')) LIKE LOWER(:busca) OR LOWER(COALESCE(p.categoria, \'\')) LIKE LOWER(:busca))';
    $params['busca'] = "%{$busca}%";
}
$sql .= ' ORDER BY p.nome LIMIT ' . $limite;
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$produtos = $stmt->fetchAll();

$imagemStmt = $pdo->prepare('SELECT url, ordem, principal FROM produto_imagens WHERE produto_id=:produto_id ORDER BY principal DESC, ordem ASC, id ASC');
$resultados = [];
foreach ($produtos as $produto) {
    $imagemStmt->execute(['produto_id' => $produto['id']]);
    $imagens = array_map(static fn (array $imagem): array => [
        'url' => url_publica_assistente((string) $imagem['url']),
        'ordem' => (int) $imagem['ordem'],
        'principal' => (bool) $imagem['principal'],
    ], $imagemStmt->fetchAll());
    $estoque = (float) $produto['estoque_atual'];
    $resultados[] = [
        'id' => (int) $produto['id'],
        'codigo' => $produto['codigo'],
        'nome' => $produto['nome'],
        'marca' => $produto['marca'],
        'categoria' => $produto['categoria'],
        'preco' => (float) $produto['preco_venda'],
        'estoque' => $estoque,
        'unidade' => $produto['unidade'],
        'disponivel' => $estoque > 0,
        'descricao' => $produto['descricao'],
        'beneficios' => $produto['beneficios'],
        'imagens' => $imagens,
    ];
}

json_response([
    'ok' => true,
    'consulta' => $codigo !== '' ? $codigo : $busca,
    'quantidade' => count($resultados),
    'produtos' => $resultados,
]);
