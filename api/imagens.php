<?php
declare(strict_types=1);
require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../config/armazenamento.php';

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

    $ordem = max(0, (int) ($_POST['ordem'] ?? 0));
    $solicitadaPrincipal = !empty($_POST['principal']);
    $nome = bin2hex(random_bytes(16)) . '.' . $extensoes[$mime];
    $destino = null;
    if (storage_supabase_configurado()) {
        try {
            $url = storage_supabase_upload($arquivo['tmp_name'], "produtos/{$empresaId}/{$produtoId}/{$nome}", $mime);
        } catch (Throwable $e) {
            json_response(['ok' => false, 'mensagem' => $e->getMessage()], 502);
        }
    } else {
        $diretorio = __DIR__ . '/../uploads/produtos';
        if (!is_dir($diretorio) && !mkdir($diretorio, 0755, true) && !is_dir($diretorio)) {
            json_response(['ok' => false, 'mensagem' => 'Não foi possível preparar o armazenamento da imagem.'], 500);
        }
        $destino = $diretorio . '/' . $nome;
        if (!move_uploaded_file($arquivo['tmp_name'], $destino)) {
            json_response(['ok' => false, 'mensagem' => 'Não foi possível salvar a imagem.'], 500);
        }
        $url = '/uploads/produtos/' . $nome;
    }
    try {
        $pdo->beginTransaction();
        $totalStmt = $pdo->prepare('SELECT COUNT(*) FROM produto_imagens WHERE produto_id=:produto_id');
        $totalStmt->execute(['produto_id' => $produtoId]);
        $temImagens = (int) $totalStmt->fetchColumn() > 0;
        $principal = (!$temImagens || $solicitadaPrincipal) ? 1 : 0;
        if ($principal) {
            $pdo->prepare('UPDATE produto_imagens SET principal=0 WHERE produto_id=:produto_id')->execute(['produto_id' => $produtoId]);
        }
        $pdo->prepare('INSERT INTO produto_imagens (produto_id, url, ordem, principal) VALUES (:produto_id,:url,:ordem,:principal)')
            ->execute(['produto_id' => $produtoId, 'url' => $url, 'ordem' => $ordem, 'principal' => $principal]);
        $id = (int) $pdo->lastInsertId();
        $pdo->commit();
        json_response(['ok' => true, 'id' => $id, 'url' => $url, 'ordem' => $ordem, 'principal' => $principal], 201);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if ($destino) @unlink($destino);
        elseif (storage_supabase_configurado()) storage_supabase_delete_url($url);
        throw $e;
    }
}

if ($method === 'GET') {
    $produtoId = (int) ($_GET['produto_id'] ?? 0);
    if ($produtoId <= 0 || !produto_autorizado($pdo, $produtoId, $empresaId)) {
        json_response(['ok' => false, 'mensagem' => 'Produto não encontrado.'], 404);
    }
    $stmt = $pdo->prepare('SELECT id, produto_id, url, ordem, principal, criado_em FROM produto_imagens WHERE produto_id=:produto_id ORDER BY principal DESC, ordem ASC, id ASC');
    $stmt->execute(['produto_id' => $produtoId]);
    $imagens = array_map(static function (array $imagem): array {
        $imagem['id'] = (int) $imagem['id'];
        $imagem['produto_id'] = (int) $imagem['produto_id'];
        $imagem['ordem'] = (int) $imagem['ordem'];
        $imagem['principal'] = (int) $imagem['principal'];
        return $imagem;
    }, $stmt->fetchAll());
    json_response(['ok' => true, 'imagens' => $imagens]);
}

if ($method === 'DELETE') {
    $imagemId = (int) ($_GET['id'] ?? 0);
    $stmt = $pdo->prepare('SELECT i.id, i.produto_id, i.url, i.principal FROM produto_imagens i JOIN produtos p ON p.id=i.produto_id WHERE i.id=:id AND p.empresa_id=:empresa_id');
    $stmt->execute(['id' => $imagemId, 'empresa_id' => $empresaId]);
    $imagem = $stmt->fetch();
    if (!$imagem) json_response(['ok' => false, 'mensagem' => 'Imagem não encontrada.'], 404);
    $produtoDaImagem = (int) $imagem['produto_id'];
    $eraPrincipal = (int) $imagem['principal'] === 1;
    $pdo->beginTransaction();
    $pdo->prepare('DELETE FROM produto_imagens WHERE id=:id')->execute(['id' => $imagemId]);
    if ($eraPrincipal) {
        $proxima = $pdo->prepare('SELECT id FROM produto_imagens WHERE produto_id=:produto_id ORDER BY ordem ASC, id ASC LIMIT 1');
        $proxima->execute(['produto_id' => $produtoDaImagem]);
        $novoPrincipal = $proxima->fetchColumn();
        if ($novoPrincipal) {
            $pdo->prepare('UPDATE produto_imagens SET principal=1 WHERE id=:id')->execute(['id' => $novoPrincipal]);
        }
    }
    $pdo->commit();
    if (storage_supabase_configurado()) {
        storage_supabase_delete_url($imagem['url']);
    } else {
        $arquivo = __DIR__ . '/..' . $imagem['url'];
        if (is_file($arquivo)) @unlink($arquivo);
    }
    json_response(['ok' => true]);
}

json_response(['ok' => false, 'mensagem' => 'Método não permitido.'], 405);
