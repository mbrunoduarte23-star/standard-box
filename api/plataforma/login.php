<?php
declare(strict_types=1);
require_once __DIR__ . '/_bootstrap.php';
if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_response(['ok'=>false,'mensagem'=>'Método não permitido.'],405);
$body=request_json();
if (!empty($_SESSION['platform_bloqueado_ate']) && time() < (int)$_SESSION['platform_bloqueado_ate']) json_response(['ok'=>false,'mensagem'=>'Muitas tentativas. Aguarde alguns segundos.'],429);
$login=texto($body['login']??'',120); $senha=(string)($body['senha']??'');
if ($login==='' || $senha==='') json_response(['ok'=>false,'mensagem'=>'Login e senha são obrigatórios.'],422);
$stmt=box_db()->prepare('SELECT id,nome,login,senha_hash,ativo FROM plataforma_operadores WHERE login=:login AND ativo=1 LIMIT 1'); $stmt->execute(['login'=>$login]); $op=$stmt->fetch();
if (!$op || !password_verify($senha,$op['senha_hash'])) { $_SESSION['platform_falhas']=((int)($_SESSION['platform_falhas']??0))+1; if($_SESSION['platform_falhas']>=5){$_SESSION['platform_bloqueado_ate']=time()+60;$_SESSION['platform_falhas']=0;} usleep(350000); json_response(['ok'=>false,'mensagem'=>'Credenciais inválidas.'],401); }
$_SESSION['platform_falhas']=0; unset($_SESSION['platform_bloqueado_ate']); session_regenerate_id(true); unset($op['senha_hash']); $op['id']=(int)$op['id']; $_SESSION['box_plataforma']=$op; unset($_SESSION['box_usuario']);
json_response(['ok'=>true,'operador'=>$op]);
