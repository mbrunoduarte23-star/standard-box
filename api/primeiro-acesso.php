<?php
declare(strict_types=1);

require_once __DIR__ . '/_bootstrap.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_response(['ok' => false, 'mensagem' => 'Método não permitido.'], 405);
}

$ip = box_client_ip();
$chaveRate = 'solicitacao:ip:' . $ip;
box_rate_limit_check($chaveRate, 3, 600, 120);

$body = request_json();
$nome = texto($body['nome'] ?? '', 160);
$cargo = texto($body['cargo'] ?? '', 100);
$telefone = texto($body['telefone'] ?? '', 40);
$email = texto($body['email'] ?? '', 180);
$empresa = texto($body['empresa'] ?? '', 160);
$observacoes = texto($body['observacoes'] ?? '', 600);
$confirmouGestor = !empty($body['confirmou_gestor']);

if ($nome === '' || $cargo !== 'gestor' || $telefone === '' || $email === '' || $empresa === '') {
    json_response(['ok' => false, 'mensagem' => 'Esta solicitação é exclusiva para gestores de novas empresas. Preencha todos os campos obrigatórios.'], 422);
}
if (!$confirmouGestor) {
    json_response(['ok' => false, 'mensagem' => 'Confirme que você é o gestor responsável pela nova empresa.'], 422);
}
$digitosTelefone = preg_replace('/\D+/', '', $telefone) ?? '';
if (strlen($digitosTelefone) < 8) {
    json_response(['ok' => false, 'mensagem' => 'Informe um telefone ou WhatsApp válido.'], 422);
}
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    json_response(['ok' => false, 'mensagem' => 'Informe um e-mail válido.'], 422);
}

$pdo = box_db();
$stmt = $pdo->prepare(
    'INSERT INTO solicitacoes_acesso (nome, cargo, telefone, email, empresa, observacoes, confirmou_gestor, ip, user_agent)
     VALUES (:nome,:cargo,:telefone,:email,:empresa,:observacoes,:confirmou_gestor,:ip,:user_agent)'
);
$stmt->execute([
    'nome' => $nome,
    'cargo' => $cargo,
    'telefone' => $telefone,
    'email' => $email,
    'empresa' => $empresa,
    'observacoes' => $observacoes !== '' ? $observacoes : null,
    'confirmou_gestor' => 1,
    'ip' => $ip,
    'user_agent' => texto($_SERVER['HTTP_USER_AGENT'] ?? '', 500),
]);
$protocolo = (int) $pdo->lastInsertId();
box_rate_limit_hit($chaveRate, 3, 600, 120);

json_response([
    'ok' => true,
    'protocolo' => $protocolo,
    'mensagem' => 'Solicitação registrada com sucesso! A equipe StandardBox fará a conferência do cadastro e entrará em contato.',
], 201);
