<?php
declare(strict_types=1);

require_once __DIR__ . '/_bootstrap.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    json_response(['ok' => false, 'mensagem' => 'Método não permitido.'], 405);
}

// Não expõe publicamente a carteira inteira de clientes SaaS.
// Permite resolver uma empresa específica por ?slug= (link dedicado de login) ou retornar a empresa da sessão autenticada.
$slug = texto($_GET['slug'] ?? $_GET['empresa'] ?? '', 120);
if ($slug !== '') {
    $stmt = box_db()->prepare(
        'SELECT id, nome, slug FROM empresas
         WHERE ativo = 1 AND (LOWER(COALESCE(slug, \'\')) = LOWER(:slug) OR LOWER(nome) = LOWER(:nome))
         LIMIT 1'
    );
    $stmt->execute(['slug' => box_slugify($slug), 'nome' => $slug]);
    $emp = $stmt->fetch();
    if (!$emp) {
        json_response(['ok' => false, 'mensagem' => 'Empresa não encontrada.'], 404);
    }
    json_response([
        'ok' => true,
        'empresa' => [
            'id' => (int) $emp['id'],
            'nome' => $emp['nome'],
            'slug' => $emp['slug'] ?: box_slugify((string) $emp['nome']),
        ],
    ]);
}

$usuario = usuario_atual();
if ($usuario) {
    json_response([
        'ok' => true,
        'empresa' => [
            'id' => (int) $usuario['empresa_id'],
            'nome' => (string) ($usuario['empresa_nome'] ?? ''),
            'slug' => (string) ($usuario['empresa_slug'] ?? ''),
            'exigir_caixa_aberto' => (int) ($usuario['exigir_caixa_aberto'] ?? 0),
        ],
    ]);
}

json_response(['ok' => false, 'mensagem' => 'Informe o código da empresa para entrar.'], 403);
