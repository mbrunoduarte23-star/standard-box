<?php
declare(strict_types=1);
require_once __DIR__ . '/_bootstrap.php';
$op=exigir_operador(); $pdo=box_db();
if($_SERVER['REQUEST_METHOD']==='GET') { $stmt=$pdo->query('SELECT id,nome,ativo,email_contato,telefone_contato,documento,plano,valor_mensal,contrato_inicio,contrato_vencimento,observacoes,criado_em,ultimo_acesso FROM empresas ORDER BY nome'); json_response(['ok'=>true,'clientes'=>$stmt->fetchAll()]); }
if($_SERVER['REQUEST_METHOD']!=='POST') json_response(['ok'=>false,'mensagem'=>'Método não permitido.'],405);
$b=request_json(); $id=(int)($b['id']??0); $nome=texto($b['nome']??'',160); if($nome==='') json_response(['ok'=>false,'mensagem'=>'Nome do cliente é obrigatório.'],422);
$dados=['nome'=>$nome,'ativo'=>!empty($b['ativo'])?1:0,'email'=>texto($b['email_contato']??'',180),'telefone'=>texto($b['telefone_contato']??'',40),'documento'=>texto($b['documento']??'',40),'plano'=>texto($b['plano']??'essencial',40)?:'essencial','valor'=>(float)($b['valor_mensal']??0),'inicio'=>texto($b['contrato_inicio']??'',10)?:null,'vencimento'=>texto($b['contrato_vencimento']??'',10)?:null,'observacoes'=>texto($b['observacoes']??'',5000)];
if($id>0){$stmt=$pdo->prepare('UPDATE empresas SET nome=:nome,ativo=:ativo,email_contato=:email,telefone_contato=:telefone,documento=:documento,plano=:plano,valor_mensal=:valor,contrato_inicio=:inicio,contrato_vencimento=:vencimento,observacoes=:observacoes WHERE id=:id');$stmt->execute($dados+['id'=>$id]);if($stmt->rowCount()===0)json_response(['ok'=>false,'mensagem'=>'Cliente não encontrado.'],404);registrar_evento_plataforma($op,'CLIENTE_ATUALIZADO',$id,['nome'=>$nome]);}
else{$stmt=$pdo->prepare('INSERT INTO empresas (nome,ativo,email_contato,telefone_contato,documento,plano,valor_mensal,contrato_inicio,contrato_vencimento,observacoes) VALUES (:nome,:ativo,:email,:telefone,:documento,:plano,:valor,:inicio,:vencimento,:observacoes)');$stmt->execute($dados);$id=(int)$pdo->lastInsertId();registrar_evento_plataforma($op,'CLIENTE_CRIADO',$id,['nome'=>$nome]);}
$stmt=$pdo->prepare('SELECT * FROM empresas WHERE id=:id');$stmt->execute(['id'=>$id]);json_response(['ok'=>true,'cliente'=>$stmt->fetch()]);
