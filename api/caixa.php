<?php
declare(strict_types=1);
require_once __DIR__ . '/_bootstrap.php';
$usuario = exigir_login(); $pdo = box_db(); $empresaId = empresa_id_autorizada($usuario, $_REQUEST['empresa_id'] ?? null);
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $stmt = $pdo->prepare('SELECT * FROM caixas WHERE empresa_id=:empresa AND status=\'aberto\' ORDER BY id DESC LIMIT 1'); $stmt->execute(['empresa'=>$empresaId]);
    json_response(['ok'=>true,'caixa'=>$stmt->fetch() ?: null]);
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_response(['ok'=>false,'mensagem'=>'Método não permitido.'],405);
$body=request_json(); $acao=texto($body['acao']??'',20);
try {
  if ($acao==='abrir') {
    if (($usuario['perfil']??'')!=='gestor') json_response(['ok'=>false,'mensagem'=>'Apenas gestores podem abrir o caixa.'],403);
    $check=$pdo->prepare('SELECT id FROM caixas WHERE empresa_id=:empresa AND status=\'aberto\' LIMIT 1'); $check->execute(['empresa'=>$empresaId]); if ($check->fetch()) json_response(['ok'=>false,'mensagem'=>'Já existe um caixa aberto.'],409);
    $pdo->prepare('INSERT INTO caixas (empresa_id,usuario_abertura,saldo_inicial) VALUES (:empresa,:usuario,:saldo)')->execute(['empresa'=>$empresaId,'usuario'=>$usuario['id'],'saldo'=>max(0,(float)($body['saldo_inicial']??0))]); $id=(int)$pdo->lastInsertId(); registrar_auditoria($usuario,'CAIXA_ABERTO','caixa',$id); json_response(['ok'=>true,'id'=>$id],201);
  }
  if ($acao==='fechar') {
    if (($usuario['perfil']??'')!=='gestor') json_response(['ok'=>false,'mensagem'=>'Apenas gestores podem fechar o caixa.'],403);
    $id=(int)($body['id']??0); $valor=max(0,(float)($body['valor_fechamento']??0)); $stmt=$pdo->prepare('UPDATE caixas SET status=\'fechado\', usuario_fechamento=:usuario, valor_fechamento=:valor, fechado_em=CURRENT_TIMESTAMP WHERE id=:id AND empresa_id=:empresa AND status=\'aberto\''); $stmt->execute(['usuario'=>$usuario['id'],'valor'=>$valor,'id'=>$id,'empresa'=>$empresaId]); if($stmt->rowCount()!==1) json_response(['ok'=>false,'mensagem'=>'Caixa aberto não encontrado.'],404); registrar_auditoria($usuario,'CAIXA_FECHADO','caixa',$id,['valor_fechamento'=>$valor]); json_response(['ok'=>true]);
  }
} catch (Throwable $e) { throw $e; }
json_response(['ok'=>false,'mensagem'=>'Ação de caixa inválida.'],422);
