# Central de Controle da Plataforma ("Orbe") e Segurança

## Central interna (`/painel.html`)

A central interna está disponível em `/painel.html` (ou pelo botão **Nossa plataforma** na tela de login). Ela utiliza a tabela `plataforma_operadores`, tokens CSRF dedicados e sessão separada das lojas.

Variáveis de ambiente suportadas no deploy (Render / Docker) para criação inicial de operadores:

- `BOX_PLATFORM_LOGIN`, `BOX_PLATFORM_PASSWORD`, `BOX_PLATFORM_NAME`
- `BOX_PLATFORM_LOGIN_2`, `BOX_PLATFORM_PASSWORD_2`, `BOX_PLATFORM_NAME_2`
- `BOX_PLATFORM_OPERATORS` (JSON com lista de operadores)

Novos operadores também podem ser criados, desativados ou ter a senha redefinida diretamente na aba **Equipe da plataforma** dentro do painel.

## Recursos da Central 360° de Controle de Clientes

1. **Dashboard executivo clicável (8 KPIs)**: total de clientes, ativos, inadimplentes, contratos vencendo em 30 dias, solicitações pendentes, MRR contratado, total recebido no mês e GMV (vendas 30d das lojas).
2. **Gestão da carteira (`Clientes`)**:
   - Busca instantânea por nome, código (`slug`), responsável, e-mail, telefone ou CPF/CNPJ;
   - Filtros por status (`Ativos`, `Suspensos`, `Inadimplentes`, `Contrato vencendo/vencido`) e por plano;
   - Exportação da carteira filtrada em **CSV**;
   - **Suspensão automática em lote de inadimplentes** com dias de tolerância configuráveis.
3. **Drawer 360° por cliente (`🎛️ Controlar` / `api/plataforma/cliente.php`)**:
   - **Visão 360° & Operação**: vendas 7d/30d/90d, ticket médio, gráfico diário dos últimos 30 dias, top 5 produtos, caixa aberto no momento, estoque a preço de custo, status do canal WhatsApp, renovação rápida de contrato (`+1m`, `+6m`, `+12m`) e publicação de **comunicado no topo do BOX do cliente** (`aviso_cliente`);
   - **Plano, Limites & Módulos**: presets (`Essencial`, `Profissional`, `Premium`) e controle individual de mensalidade, dia fixo de vencimento, limite de usuários ativos, limite de produtos ativos, liberação do módulo WhatsApp, liberação de importação Excel e exigência de caixa aberto no PDV — todos aplicados em tempo real nas APIs do BOX;
   - **Usuários & Sessões**: criação e edição de usuários (perfil gestor/funcionário e limite de desconto), gerador de senha forte, invalidação imediata de sessão individual ou de toda a empresa e **Modo Suporte**;
   - **Modo Suporte (`🛠️ Acessar BOX`)**: permite ao operador autenticado entrar no BOX do cliente (como gestor ou usuário específico) com tarja de identificação visível, registro duplo de auditoria (`ACESSO_SUPORTE_PLATAFORMA` e `SUPORTE_ACESSO_INICIADO`) e retorno em 1 clique ao painel (`/api/suporte-sair.php`) sem encerrar a sessão da plataforma;
   - **Financeiro & Faturas**: geração mensal respeitando o `dia_vencimento` de cada cliente, criação/edição/exclusão de faturas, baixa com forma de pagamento (`PIX`, `Boleto`, `Cartão`, `Transferência`, `Dinheiro`) e atalho **Cobrar no WhatsApp** com mensagem preenchida;
   - **Notas Internas**: CRM interno da equipe com fixação no topo da ficha;
   - **Auditoria & Zona de Risco**: linha do tempo cruzando ações da plataforma e auditoria interna da loja, além de exclusão definitiva protegida (exige cliente previamente suspenso + confirmação digitando o `slug` exato).

## Fluxo "Contate o administrador" (Primeiro acesso)

- Exclusivo para gestores/proprietários de novas empresas, com orientação integrada para funcionários de lojas já cadastradas procurarem o gestor da própria empresa.
- Valida telefone/WhatsApp (com máscara automática), e-mail, empresa, observações opcionais e confirmação explícita de responsabilidade (`confirmou_gestor`), retornando número de **protocolo** na tela.
- Na aba **Solicitações**, o botão **🚀 Credenciar** pré-preenche empresa, responsável, login e senha forte inicial; ao salvar o cliente, a solicitação vinculada (`solicitacao_id`) é marcada como `atendida` automaticamente na mesma transação.

## Segurança aplicada

- Isolamento multi-tenant estrito (`empresa_id` derivado da sessão autenticada).
- Validação de `X-CSRF-Token` e verificação de `Origin` em todas as mutações autenticadas.
- Invalidação imediata de sessões (`sessao_versao`) ao trocar senha, desativar usuário ou suspender empresa.
- Rate limit persistido em banco (`rate_limits`) para login de loja, login da plataforma e solicitações de primeiro acesso.
- Senhas fortes obrigatórias com `password_hash` (nunca armazenadas em texto puro).
- Cabeçalhos `Content-Security-Policy`, `Strict-Transport-Security` (HTTPS), `X-Content-Type-Options`, `X-Frame-Options`, `Referrer-Policy` e `Permissions-Policy`.
- Webhook WhatsApp validado por HMAC (`X-Hub-Signature-256`), idempotência de eventos e respeito ao status do cliente/módulo no plano.
