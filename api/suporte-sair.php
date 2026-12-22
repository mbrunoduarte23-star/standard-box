<?php
declare(strict_types=1);

/**
 * Encerra o modo suporte (operador da plataforma dentro do BOX de um cliente)
 * sem derrubar a sessão do operador no painel.
 */

require_once __DIR__ . '/_bootstrap.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_response(['ok' => false, 'mensagem' => 'Método não permitido.'], 405);
}
box_validar_csrf();

$sup = $_SESSION['box_suporte'] ?? null;
$usuario = $_SESSION['box_usuario'] ?? null;
unset($_SESSION['box_usuario'], $_SESSION['box_suporte']);

if (is_array($sup) && is_array($_SESSION['box_plataforma'] ?? null)) {
    try {
        box_db()->prepare('INSERT INTO plataforma_eventos (operador_id, empresa_id, acao, detalhes) VALUES (:o,:e,:a,:d)')
            ->execute([
                'o' => (int) $sup['operador_id'],
                'e' => (int) $sup['empresa_id'],
                'a' => 'SUPORTE_ACESSO_ENCERRADO',
                'd' => json_encode(['usuario_id' => (int) ($usuario['id'] ?? 0)]),
            ]);
    } catch (Throwable $e) {
        error_log('Falha ao registrar fim do suporte: ' . $e->getMessage());
    }
}

json_response(['ok' => true, 'redirect' => '/painel.html']);
