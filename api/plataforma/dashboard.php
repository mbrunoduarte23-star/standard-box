<?php
declare(strict_types=1);
require_once __DIR__ . '/_bootstrap.php';
$op=exigir_operador(); $pdo=box_db();
$empresas=$pdo->query("SELECT e.*,
    (SELECT COUNT(*) FROM usuarios u WHERE u.empresa_id=e.id) AS usuarios_total,
    (SELECT COUNT(*) FROM produtos p WHERE p.empresa_id=e.id AND p.ativo=1) AS produtos_total,
    (SELECT COALESCE(SUM(v.total_final),0) FROM vendas v WHERE v.empresa_id=e.id AND v.criado_em >= CURRENT_TIMESTAMP - INTERVAL '30 days' AND v.status='confirmada') AS vendas_30d,
    (SELECT MAX(v.criado_em) FROM vendas v WHERE v.empresa_id=e.id) AS ultima_venda
    FROM empresas e ORDER BY e.nome")->fetchAll();
$hoje=new DateTimeImmutable('today'); $ativos=0; $inativos=0; $vencendo=0; $mrr=0.0; $receita30=0.0;
foreach($empresas as &$e){$e['id']=(int)$e['id'];$e['ativo']=(int)$e['ativo'];$e['usuarios_total']=(int)$e['usuarios_total'];$e['produtos_total']=(int)$e['produtos_total'];$e['valor_mensal']=(float)$e['valor_mensal'];$e['vendas_30d']=(float)$e['vendas_30d'];$e['contrato_status']='sem_contrato';if($e['ativo']){$ativos++;$mrr+=$e['valor_mensal'];}else{$inativos++;}if($e['contrato_vencimento']){$dias=(int)$hoje->diff(new DateTimeImmutable($e['contrato_vencimento']))->format('%r%a');if($dias<0)$e['contrato_status']='vencido';elseif($dias<=30){$e['contrato_status']='vence_em_breve';$vencendo++;}else{$e['contrato_status']='vigente';}}$receita30+=(float)$e['vendas_30d'];}unset($e);
json_response(['ok'=>true,'metricas'=>['clientes_total'=>count($empresas),'clientes_ativos'=>$ativos,'clientes_inativos'=>$inativos,'contratos_vencendo'=>$vencendo,'mrr'=>$mrr,'vendas_30d'=>$receita30],'clientes'=>$empresas,'operador'=>$op]);
