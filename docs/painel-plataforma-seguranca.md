# Painel da plataforma e segurança

## Painel interno

O painel interno está disponível em `/painel.html`. Ele usa a tabela `plataforma_operadores` e uma sessão diferente da sessão das lojas. Uma conta de cliente não consegue acessar os endpoints de plataforma.

Para criar o primeiro operador no deploy, configure no Render:

- `BOX_PLATFORM_LOGIN`
- `BOX_PLATFORM_PASSWORD`
- `BOX_PLATFORM_NAME` (opcional)

A senha deve ter pelo menos 10 caracteres, com letra maiúscula, minúscula e número. O seed cria o operador apenas quando as variáveis estão preenchidas e não substitui a senha posteriormente.

## Informações monitoradas

O painel apresenta clientes ativos e suspensos, plano, mensalidade, vencimento do contrato, situação de vencimento, número de usuários, produtos ativos, vendas dos últimos 30 dias, último acesso e MRR contratado.

## Solicitações e senhas

- O link “Primeiro acesso? Contate o administrador” da tela principal é exclusivo para gestores de novas empresas e abre um formulário com nome, cargo, telefone, e-mail e empresa.
- O envio exige confirmação explícita de que a pessoa é o gestor responsável; essa confirmação fica salva na solicitação para auditoria.
- Cada solicitação é gravada em `solicitacoes_acesso`, com status pendente, atendida ou arquivada, e aparece na aba “Solicitações de acesso” do painel.
- A ação “Abrir cadastro” preenche o cadastro de cliente com os dados recebidos; o operador pode concluir ou ajustar o cadastro antes de salvar.
- A aba “Usuários e senhas” lista os usuários de cada cliente e permite redefinir a senha de funcionários e gestores pela equipe da plataforma.
- Senhas nunca são armazenadas em texto puro: a API aplica a política de senha forte e grava somente `password_hash`.

## Segurança aplicada

- Sessões distintas para clientes e operadores da plataforma.
- Sessão expira após período de inatividade.
- Cookies HTTP-only, Secure quando o acesso é HTTPS e SameSite Lax.
- Bloqueio temporário após tentativas repetidas de login.
- Senhas novas com tamanho e complexidade mínimos.
- Produtos e vendas sempre vinculados à empresa da sessão.
- Empresas suspensas não permitem login de seus usuários.
- Cabeçalhos `X-Content-Type-Options`, `X-Frame-Options`, `Referrer-Policy` e `Permissions-Policy`.
- Proteção de origem nas operações que alteram dados.
- Auditoria de operações comerciais e eventos administrativos.
- Health check verifica a conexão real com o banco.
- Webhook WhatsApp exige assinatura HMAC e possui idempotência.

## Próximas medidas para produção

Antes de vender o BOX em escala, ainda é recomendado colocar o Render atrás de um domínio com HTTPS gerenciado, configurar alertas de erro, backup automático com teste de restauração, rate limit por IP em proxy/WAF, rotação periódica de segredos, MFA para operadores da plataforma e revisão de dependências.
