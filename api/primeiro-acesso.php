<?php
declare(strict_types=1);
require_once __DIR__ . '/_bootstrap.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_response(['ok' => false, 'mensagem' => 'Método não permitido.'], 405);
}

$agora = time();
if (!empty($_SESSION['box_solicitacao_acesso_ate']) && $agora < (int) $_SESSION['box_solicitacao_acesso_ate']) {
    json_response(['ok' => false, 'mensagem' => 'Aguarde alguns segundos antes de enviar outra solicitação.'], 429);
}

$body = request_json();
$nome = texto($body['nome'] ?? '', 160);
$cargo = texto($body['cargo'] ?? '', 100);
$telefone = texto($body['telefone'] ?? '', 40);
$email = texto($body['email'] ?? '', 180);
$empresa = texto($body['empresa'] ?? '', 160);
$confirmouGestor = !empty($body['confirmou_gestor']);

if ($nome === '' || $cargo !== 'gestor' || $telefone === '' || $email === '' || $empresa === '') {
    json_response(['ok' => false, 'mensagem' => 'Esta solicitação é exclusiva para gestores de novas empresas.'], 422);
}
if (!$confirmouGestor) {
    json_response(['ok' => false, 'mensagem' => 'Confirme que você é o gestor responsável pela nova empresa.'], 422);
}
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    json_response(['ok' => false, 'mensagem' => 'Informe um e-mail válido.'], 422);
}

$stmt = box_db()->prepare(
    'INSERT INTO solicitacoes_acesso (nome, cargo, telefone, email, empresa, confirmou_gestor, ip, user_agent)
     VALUES (:nome,:cargo,:telefone,:email,:empresa,:confirmou_gestor,:ip,:user_agent)'
);
$stmt->execute([
    'nome' => $nome,
    'cargo' => $cargo,
    'telefone' => $telefone,
    'email' => $email,
    'empresa' => $empresa,
    'confirmou_gestor' => 1,
    'ip' => $_SERVER['REMOTE_ADDR'] ?? null,
    'user_agent' => texto($_SERVER['HTTP_USER_AGENT'] ?? '', 500),
]);
$_SESSION['box_solicitacao_acesso_ate'] = $agora + 60;
json_response(['ok' => true, 'mensagem' => 'Solicitação enviada. A equipe responsável fará o cadastro e entrará em contato.'], 201);
