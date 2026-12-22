<?php
declare(strict_types=1);

require_once __DIR__ . '/../_bootstrap.php';

function operador_atual(): ?array
{
    if (!isset($_SESSION['box_plataforma']) || !is_array($_SESSION['box_plataforma'])) {
        return null;
    }
    $sessao = $_SESSION['box_plataforma'];
    try {
        $stmt = box_db()->prepare('SELECT id, nome, login, ativo, sessao_versao FROM plataforma_operadores WHERE id=:id LIMIT 1');
        $stmt->execute(['id' => (int) ($sessao['id'] ?? 0)]);
        $operador = $stmt->fetch();
        $versaoSessao = (int) ($sessao['sessao_versao'] ?? 1);
        if (!$operador || (int) $operador['ativo'] !== 1 || (int) ($operador['sessao_versao'] ?? 1) !== $versaoSessao) {
            unset($_SESSION['box_plataforma']);
            return null;
        }
        $operador['id'] = (int) $operador['id'];
        $operador['sessao_versao'] = (int) ($operador['sessao_versao'] ?? 1);
        $_SESSION['box_plataforma'] = $operador;
        return $operador;
    } catch (Throwable $e) {
        error_log('Falha ao validar operador da plataforma: ' . $e->getMessage());
        return null;
    }
}

function exigir_operador(): array
{
    $operador = operador_atual();
    if (!$operador) {
        json_response(['ok' => false, 'mensagem' => 'Sessão da plataforma não autenticada.'], 401);
    }
    box_validar_csrf();
    return $operador;
}

function registrar_evento_plataforma(array $operador, string $acao, ?int $empresaId = null, array $detalhes = []): void
{
    try {
        $stmt = box_db()->prepare('INSERT INTO plataforma_eventos (operador_id, empresa_id, acao, detalhes) VALUES (:operador,:empresa,:acao,:detalhes)');
        $stmt->execute([
            'operador' => $operador['id'],
            'empresa' => $empresaId,
            'acao' => $acao,
            'detalhes' => json_encode($detalhes, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);
    } catch (Throwable $e) {
        error_log('Falha ao registrar evento da plataforma: ' . $e->getMessage());
    }
}
