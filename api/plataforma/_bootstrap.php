<?php
declare(strict_types=1);
require_once __DIR__ . '/../_bootstrap.php';

function operador_atual(): ?array
{
    if (!isset($_SESSION['box_plataforma']) || !is_array($_SESSION['box_plataforma'])) return null;
    $sessao = $_SESSION['box_plataforma'];
    $stmt = box_db()->prepare('SELECT id, nome, login, ativo FROM plataforma_operadores WHERE id=:id LIMIT 1');
    $stmt->execute(['id' => (int)($sessao['id'] ?? 0)]);
    $operador = $stmt->fetch();
    if (!$operador || (int)$operador['ativo'] !== 1) { unset($_SESSION['box_plataforma']); return null; }
    $operador['id'] = (int)$operador['id'];
    $_SESSION['box_plataforma'] = $operador;
    return $operador;
}

function exigir_operador(): array
{
    $operador = operador_atual();
    if (!$operador) json_response(['ok'=>false,'mensagem'=>'Sessão da plataforma não autenticada.'], 401);
    return $operador;
}

function registrar_evento_plataforma(array $operador, string $acao, ?int $empresaId = null, array $detalhes = []): void
{
    $stmt = box_db()->prepare('INSERT INTO plataforma_eventos (operador_id, empresa_id, acao, detalhes) VALUES (:operador,:empresa,:acao,:detalhes)');
    $stmt->execute(['operador'=>$operador['id'], 'empresa'=>$empresaId, 'acao'=>$acao, 'detalhes'=>json_encode($detalhes, JSON_UNESCAPED_UNICODE)]);
}
