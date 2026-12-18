<?php
declare(strict_types=1);
require_once __DIR__ . '/_bootstrap.php';

$usuario = exigir_gestor();
$pdo = box_db();
$empresaId = empresa_id_autorizada($usuario, $_REQUEST['empresa_id'] ?? null);
$method = $_SERVER['REQUEST_METHOD'];

function produto_autorizado(PDO $pdo, int $produtoId, int $empresaId): ?array
{
    $stmt = $pdo->prepare('SELECT id FROM produtos WHERE id=:id AND empresa_id=:empresa_id AND ativo=1');
    $stmt->execute(['id' => $produtoId, 'empresa_id' => $empresaId]);
    return $stmt->fetch() ?: null;
}

if ($method === 'POST') {
    $produtoId = (int) ($_POST['produto_id'] ?? 0);
    if ($produtoId <= 0 || !produto_autorizado($pdo, $produtoId, $empresaId)) {
        json_response(['ok' => false, 'mensagem' => 'Produto não encontrado.'], 404);
    }
    if (!isset($_FILES['imagem']) || $_FILES['imagem']['error'] !== UPLOAD_ERR_OK) {
        json_response(['ok' => false, 'mensagem' => 'Selecione uma imagem válida.'], 422);
    }
    $arquivo = $_FILES['imagem'];
    if ((int) $arquivo['size'] > 5 * 1024 * 1024) {
        json_response(['ok' => false, 'mensagem' => 'A imagem deve ter no máximo 5 MB.'], 422);
    }
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = $finfo->file($arquivo['tmp_name']);
    $extensoes = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif'];
    if (!isset($extensoes[$mime])) json_response(['ok' => false, 'mensagem' => 'Formato inválido. Use JPG, PNG, WEBP ou GIF.'], 422);

    $diretorio = __DIR__ . '/../uploads/produtos';
    if (!is_dir($diretorio) && !mkdir($diretorio, 0755, true) && !is_dir($diretorio)) {
        json_response(['ok' => false, 'mensagem' => 'Não foi possível preparar o armazenamento da imagem.'], 500);
    }
    $nome = bin2hex(random_bytes(16)) . '.' . $extensoes[$mime];
    $destino = $diretorio . '/' . $nome;
    if (!move_uploaded_file($arquivo['tmp_name'], $destino)) {
        json_response(['ok' => false, 'mensagem' => 'Não foi possível salvar a imagem.'], 500);
    }
    $url = '/uploads/produtos/' . $nome;
    try {
        $pdo->beginTransaction();
        $pdo->prepare('UPDATE produto_imagens SET principal=0 WHERE produto_id=:produto_id')->execute(['produto_id' => $produtoId]);
        $pdo->prepare('INSERT INTO produto_imagens (produto_id, url, ordem, principal) VALUES (:produto_id,:url,0,1)')
            ->execute(['produto_id' => $produtoId, 'url' => $url]);
        $id = (int) $pdo->lastInsertId();
        $pdo->commit();
        json_response(['ok' => true, 'id' => $id, 'url' => $url, 'principal' => 1], 201);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        @unlink($destino);
        throw $e;
    }
}

if ($method === 'DELETE') {
    $imagemId = (int) ($_GET['id'] ?? 0);
    $stmt = $pdo->prepare('SELECT i.id, i.url FROM produto_imagens i JOIN produtos p ON p.id=i.produto_id WHERE i.id=:id AND p.empresa_id=:empresa_id');
    $stmt->execute(['id' => $imagemId, 'empresa_id' => $empresaId]);
    $imagem = $stmt->fetch();
    if (!$imagem) json_response(['ok' => false, 'mensagem' => 'Imagem não encontrada.'], 404);
    $pdo->prepare('DELETE FROM produto_imagens WHERE id=:id')->execute(['id' => $imagemId]);
    $arquivo = __DIR__ . '/..' . $imagem['url'];
    if (is_file($arquivo)) @unlink($arquivo);
    json_response(['ok' => true]);
}

json_response(['ok' => false, 'mensagem' => 'Método não permitido.'], 405);
