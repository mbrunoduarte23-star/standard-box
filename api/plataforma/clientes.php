<?php
declare(strict_types=1);

require_once __DIR__ . '/_bootstrap.php';

$op = exigir_operador();
$pdo = box_db();

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $stmt = $pdo->query('SELECT id, nome, slug, ativo, email_contato, telefone_contato, documento, responsavel_nome, plano, valor_mensal, dia_vencimento, contrato_inicio, contrato_vencimento, observacoes, criado_em, ultimo_acesso FROM empresas ORDER BY nome');
    json_response(['ok' => true, 'clientes' => $stmt->fetchAll()]);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_response(['ok' => false, 'mensagem' => 'Método não permitido.'], 405);
}

$b = request_json();
$id = (int) ($b['id'] ?? 0);
$nome = texto($b['nome'] ?? '', 160);
if ($nome === '') {
    json_response(['ok' => false, 'mensagem' => 'Nome do cliente é obrigatório.'], 422);
}

$slugInformado = texto($b['slug'] ?? '', 60);
$slug = box_slugify($slugInformado !== '' ? $slugInformado : $nome);

$inicioRaw = trim((string) ($b['contrato_inicio'] ?? ''));
$vencRaw = trim((string) ($b['contrato_vencimento'] ?? ''));
$inicio = $inicioRaw !== '' ? box_parse_date($inicioRaw) : null;
$vencimento = $vencRaw !== '' ? box_parse_date($vencRaw) : null;
if (($inicioRaw !== '' && $inicio === null) || ($vencRaw !== '' && $vencimento === null)) {
    json_response(['ok' => false, 'mensagem' => 'Datas de contrato inválidas.'], 422);
}

$valorMensal = max(0.0, round((float) ($b['valor_mensal'] ?? 0), 2));
$ativo = !empty($b['ativo']) ? 1 : 0;

$dados = [
    'nome' => $nome,
    'slug' => $slug,
    'ativo' => $ativo,
    'email' => texto($b['email_contato'] ?? '', 180),
    'telefone' => texto($b['telefone_contato'] ?? '', 40),
    'documento' => texto($b['documento'] ?? '', 40),
    'plano' => texto($b['plano'] ?? 'essencial', 40) ?: 'essencial',
    'valor' => $valorMensal,
    'inicio' => $inicio,
    'vencimento' => $vencimento,
    'observacoes' => texto($b['observacoes'] ?? '', 5000),
    'responsavel' => texto($b['responsavel_nome'] ?? '', 160),
    'dia' => max(1, min(28, (int) ($b['dia_vencimento'] ?? 10))),
];
$solicitacaoId = (int) ($b['solicitacao_id'] ?? 0);

// Valida dados opcionais do gestor inicial ao criar uma nova empresa
$gestorNome = texto($b['gestor_nome'] ?? '', 160);
$gestorLogin = texto($b['gestor_login'] ?? '', 120);
$gestorSenha = (string) ($b['gestor_senha'] ?? '');
$criarGestor = $id === 0 && ($gestorNome !== '' || $gestorLogin !== '' || $gestorSenha !== '');
if ($criarGestor) {
    if ($gestorNome === '' || $gestorLogin === '' || !senha_forte($gestorSenha)) {
        json_response(['ok' => false, 'mensagem' => 'Para criar o gestor inicial, informe nome, login e senha forte (10+ caracteres, maiúscula, minúscula e número).'], 422);
    }
}

try {
    $pdo->beginTransaction();

    // Garante unicidade do slug
    $chkSlug = $pdo->prepare('SELECT id FROM empresas WHERE LOWER(COALESCE(slug, \'\')) = LOWER(:slug) AND id <> :id LIMIT 1');
    $chkSlug->execute(['slug' => $slug, 'id' => $id]);
    if ($chkSlug->fetch()) {
        $pdo->rollBack();
        json_response(['ok' => false, 'mensagem' => "O código de acesso '{$slug}' já está em uso por outro cliente."], 409);
    }

    if ($id > 0) {
        $atualStmt = $pdo->prepare('SELECT id, ativo FROM empresas WHERE id=:id');
        $atualStmt->execute(['id' => $id]);
        $atualEmp = $atualStmt->fetch();
        if (!$atualEmp) {
            $pdo->rollBack();
            json_response(['ok' => false, 'mensagem' => 'Cliente não encontrado.'], 404);
        }
        $novoAtivo = array_key_exists('ativo', $b) ? $ativo : (int) $atualEmp['ativo'];
        $dados['ativo'] = $novoAtivo;
        $stmt = $pdo->prepare(
            'UPDATE empresas
             SET nome=:nome, slug=:slug, ativo=:ativo, email_contato=:email, telefone_contato=:telefone,
                 documento=:documento, plano=:plano, valor_mensal=:valor, contrato_inicio=:inicio,
                 contrato_vencimento=:vencimento, observacoes=:observacoes, responsavel_nome=:responsavel,
                 dia_vencimento=:dia
             WHERE id=:id'
        );
        $stmt->execute($dados + ['id' => $id]);
        if ($novoAtivo === 0) {
            $pdo->prepare('UPDATE usuarios SET sessao_versao = sessao_versao + 1 WHERE empresa_id=:empresa_id')
                ->execute(['empresa_id' => $id]);
        }
        registrar_evento_plataforma($op, 'CLIENTE_ATUALIZADO', $id, ['nome' => $nome, 'slug' => $slug, 'ativo' => $novoAtivo]);
    } else {
        $stmt = $pdo->prepare(
            'INSERT INTO empresas (nome, slug, ativo, email_contato, telefone_contato, documento, plano, valor_mensal, contrato_inicio, contrato_vencimento, observacoes, responsavel_nome, dia_vencimento, limite_usuarios, limite_produtos, recurso_whatsapp, recurso_importacao)
             VALUES (:nome,:slug,:ativo,:email,:telefone,:documento,:plano,:valor,:inicio,:vencimento,:observacoes,:responsavel,:dia,:lu,:lp,:rw,:ri)'
        );
        $stmt->execute($dados + [
            'lu' => max(0, (int) ($b['limite_usuarios'] ?? 0)),
            'lp' => max(0, (int) ($b['limite_produtos'] ?? 0)),
            'rw' => array_key_exists('recurso_whatsapp', $b) ? (!empty($b['recurso_whatsapp']) ? 1 : 0) : 1,
            'ri' => array_key_exists('recurso_importacao', $b) ? (!empty($b['recurso_importacao']) ? 1 : 0) : 1,
        ]);
        $id = (int) $pdo->lastInsertId();

        if ($criarGestor) {
            $pdo->prepare("INSERT INTO usuarios (empresa_id, nome, login, senha_hash, perfil, limite_desconto, ativo) VALUES (:empresa,:nome,:login,:senha,'gestor',100,1)")
                ->execute([
                    'empresa' => $id,
                    'nome' => $gestorNome,
                    'login' => $gestorLogin,
                    'senha' => password_hash($gestorSenha, PASSWORD_DEFAULT),
                ]);
        }
        if ($solicitacaoId > 0) {
            $pdo->prepare("UPDATE solicitacoes_acesso SET status='atendida', atualizado_em=CURRENT_TIMESTAMP, atendida_por=:op WHERE id=:id")
                ->execute(['op' => (int) $op['id'], 'id' => $solicitacaoId]);
        }
        registrar_evento_plataforma($op, 'CLIENTE_CRIADO', $id, ['nome' => $nome, 'slug' => $slug, 'gestor_criado' => $criarGestor, 'solicitacao_id' => $solicitacaoId ?: null]);
    }

    $pdo->commit();
    $stmt = $pdo->prepare('SELECT * FROM empresas WHERE id=:id');
    $stmt->execute(['id' => $id]);
    json_response(['ok' => true, 'cliente' => $stmt->fetch()], empty($b['id']) ? 201 : 200);
} catch (PDOException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    if (box_is_unique_violation($e)) {
        json_response(['ok' => false, 'mensagem' => 'Código de empresa ou login de gestor já existente.'], 409);
    }
    throw $e;
}
