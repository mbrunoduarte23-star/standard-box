<?php
declare(strict_types=1);

require_once __DIR__ . '/_bootstrap.php';

$usuario = exigir_gestor();
$pdo = box_db();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_response(['ok' => false, 'mensagem' => 'Método não permitido.'], 405);
}

$body = request_json();
$empresaId = empresa_id_autorizada($usuario, $body['empresa_id'] ?? $_REQUEST['empresa_id'] ?? null);
box_exigir_recurso($empresaId, 'importacao');
$linhas = $body['produtos'] ?? [];
if (!is_array($linhas) || count($linhas) === 0 || count($linhas) > 2000) {
    json_response(['ok' => false, 'mensagem' => 'Envie entre 1 e 2.000 produtos válidos.'], 422);
}

try {
    $pdo->beginTransaction();
    $stmt = $pdo->prepare(
        'INSERT INTO produtos (empresa_id, codigo, nome, marca, categoria, preco_custo, preco_venda, estoque_atual, estoque_minimo, unidade, descricao, lote, data_vencimento, ativo)
         VALUES (:empresa,:codigo,:nome,:marca,:categoria,:custo,:venda,:estoque,:min,:unidade,:descricao,:lote,:validade,1)
         ON CONFLICT (empresa_id, codigo) DO UPDATE SET
            nome=EXCLUDED.nome,
            marca=EXCLUDED.marca,
            categoria=EXCLUDED.categoria,
            preco_custo=EXCLUDED.preco_custo,
            preco_venda=EXCLUDED.preco_venda,
            estoque_minimo=EXCLUDED.estoque_minimo,
            unidade=EXCLUDED.unidade,
            descricao=EXCLUDED.descricao,
            lote=EXCLUDED.lote,
            data_vencimento=EXCLUDED.data_vencimento,
            ativo=1,
            atualizado_em=CURRENT_TIMESTAMP'
    );
    $erros = [];
    $ok = 0;
    foreach ($linhas as $i => $p) {
        if (!is_array($p)) {
            $erros[] = ['linha' => $i + 1, 'erro' => 'Linha inválida'];
            continue;
        }
        $codigo = texto($p['codigo'] ?? $p['Código'] ?? '', 80);
        $nome = texto($p['nome'] ?? $p['Produto'] ?? '', 180);
        if ($codigo === '' || $nome === '') {
            $erros[] = ['linha' => $i + 1, 'erro' => 'Código e nome obrigatórios'];
            continue;
        }
        $validadeRaw = trim((string) ($p['data_vencimento'] ?? $p['Data de vencimento'] ?? ''));
        $validade = null;
        if ($validadeRaw !== '') {
            $validade = box_parse_date($validadeRaw);
            if ($validade === null) {
                $erros[] = ['linha' => $i + 1, 'erro' => "Data de vencimento inválida ({$validadeRaw})"];
                continue;
            }
        }

        $parseNumero = static function (mixed $v): float {
            if (is_string($v)) {
                $v = str_replace(['R$', ' '], '', trim($v));
                if (str_contains($v, ',')) {
                    $v = str_replace('.', '', $v);
                    $v = str_replace(',', '.', $v);
                }
            }
            return max(0.0, (float) $v);
        };

        $stmt->execute([
            'empresa' => $empresaId,
            'codigo' => $codigo,
            'nome' => $nome,
            'marca' => texto($p['marca'] ?? $p['Marca'] ?? '', 120),
            'categoria' => texto($p['categoria'] ?? $p['Categoria'] ?? '', 120),
            'custo' => $parseNumero($p['preco_custo'] ?? $p['Preço de custo'] ?? 0),
            'venda' => $parseNumero($p['preco_venda'] ?? $p['Preço de venda'] ?? 0),
            'estoque' => $parseNumero($p['estoque_atual'] ?? $p['Estoque atual'] ?? 0),
            'min' => $parseNumero($p['estoque_minimo'] ?? $p['Estoque mínimo'] ?? 0),
            'unidade' => texto($p['unidade'] ?? $p['Unidade'] ?? 'un', 20) ?: 'un',
            'descricao' => texto($p['descricao'] ?? $p['Descrição'] ?? '', 5000),
            'lote' => texto($p['lote'] ?? $p['Lote'] ?? '', 120),
            'validade' => $validade,
        ]);
        $ok++;
    }
    $cfgLimite = box_empresa_config($empresaId)['limite_produtos'];
    if ($cfgLimite > 0) {
        $cnt = $pdo->prepare('SELECT COUNT(*) FROM produtos WHERE empresa_id=:id AND ativo=1');
        $cnt->execute(['id' => $empresaId]);
        if ((int) $cnt->fetchColumn() > $cfgLimite) {
            $pdo->rollBack();
            json_response(['ok' => false, 'mensagem' => "A importação ultrapassaria o limite do plano ({$cfgLimite} produtos ativos). Fale com o suporte StandardBox para ampliar o plano."], 403);
        }
    }
    $pdo->commit();
    registrar_auditoria($usuario, 'IMPORTACAO_CATALOGO', 'produto', null, ['processados' => $ok, 'erros' => count($erros)]);
    json_response(['ok' => true, 'processados' => $ok, 'erros' => $erros]);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    throw $e;
}
