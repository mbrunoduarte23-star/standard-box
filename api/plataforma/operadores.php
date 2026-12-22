<?php
declare(strict_types=1);

/**
 * Gestão da equipe da plataforma (operadores) e troca da própria senha.
 */

require_once __DIR__ . '/_bootstrap.php';

$op = exigir_operador();
$pdo = box_db();

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $stmt = $pdo->query(
        "SELECT o.id, o.nome, o.login, o.ativo, o.criado_em,
                (SELECT MAX(e.criado_em) FROM plataforma_eventos e WHERE e.operador_id=o.id AND e.acao='LOGIN_PLATAFORMA') AS ultimo_login
         FROM plataforma_operadores o ORDER BY o.ativo DESC, o.nome"
    );
    $lista = array_map(static function (array $o): array {
        $o['id'] = (int) $o['id'];
        $o['ativo'] = (int) $o['ativo'];
        return $o;
    }, $stmt->fetchAll());
    json_response(['ok' => true, 'operadores' => $lista, 'eu' => (int) $op['id']]);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_response(['ok' => false, 'mensagem' => 'Método não permitido.'], 405);
}

$b = request_json();
$acao = texto($b['acao'] ?? '', 30);
$msgSenha = 'A senha deve ter pelo menos 10 caracteres, uma letra maiúscula, uma minúscula e um número.';

if ($acao === 'criar') {
    $nome = texto($b['nome'] ?? '', 160);
    $login = texto($b['login'] ?? '', 120);
    $senha = (string) ($b['senha'] ?? '');
    if ($nome === '' || $login === '' || !preg_match('/^[A-Za-z0-9._-]{3,60}$/', $login)) {
        json_response(['ok' => false, 'mensagem' => 'Informe nome e um login válido (3-60 letras, números, ponto, hífen ou sublinhado).'], 422);
    }
    if (!senha_forte($senha)) {
        json_response(['ok' => false, 'mensagem' => $msgSenha], 422);
    }
    try {
        $pdo->prepare('INSERT INTO plataforma_operadores (nome, login, senha_hash, ativo) VALUES (:n,:l,:s,1)')
            ->execute(['n' => $nome, 'l' => $login, 's' => password_hash($senha, PASSWORD_DEFAULT)]);
    } catch (PDOException $e) {
        if (box_is_unique_violation($e)) {
            json_response(['ok' => false, 'mensagem' => 'Já existe um operador com este login.'], 409);
        }
        throw $e;
    }
    registrar_evento_plataforma($op, 'OPERADOR_CRIADO', null, ['login' => $login]);
    json_response(['ok' => true], 201);
}

if ($acao === 'minha_senha') {
    $atual = (string) ($b['senha_atual'] ?? '');
    $nova = (string) ($b['nova_senha'] ?? '');
    $s = $pdo->prepare('SELECT senha_hash, sessao_versao FROM plataforma_operadores WHERE id=:id');
    $s->execute(['id' => (int) $op['id']]);
    $row = $s->fetch();
    if (!$row || !password_verify($atual, (string) $row['senha_hash'])) {
        json_response(['ok' => false, 'mensagem' => 'Senha atual incorreta.'], 422);
    }
    if (!senha_forte($nova)) {
        json_response(['ok' => false, 'mensagem' => $msgSenha], 422);
    }
    $pdo->prepare('UPDATE plataforma_operadores SET senha_hash=:s, sessao_versao = sessao_versao + 1 WHERE id=:id')
        ->execute(['s' => password_hash($nova, PASSWORD_DEFAULT), 'id' => (int) $op['id']]);
    // Mantém esta sessão válida; demais sessões do operador são encerradas
    $_SESSION['box_plataforma']['sessao_versao'] = (int) $row['sessao_versao'] + 1;
    registrar_evento_plataforma($op, 'OPERADOR_SENHA_ALTERADA', null, ['proprio' => true]);
    json_response(['ok' => true, 'mensagem' => 'Senha alterada. Outras sessões foram encerradas.']);
}

$id = (int) ($b['id'] ?? 0);
$s = $pdo->prepare('SELECT id, login, ativo FROM plataforma_operadores WHERE id=:id');
$s->execute(['id' => $id]);
$alvo = $s->fetch();
if (!$alvo) {
    json_response(['ok' => false, 'mensagem' => 'Operador não encontrado.'], 404);
}

if ($acao === 'toggle') {
    if ($id === (int) $op['id']) {
        json_response(['ok' => false, 'mensagem' => 'Você não pode desativar o seu próprio acesso.'], 409);
    }
    $novo = (int) $alvo['ativo'] ? 0 : 1;
    if ($novo === 0) {
        $ativos = (int) $pdo->query('SELECT COUNT(*) FROM plataforma_operadores WHERE ativo=1')->fetchColumn();
        if ($ativos <= 1) {
            json_response(['ok' => false, 'mensagem' => 'É necessário manter ao menos um operador ativo.'], 409);
        }
    }
    $pdo->prepare('UPDATE plataforma_operadores SET ativo=:a, sessao_versao = sessao_versao + 1 WHERE id=:id')->execute(['a' => $novo, 'id' => $id]);
    registrar_evento_plataforma($op, 'OPERADOR_STATUS', null, ['login' => $alvo['login'], 'ativo' => $novo]);
    json_response(['ok' => true, 'ativo' => $novo]);
}

if ($acao === 'redefinir_senha') {
    $senha = (string) ($b['senha'] ?? '');
    if (!senha_forte($senha)) {
        json_response(['ok' => false, 'mensagem' => $msgSenha], 422);
    }
    $pdo->prepare('UPDATE plataforma_operadores SET senha_hash=:s, sessao_versao = sessao_versao + 1 WHERE id=:id')
        ->execute(['s' => password_hash($senha, PASSWORD_DEFAULT), 'id' => $id]);
    if ($id === (int) $op['id']) {
        $_SESSION['box_plataforma']['sessao_versao'] = (int) ($op['sessao_versao'] ?? 1) + 1;
    }
    registrar_evento_plataforma($op, 'OPERADOR_SENHA_REDEFINIDA', null, ['login' => $alvo['login']]);
    json_response(['ok' => true]);
}

json_response(['ok' => false, 'mensagem' => 'Ação inválida.'], 422);
