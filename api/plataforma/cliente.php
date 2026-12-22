<?php
declare(strict_types=1);

/**
 * Central de controle de um cliente (empresa) da plataforma.
 * GET  ?id=N            -> ficha completa (KPIs, uso, usuários, faturas, notas, histórico, série de vendas)
 * POST {acao: ...}      -> ações administrativas sobre o cliente (todas auditadas em plataforma_eventos)
 */

require_once __DIR__ . '/_bootstrap.php';

$op = exigir_operador();
$pdo = box_db();
$driver = box_db_driver();
$diaExpr = $driver === 'pgsql' ? "TO_CHAR(v.criado_em, 'YYYY-MM-DD')" : 'substr(v.criado_em, 1, 10)';

function cliente_buscar(PDO $pdo, int $id): array
{
    $stmt = $pdo->prepare('SELECT * FROM empresas WHERE id=:id LIMIT 1');
    $stmt->execute(['id' => $id]);
    $emp = $stmt->fetch();
    if (!$emp) {
        json_response(['ok' => false, 'mensagem' => 'Cliente não encontrado.'], 404);
    }
    return $emp;
}

function cliente_escalar(PDO $pdo, string $sql, array $params): float
{
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return (float) ($stmt->fetchColumn() ?: 0);
}

function cliente_normalizar(array $emp): array
{
    foreach (['id', 'ativo', 'limite_usuarios', 'limite_produtos', 'recurso_whatsapp', 'recurso_importacao', 'exigir_caixa_aberto', 'dia_vencimento'] as $campo) {
        if (array_key_exists($campo, $emp)) {
            $emp[$campo] = (int) $emp[$campo];
        }
    }
    $emp['valor_mensal'] = round((float) ($emp['valor_mensal'] ?? 0), 2);
    return $emp;
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $id = (int) ($_GET['id'] ?? 0);
    $emp = cliente_normalizar(cliente_buscar($pdo, $id));
    $p = ['id' => $id];
    $d7 = date('Y-m-d H:i:s', strtotime('-7 days'));
    $d30 = date('Y-m-d H:i:s', strtotime('-30 days'));
    $d90 = date('Y-m-d H:i:s', strtotime('-90 days'));
    $hoje = date('Y-m-d');

    $vendasPeriodo = static function (string $desde) use ($pdo, $id): array {
        $s = $pdo->prepare("SELECT COUNT(*) AS qtd, COALESCE(SUM(total_final),0) AS valor FROM vendas WHERE empresa_id=:id AND status='confirmada' AND criado_em >= :desde");
        $s->execute(['id' => $id, 'desde' => $desde]);
        $r = $s->fetch() ?: ['qtd' => 0, 'valor' => 0];
        return ['qtd' => (int) $r['qtd'], 'valor' => round((float) $r['valor'], 2)];
    };
    $v7 = $vendasPeriodo($d7);
    $v30 = $vendasPeriodo($d30);
    $v90 = $vendasPeriodo($d90);

    $canalStmt = $pdo->prepare('SELECT ativo, phone_number_id, numero_transbordo, atualizado_em FROM whatsapp_canais WHERE empresa_id=:id LIMIT 1');
    $canalStmt->execute($p);
    $canal = $canalStmt->fetch() ?: null;
    if ($canal) {
        $pn = (string) ($canal['phone_number_id'] ?? '');
        $canal['ativo'] = (int) $canal['ativo'];
        $canal['phone_number_id'] = $pn !== '' ? str_repeat('•', max(0, strlen($pn) - 4)) . substr($pn, -4) : '';
    }

    $caixaStmt = $pdo->prepare("SELECT c.id, c.aberto_em, c.saldo_inicial, u.nome AS usuario FROM caixas c LEFT JOIN usuarios u ON u.id=c.usuario_abertura WHERE c.empresa_id=:id AND c.status='aberto' ORDER BY c.id DESC LIMIT 1");
    $caixaStmt->execute($p);
    $caixa = $caixaStmt->fetch() ?: null;

    $uv = $pdo->prepare("SELECT MAX(criado_em) FROM vendas WHERE empresa_id=:id AND status='confirmada'");
    $uv->execute($p);
    $ultimaVenda = $uv->fetchColumn() ?: null;

    $kpis = [
        'usuarios_total' => (int) cliente_escalar($pdo, 'SELECT COUNT(*) FROM usuarios WHERE empresa_id=:id', $p),
        'usuarios_ativos' => (int) cliente_escalar($pdo, 'SELECT COUNT(*) FROM usuarios WHERE empresa_id=:id AND ativo=1', $p),
        'produtos_ativos' => (int) cliente_escalar($pdo, 'SELECT COUNT(*) FROM produtos WHERE empresa_id=:id AND ativo=1', $p),
        'produtos_estoque_baixo' => (int) cliente_escalar($pdo, 'SELECT COUNT(*) FROM produtos WHERE empresa_id=:id AND ativo=1 AND estoque_atual <= estoque_minimo', $p),
        'valor_estoque' => round(cliente_escalar($pdo, 'SELECT COALESCE(SUM(estoque_atual * preco_custo),0) FROM produtos WHERE empresa_id=:id AND ativo=1', $p), 2),
        'clientes_loja' => (int) cliente_escalar($pdo, 'SELECT COUNT(*) FROM clientes_loja WHERE empresa_id=:id AND ativo=1', $p),
        'vendas_7d' => $v7,
        'vendas_30d' => $v30,
        'vendas_90d' => $v90,
        'ticket_medio_30d' => $v30['qtd'] > 0 ? round($v30['valor'] / $v30['qtd'], 2) : 0,
        'vendas_canceladas_30d' => (int) cliente_escalar($pdo, "SELECT COUNT(*) FROM vendas WHERE empresa_id=:id AND status='cancelada' AND criado_em >= :desde", $p + ['desde' => $d30]),
        'ultima_venda' => $ultimaVenda,
        'conversas_abertas' => (int) cliente_escalar($pdo, "SELECT COUNT(*) FROM whatsapp_conversas WHERE empresa_id=:id AND status IN ('aguardando_humano','em_atendimento')", $p),
        'reservas_ativas' => (int) cliente_escalar($pdo, "SELECT COUNT(*) FROM reservas_estoque WHERE empresa_id=:id AND status='ativa'", $p),
        'faturas_abertas_valor' => round(cliente_escalar($pdo, "SELECT COALESCE(SUM(valor),0) FROM plataforma_faturas WHERE empresa_id=:id AND status IN ('pendente','atrasado')", $p), 2),
        'faturas_atrasadas' => (int) cliente_escalar($pdo, "SELECT COUNT(*) FROM plataforma_faturas WHERE empresa_id=:id AND (status='atrasado' OR (status='pendente' AND vencimento < :hoje))", $p + ['hoje' => $hoje]),
        'total_pago' => round(cliente_escalar($pdo, "SELECT COALESCE(SUM(valor),0) FROM plataforma_faturas WHERE empresa_id=:id AND status='pago'", $p), 2),
    ];

    // Série diária de vendas dos últimos 30 dias (dias sem venda = 0)
    $serieStmt = $pdo->prepare("SELECT {$diaExpr} AS dia, COUNT(*) AS qtd, COALESCE(SUM(v.total_final),0) AS valor FROM vendas v WHERE v.empresa_id=:id AND v.status='confirmada' AND v.criado_em >= :desde GROUP BY {$diaExpr}");
    $serieStmt->execute(['id' => $id, 'desde' => date('Y-m-d 00:00:00', strtotime('-29 days'))]);
    $porDia = [];
    foreach ($serieStmt->fetchAll() as $r) {
        $porDia[(string) $r['dia']] = ['qtd' => (int) $r['qtd'], 'valor' => round((float) $r['valor'], 2)];
    }
    $serie = [];
    for ($i = 29; $i >= 0; $i--) {
        $dia = date('Y-m-d', strtotime("-{$i} days"));
        $serie[] = ['dia' => $dia] + ($porDia[$dia] ?? ['qtd' => 0, 'valor' => 0]);
    }

    $topStmt = $pdo->prepare(
        "SELECT p.nome, SUM(i.quantidade) AS qtd, SUM(i.total) AS valor
         FROM venda_itens i JOIN vendas v ON v.id=i.venda_id JOIN produtos p ON p.id=i.produto_id
         WHERE v.empresa_id=:id AND v.status='confirmada' AND v.criado_em >= :desde
         GROUP BY p.id, p.nome ORDER BY valor DESC LIMIT 5"
    );
    $topStmt->execute(['id' => $id, 'desde' => $d30]);
    $topProdutos = array_map(static fn (array $r): array => ['nome' => $r['nome'], 'qtd' => (float) $r['qtd'], 'valor' => round((float) $r['valor'], 2)], $topStmt->fetchAll());

    $usrStmt = $pdo->prepare(
        "SELECT u.id, u.nome, u.login, u.perfil, u.limite_desconto, u.ativo, u.criado_em,
                (SELECT MAX(a.criado_em) FROM auditoria a WHERE a.usuario_id=u.id AND a.empresa_id=u.empresa_id AND a.acao='LOGIN') AS ultimo_login,
                (SELECT COUNT(*) FROM vendas v WHERE v.usuario_id=u.id AND v.empresa_id=u.empresa_id AND v.status='confirmada' AND v.criado_em >= :desde) AS vendas_30d_qtd,
                (SELECT COALESCE(SUM(v.total_final),0) FROM vendas v WHERE v.usuario_id=u.id AND v.empresa_id=u.empresa_id AND v.status='confirmada' AND v.criado_em >= :desde2) AS vendas_30d_valor
         FROM usuarios u WHERE u.empresa_id=:id ORDER BY u.ativo DESC, u.perfil, u.nome"
    );
    $usrStmt->execute(['id' => $id, 'desde' => $d30, 'desde2' => $d30]);
    $usuarios = array_map(static function (array $u): array {
        $u['id'] = (int) $u['id'];
        $u['ativo'] = (int) $u['ativo'];
        $u['limite_desconto'] = (float) $u['limite_desconto'];
        $u['vendas_30d_qtd'] = (int) $u['vendas_30d_qtd'];
        $u['vendas_30d_valor'] = round((float) $u['vendas_30d_valor'], 2);
        return $u;
    }, $usrStmt->fetchAll());

    $fatStmt = $pdo->prepare('SELECT * FROM plataforma_faturas WHERE empresa_id=:id ORDER BY vencimento DESC, id DESC LIMIT 60');
    $fatStmt->execute($p);
    $faturas = array_map(static function (array $f) use ($hoje): array {
        $f['id'] = (int) $f['id'];
        $f['valor'] = round((float) $f['valor'], 2);
        $f['status_efetivo'] = ($f['status'] === 'pendente' && (string) $f['vencimento'] < $hoje) ? 'atrasado' : $f['status'];
        return $f;
    }, $fatStmt->fetchAll());

    $notasStmt = $pdo->prepare('SELECT n.id, n.texto, n.fixada, n.criado_em, o.nome AS operador FROM plataforma_notas n LEFT JOIN plataforma_operadores o ON o.id=n.operador_id WHERE n.empresa_id=:id ORDER BY n.fixada DESC, n.criado_em DESC, n.id DESC LIMIT 100');
    $notasStmt->execute($p);
    $notas = array_map(static function (array $n): array {
        $n['id'] = (int) $n['id'];
        $n['fixada'] = (int) $n['fixada'];
        return $n;
    }, $notasStmt->fetchAll());

    $evStmt = $pdo->prepare('SELECT e.id, e.acao, e.detalhes, e.criado_em, o.nome AS operador FROM plataforma_eventos e LEFT JOIN plataforma_operadores o ON o.id=e.operador_id WHERE e.empresa_id=:id ORDER BY e.criado_em DESC, e.id DESC LIMIT 60');
    $evStmt->execute($p);
    $eventos = $evStmt->fetchAll();

    $audStmt = $pdo->prepare('SELECT a.id, a.acao, a.entidade, a.entidade_id, a.detalhes, a.ip, a.criado_em, u.nome AS usuario FROM auditoria a LEFT JOIN usuarios u ON u.id=a.usuario_id WHERE a.empresa_id=:id ORDER BY a.criado_em DESC, a.id DESC LIMIT 80');
    $audStmt->execute($p);
    $auditoria = $audStmt->fetchAll();

    json_response([
        'ok' => true,
        'cliente' => $emp,
        'kpis' => $kpis,
        'caixa_aberto' => $caixa,
        'whatsapp_canal' => $canal,
        'serie_vendas' => $serie,
        'top_produtos' => $topProdutos,
        'usuarios' => $usuarios,
        'faturas' => $faturas,
        'notas' => $notas,
        'eventos' => $eventos,
        'auditoria' => $auditoria,
    ]);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_response(['ok' => false, 'mensagem' => 'Método não permitido.'], 405);
}

$b = request_json();
$acao = texto($b['acao'] ?? '', 40);

// Ações em lote (sem cliente específico)
if ($acao === 'suspender_inadimplentes') {
    $tolerancia = max(0, min(120, (int) ($b['dias_tolerancia'] ?? 5)));
    $limite = date('Y-m-d', strtotime("-{$tolerancia} days"));
    $stmt = $pdo->prepare(
        "SELECT DISTINCT e.id, e.nome FROM empresas e
         JOIN plataforma_faturas f ON f.empresa_id=e.id
         WHERE e.ativo=1 AND f.status IN ('pendente','atrasado') AND f.vencimento < :limite"
    );
    $stmt->execute(['limite' => $limite]);
    $alvos = $stmt->fetchAll();
    $motivo = "Suspensão automática: fatura vencida há mais de {$tolerancia} dia(s).";
    $upd = $pdo->prepare('UPDATE empresas SET ativo=0, motivo_suspensao=:motivo, suspensa_em=CURRENT_TIMESTAMP WHERE id=:id');
    $sess = $pdo->prepare('UPDATE usuarios SET sessao_versao = sessao_versao + 1 WHERE empresa_id=:id');
    foreach ($alvos as $a) {
        $upd->execute(['motivo' => $motivo, 'id' => (int) $a['id']]);
        $sess->execute(['id' => (int) $a['id']]);
        registrar_evento_plataforma($op, 'CLIENTE_SUSPENSO_INADIMPLENCIA', (int) $a['id'], ['tolerancia_dias' => $tolerancia]);
    }
    json_response(['ok' => true, 'suspensos' => count($alvos), 'clientes' => array_column($alvos, 'nome')]);
}

if ($acao === 'excluir_nota' || $acao === 'fixar_nota') {
    $notaId = (int) ($b['id'] ?? 0);
    $n = $pdo->prepare('SELECT id, empresa_id, fixada FROM plataforma_notas WHERE id=:id');
    $n->execute(['id' => $notaId]);
    $nota = $n->fetch();
    if (!$nota) {
        json_response(['ok' => false, 'mensagem' => 'Nota não encontrada.'], 404);
    }
    if ($acao === 'excluir_nota') {
        $pdo->prepare('DELETE FROM plataforma_notas WHERE id=:id')->execute(['id' => $notaId]);
        registrar_evento_plataforma($op, 'NOTA_EXCLUIDA', (int) $nota['empresa_id'], ['nota_id' => $notaId]);
    } else {
        $pdo->prepare('UPDATE plataforma_notas SET fixada=:f WHERE id=:id')->execute(['f' => (int) $nota['fixada'] ? 0 : 1, 'id' => $notaId]);
    }
    json_response(['ok' => true]);
}

$empresaId = (int) ($b['empresa_id'] ?? 0);
$emp = cliente_buscar($pdo, $empresaId);

switch ($acao) {
    case 'nota':
        $textoNota = texto($b['texto'] ?? '', 4000);
        if ($textoNota === '') {
            json_response(['ok' => false, 'mensagem' => 'Escreva a anotação.'], 422);
        }
        $pdo->prepare('INSERT INTO plataforma_notas (empresa_id, operador_id, texto, fixada) VALUES (:e,:o,:t,:f)')
            ->execute(['e' => $empresaId, 'o' => (int) $op['id'], 't' => $textoNota, 'f' => !empty($b['fixada']) ? 1 : 0]);
        registrar_evento_plataforma($op, 'NOTA_ADICIONADA', $empresaId);
        json_response(['ok' => true], 201);

    case 'suspender':
        $motivo = texto($b['motivo'] ?? '', 500);
        if ($motivo === '') {
            json_response(['ok' => false, 'mensagem' => 'Informe o motivo da suspensão (fica registrado no histórico).'], 422);
        }
        $pdo->prepare('UPDATE empresas SET ativo=0, motivo_suspensao=:m, suspensa_em=CURRENT_TIMESTAMP WHERE id=:id')->execute(['m' => $motivo, 'id' => $empresaId]);
        $pdo->prepare('UPDATE usuarios SET sessao_versao = sessao_versao + 1 WHERE empresa_id=:id')->execute(['id' => $empresaId]);
        registrar_evento_plataforma($op, 'CLIENTE_SUSPENSO', $empresaId, ['motivo' => $motivo]);
        json_response(['ok' => true]);

    case 'reativar':
        $pdo->prepare('UPDATE empresas SET ativo=1, motivo_suspensao=NULL, suspensa_em=NULL WHERE id=:id')->execute(['id' => $empresaId]);
        registrar_evento_plataforma($op, 'CLIENTE_REATIVADO', $empresaId);
        json_response(['ok' => true]);

    case 'encerrar_sessoes':
        $pdo->prepare('UPDATE usuarios SET sessao_versao = sessao_versao + 1 WHERE empresa_id=:id')->execute(['id' => $empresaId]);
        registrar_evento_plataforma($op, 'SESSOES_CLIENTE_ENCERRADAS', $empresaId);
        json_response(['ok' => true, 'mensagem' => 'Todas as sessões dos usuários deste cliente foram encerradas.']);

    case 'plano':
        $plano = texto($b['plano'] ?? ($emp['plano'] ?? 'essencial'), 40) ?: 'essencial';
        $dadosPlano = [
            'plano' => $plano,
            'valor' => max(0.0, round((float) ($b['valor_mensal'] ?? $emp['valor_mensal']), 2)),
            'lu' => max(0, min(100000, (int) ($b['limite_usuarios'] ?? 0))),
            'lp' => max(0, min(10000000, (int) ($b['limite_produtos'] ?? 0))),
            'rw' => !empty($b['recurso_whatsapp']) ? 1 : 0,
            'ri' => !empty($b['recurso_importacao']) ? 1 : 0,
            'cx' => !empty($b['exigir_caixa_aberto']) ? 1 : 0,
            'dia' => max(1, min(28, (int) ($b['dia_vencimento'] ?? 10))),
            'id' => $empresaId,
        ];
        $pdo->prepare('UPDATE empresas SET plano=:plano, valor_mensal=:valor, limite_usuarios=:lu, limite_produtos=:lp, recurso_whatsapp=:rw, recurso_importacao=:ri, exigir_caixa_aberto=:cx, dia_vencimento=:dia WHERE id=:id')
            ->execute($dadosPlano);
        unset($dadosPlano['id']);
        registrar_evento_plataforma($op, 'PLANO_ATUALIZADO', $empresaId, $dadosPlano);
        json_response(['ok' => true]);

    case 'aviso':
        $aviso = texto($b['aviso_cliente'] ?? '', 600);
        $pdo->prepare('UPDATE empresas SET aviso_cliente=:a WHERE id=:id')->execute(['a' => $aviso !== '' ? $aviso : null, 'id' => $empresaId]);
        registrar_evento_plataforma($op, $aviso !== '' ? 'AVISO_PUBLICADO' : 'AVISO_REMOVIDO', $empresaId, ['aviso' => $aviso]);
        json_response(['ok' => true]);

    case 'renovar_contrato':
        $meses = max(1, min(60, (int) ($b['meses'] ?? 12)));
        $base = box_parse_date($emp['contrato_vencimento'] ?? '') ?: date('Y-m-d');
        if ($base < date('Y-m-d')) {
            $base = date('Y-m-d');
        }
        $novo = (new DateTimeImmutable($base))->modify("+{$meses} months")->format('Y-m-d');
        $inicio = box_parse_date($emp['contrato_inicio'] ?? '') ?: date('Y-m-d');
        $pdo->prepare('UPDATE empresas SET contrato_inicio=:i, contrato_vencimento=:v WHERE id=:id')->execute(['i' => $inicio, 'v' => $novo, 'id' => $empresaId]);
        registrar_evento_plataforma($op, 'CONTRATO_RENOVADO', $empresaId, ['meses' => $meses, 'novo_vencimento' => $novo]);
        json_response(['ok' => true, 'contrato_vencimento' => $novo]);

    case 'acessar_suporte':
        if ((int) $emp['ativo'] !== 1) {
            json_response(['ok' => false, 'mensagem' => 'Reative o cliente antes de acessar o BOX em modo suporte.'], 409);
        }
        $usuarioId = (int) ($b['usuario_id'] ?? 0);
        $sql = "SELECT id, empresa_id, sessao_versao FROM usuarios WHERE empresa_id=:e AND ativo=1";
        $params = ['e' => $empresaId];
        if ($usuarioId > 0) {
            $sql .= ' AND id=:u';
            $params['u'] = $usuarioId;
        } else {
            $sql .= " AND perfil='gestor'";
        }
        $sql .= ' ORDER BY id LIMIT 1';
        $uStmt = $pdo->prepare($sql);
        $uStmt->execute($params);
        $alvo = $uStmt->fetch();
        if (!$alvo) {
            json_response(['ok' => false, 'mensagem' => 'Nenhum usuário gestor ativo neste cliente. Crie um gestor antes de acessar.'], 409);
        }
        $_SESSION['box_usuario'] = [
            'id' => (int) $alvo['id'],
            'empresa_id' => (int) $alvo['empresa_id'],
            'sessao_versao' => (int) ($alvo['sessao_versao'] ?? 1),
        ];
        $_SESSION['box_suporte'] = [
            'operador_id' => (int) $op['id'],
            'empresa_id' => $empresaId,
            'iniciado_em' => date('Y-m-d H:i:s'),
        ];
        $pdo->prepare('INSERT INTO auditoria (empresa_id, usuario_id, acao, entidade, entidade_id, detalhes, ip) VALUES (:e,:u,:a,:en,:eid,:d,:ip)')
            ->execute([
                'e' => $empresaId,
                'u' => (int) $alvo['id'],
                'a' => 'ACESSO_SUPORTE_PLATAFORMA',
                'en' => 'operador',
                'eid' => (int) $op['id'],
                'd' => json_encode(['operador' => $op['nome']], JSON_UNESCAPED_UNICODE),
                'ip' => box_client_ip(),
            ]);
        registrar_evento_plataforma($op, 'SUPORTE_ACESSO_INICIADO', $empresaId, ['usuario_id' => (int) $alvo['id']]);
        json_response(['ok' => true, 'redirect' => '/']);

    case 'excluir':
        $confirmacao = texto($b['confirmacao'] ?? '', 80);
        if ((int) $emp['ativo'] === 1) {
            json_response(['ok' => false, 'mensagem' => 'Por segurança, suspenda o cliente antes de excluí-lo definitivamente.'], 409);
        }
        if ($confirmacao === '' || mb_strtolower($confirmacao) !== mb_strtolower((string) $emp['slug'])) {
            json_response(['ok' => false, 'mensagem' => 'Confirmação inválida: digite exatamente o código de acesso do cliente.'], 422);
        }
        $imgStmt = $pdo->prepare('SELECT i.url FROM produto_imagens i JOIN produtos p ON p.id=i.produto_id WHERE p.empresa_id=:id');
        $imgStmt->execute(['id' => $empresaId]);
        $imagens = $imgStmt->fetchAll(PDO::FETCH_COLUMN);
        try {
            $pdo->beginTransaction();
            $comandos = [
                'DELETE FROM venda_itens WHERE venda_id IN (SELECT id FROM vendas WHERE empresa_id=:id)',
                'DELETE FROM reservas_estoque WHERE empresa_id=:id',
                'DELETE FROM caixa_movimentacoes WHERE empresa_id=:id',
                'DELETE FROM vendas WHERE empresa_id=:id',
                'DELETE FROM caixas WHERE empresa_id=:id',
                'DELETE FROM movimentacoes_estoque WHERE empresa_id=:id',
                'DELETE FROM produto_imagens WHERE produto_id IN (SELECT id FROM produtos WHERE empresa_id=:id)',
                'DELETE FROM produtos WHERE empresa_id=:id',
                'DELETE FROM clientes_loja WHERE empresa_id=:id',
                'DELETE FROM whatsapp_conversas WHERE empresa_id=:id',
                'DELETE FROM whatsapp_canais WHERE empresa_id=:id',
                'DELETE FROM auditoria WHERE empresa_id=:id',
                'DELETE FROM usuarios WHERE empresa_id=:id',
                'DELETE FROM plataforma_faturas WHERE empresa_id=:id',
                'DELETE FROM plataforma_notas WHERE empresa_id=:id',
                'UPDATE plataforma_eventos SET empresa_id=NULL WHERE empresa_id=:id',
                'DELETE FROM empresas WHERE id=:id',
            ];
            foreach ($comandos as $sql) {
                $pdo->prepare($sql)->execute(['id' => $empresaId]);
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Falha ao excluir cliente: ' . $e->getMessage());
            json_response(['ok' => false, 'mensagem' => 'Não foi possível excluir o cliente. Nenhum dado foi removido.'], 500);
        }
        $raizUploads = realpath(__DIR__ . '/../../uploads/produtos');
        foreach ($imagens as $url) {
            $arquivo = realpath(__DIR__ . '/../..' . (string) $url);
            if ($raizUploads && $arquivo && str_starts_with($arquivo, $raizUploads . DIRECTORY_SEPARATOR)) {
                @unlink($arquivo);
            }
        }
        registrar_evento_plataforma($op, 'CLIENTE_EXCLUIDO', null, ['empresa_id' => $empresaId, 'nome' => $emp['nome'], 'slug' => $emp['slug']]);
        json_response(['ok' => true]);
}

json_response(['ok' => false, 'mensagem' => 'Ação inválida.'], 422);
