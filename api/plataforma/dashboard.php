<?php
declare(strict_types=1);

require_once __DIR__ . '/_bootstrap.php';

$op = exigir_operador();
$pdo = box_db();
$limite30d = date('Y-m-d H:i:s', strtotime('-30 days'));
$hojeStr = date('Y-m-d');

// Detalhe por vendedor de um cliente específico
$detalheEmpresaId = (int) ($_GET['empresa_id'] ?? 0);
if ($detalheEmpresaId > 0) {
    $empStmt = $pdo->prepare('SELECT id, nome, slug, plano, valor_mensal, ativo FROM empresas WHERE id=:id LIMIT 1');
    $empStmt->execute(['id' => $detalheEmpresaId]);
    $emp = $empStmt->fetch();
    if (!$emp) {
        json_response(['ok' => false, 'mensagem' => 'Cliente não encontrado.'], 404);
    }

    $vendStmt = $pdo->prepare(
        "SELECT u.id, u.nome, u.login, u.perfil, u.ativo,
                COUNT(v.id) AS vendas_30d_qtd,
                COALESCE(SUM(v.total_final), 0) AS vendas_30d_valor
         FROM usuarios u
         LEFT JOIN vendas v ON v.usuario_id = u.id AND v.empresa_id = u.empresa_id AND v.status = 'confirmada' AND v.criado_em >= :desde
         WHERE u.empresa_id = :empresa_id
         GROUP BY u.id, u.nome, u.login, u.perfil, u.ativo
         ORDER BY vendas_30d_valor DESC, u.nome ASC"
    );
    $vendStmt->execute(['desde' => $limite30d, 'empresa_id' => $detalheEmpresaId]);
    $vendedores = array_map(static function (array $r): array {
        return [
            'id' => (int) $r['id'],
            'nome' => $r['nome'],
            'login' => $r['login'],
            'perfil' => $r['perfil'],
            'ativo' => (int) $r['ativo'],
            'vendas_30d_qtd' => (int) $r['vendas_30d_qtd'],
            'vendas_30d_valor' => round((float) $r['vendas_30d_valor'], 2),
        ];
    }, $vendStmt->fetchAll());

    json_response(['ok' => true, 'empresa' => $emp, 'vendedores' => $vendedores]);
}

$stmt = $pdo->prepare(
    "SELECT e.*,
        (SELECT COUNT(*) FROM usuarios u WHERE u.empresa_id=e.id) AS usuarios_total,
        (SELECT COUNT(*) FROM usuarios u WHERE u.empresa_id=e.id AND u.ativo=1) AS usuarios_ativos,
        (SELECT COUNT(*) FROM produtos p WHERE p.empresa_id=e.id AND p.ativo=1) AS produtos_total,
        (SELECT COALESCE(SUM(v.total_final),0) FROM vendas v WHERE v.empresa_id=e.id AND v.criado_em >= :desde AND v.status='confirmada') AS vendas_30d,
        (SELECT COUNT(*) FROM vendas v WHERE v.empresa_id=e.id AND v.criado_em >= :desde2 AND v.status='confirmada') AS vendas_30d_qtd,
        (SELECT MAX(v.criado_em) FROM vendas v WHERE v.empresa_id=e.id AND v.status='confirmada') AS ultima_venda,
        (SELECT COUNT(*) FROM plataforma_faturas f WHERE f.empresa_id=e.id AND (f.status='atrasado' OR (f.status='pendente' AND f.vencimento < :hoje))) AS faturas_atrasadas,
        (SELECT COALESCE(SUM(f.valor),0) FROM plataforma_faturas f WHERE f.empresa_id=e.id AND f.status IN ('pendente','atrasado')) AS faturas_abertas_valor,
        (SELECT COALESCE(MAX(w.ativo),0) FROM whatsapp_canais w WHERE w.empresa_id=e.id) AS whatsapp_canal_ativo,
        (SELECT COUNT(*) FROM whatsapp_conversas wc WHERE wc.empresa_id=e.id AND wc.status='aguardando_humano') AS conversas_pendentes,
        (SELECT COUNT(*) FROM plataforma_notas n WHERE n.empresa_id=e.id) AS notas_total
     FROM empresas e
     ORDER BY e.nome"
);
$stmt->execute(['desde' => $limite30d, 'desde2' => $limite30d, 'hoje' => $hojeStr]);
$empresas = $stmt->fetchAll();

$hoje = new DateTimeImmutable('today');
$ativos = 0;
$inativos = 0;
$vencendo = 0;
$inadimplentes = 0;
$mrr = 0.0;
$receita30 = 0.0;

foreach ($empresas as &$e) {
    $e['id'] = (int) $e['id'];
    $e['slug'] = $e['slug'] ?: box_slugify((string) $e['nome']);
    $e['ativo'] = (int) $e['ativo'];
    $e['usuarios_total'] = (int) $e['usuarios_total'];
    $e['usuarios_ativos'] = (int) ($e['usuarios_ativos'] ?? 0);
    $e['produtos_total'] = (int) $e['produtos_total'];
    $e['limite_usuarios'] = (int) ($e['limite_usuarios'] ?? 0);
    $e['limite_produtos'] = (int) ($e['limite_produtos'] ?? 0);
    $e['recurso_whatsapp'] = (int) ($e['recurso_whatsapp'] ?? 1);
    $e['recurso_importacao'] = (int) ($e['recurso_importacao'] ?? 1);
    $e['exigir_caixa_aberto'] = (int) ($e['exigir_caixa_aberto'] ?? 0);
    $e['dia_vencimento'] = (int) ($e['dia_vencimento'] ?? 10);
    $e['valor_mensal'] = (float) $e['valor_mensal'];
    $e['vendas_30d'] = round((float) $e['vendas_30d'], 2);
    $e['vendas_30d_qtd'] = (int) ($e['vendas_30d_qtd'] ?? 0);
    $e['faturas_atrasadas'] = (int) $e['faturas_atrasadas'];
    $e['faturas_abertas_valor'] = round((float) ($e['faturas_abertas_valor'] ?? 0), 2);
    $e['whatsapp_canal_ativo'] = (int) ($e['whatsapp_canal_ativo'] ?? 0);
    $e['conversas_pendentes'] = (int) ($e['conversas_pendentes'] ?? 0);
    $e['notas_total'] = (int) ($e['notas_total'] ?? 0);
    $e['contrato_status'] = 'sem_contrato';
    if ($e['ativo']) {
        $ativos++;
        $mrr += $e['valor_mensal'];
    } else {
        $inativos++;
    }
    if ($e['faturas_atrasadas'] > 0) {
        $inadimplentes++;
    }
    if (!empty($e['contrato_vencimento'])) {
        $parsedVenc = box_parse_date($e['contrato_vencimento']);
        if ($parsedVenc) {
            $dias = (int) $hoje->diff(new DateTimeImmutable($parsedVenc))->format('%r%a');
            if ($dias < 0) {
                $e['contrato_status'] = 'vencido';
            } elseif ($dias <= 30) {
                $e['contrato_status'] = 'vence_em_breve';
                $vencendo++;
            } else {
                $e['contrato_status'] = 'vigente';
            }
        }
    }
    $receita30 += $e['vendas_30d'];
}
unset($e);

$inicioMes = date('Y-m-01 00:00:00');
$recStmt = $pdo->prepare("SELECT COALESCE(SUM(valor),0) FROM plataforma_faturas WHERE status='pago' AND pago_em >= :inicio");
$recStmt->execute(['inicio' => $inicioMes]);
$recebidoMes = round((float) $recStmt->fetchColumn(), 2);
$abertoValor = round((float) $pdo->query("SELECT COALESCE(SUM(valor),0) FROM plataforma_faturas WHERE status IN ('pendente','atrasado')")->fetchColumn(), 2);
$solPend = (int) $pdo->query("SELECT COUNT(*) FROM solicitacoes_acesso WHERE status='pendente'")->fetchColumn();

json_response([
    'ok' => true,
    'metricas' => [
        'recebido_mes' => $recebidoMes,
        'a_receber_aberto' => $abertoValor,
        'solicitacoes_pendentes' => $solPend,
        'clientes_total' => count($empresas),
        'clientes_ativos' => $ativos,
        'clientes_inativos' => $inativos,
        'contratos_vencendo' => $vencendo,
        'clientes_inadimplentes' => $inadimplentes,
        'mrr' => round($mrr, 2),
        'vendas_30d' => round($receita30, 2),
    ],
    'clientes' => $empresas,
    'operador' => $op,
]);
