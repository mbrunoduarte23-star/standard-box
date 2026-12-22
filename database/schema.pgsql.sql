CREATE TABLE IF NOT EXISTS empresas (
    id BIGSERIAL PRIMARY KEY,
    nome TEXT NOT NULL,
    slug TEXT,
    ativo SMALLINT NOT NULL DEFAULT 1,
    email_contato TEXT,
    telefone_contato TEXT,
    documento TEXT,
    plano TEXT NOT NULL DEFAULT 'essencial',
    valor_mensal NUMERIC(14,2) NOT NULL DEFAULT 0,
    contrato_inicio DATE,
    contrato_vencimento DATE,
    exigir_caixa_aberto SMALLINT NOT NULL DEFAULT 0,
    observacoes TEXT,
    criado_em TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    ultimo_acesso TIMESTAMP,
    responsavel_nome TEXT,
    limite_usuarios INTEGER NOT NULL DEFAULT 0,
    limite_produtos INTEGER NOT NULL DEFAULT 0,
    recurso_whatsapp SMALLINT NOT NULL DEFAULT 1,
    recurso_importacao SMALLINT NOT NULL DEFAULT 1,
    aviso_cliente TEXT,
    motivo_suspensao TEXT,
    suspensa_em TIMESTAMP,
    dia_vencimento INTEGER NOT NULL DEFAULT 10
);

CREATE TABLE IF NOT EXISTS usuarios (
    id BIGSERIAL PRIMARY KEY,
    empresa_id BIGINT NOT NULL REFERENCES empresas(id),
    nome TEXT NOT NULL,
    login TEXT NOT NULL,
    senha_hash TEXT NOT NULL,
    perfil TEXT NOT NULL DEFAULT 'funcionario',
    limite_desconto NUMERIC(12,2) NOT NULL DEFAULT 0,
    ativo SMALLINT NOT NULL DEFAULT 1,
    sessao_versao INTEGER NOT NULL DEFAULT 1,
    criado_em TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (empresa_id, login)
);

CREATE TABLE IF NOT EXISTS produtos (
    id BIGSERIAL PRIMARY KEY,
    empresa_id BIGINT NOT NULL REFERENCES empresas(id),
    codigo TEXT NOT NULL,
    nome TEXT NOT NULL,
    marca TEXT,
    categoria TEXT,
    preco_custo NUMERIC(14,2) NOT NULL DEFAULT 0,
    preco_venda NUMERIC(14,2) NOT NULL DEFAULT 0,
    estoque_atual NUMERIC(14,3) NOT NULL DEFAULT 0,
    estoque_minimo NUMERIC(14,3) NOT NULL DEFAULT 0,
    unidade TEXT NOT NULL DEFAULT 'un',
    descricao TEXT,
    beneficios TEXT,
    observacoes TEXT,
    lote TEXT,
    data_vencimento DATE,
    ativo SMALLINT NOT NULL DEFAULT 1,
    criado_em TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    atualizado_em TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (empresa_id, codigo)
);

CREATE TABLE IF NOT EXISTS produto_imagens (
    id BIGSERIAL PRIMARY KEY,
    produto_id BIGINT NOT NULL REFERENCES produtos(id) ON DELETE CASCADE,
    url TEXT NOT NULL,
    ordem INTEGER NOT NULL DEFAULT 0,
    principal SMALLINT NOT NULL DEFAULT 0,
    criado_em TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS movimentacoes_estoque (
    id BIGSERIAL PRIMARY KEY,
    empresa_id BIGINT NOT NULL REFERENCES empresas(id),
    produto_id BIGINT NOT NULL REFERENCES produtos(id),
    usuario_id BIGINT REFERENCES usuarios(id) ON DELETE SET NULL,
    tipo TEXT NOT NULL,
    quantidade NUMERIC(14,3) NOT NULL,
    motivo TEXT,
    criado_em TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS clientes_loja (
    id BIGSERIAL PRIMARY KEY,
    empresa_id BIGINT NOT NULL REFERENCES empresas(id),
    nome TEXT NOT NULL,
    telefone TEXT,
    email TEXT,
    documento TEXT,
    observacoes TEXT,
    ativo SMALLINT NOT NULL DEFAULT 1,
    criado_em TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    atualizado_em TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS caixas (
    id BIGSERIAL PRIMARY KEY,
    empresa_id BIGINT NOT NULL REFERENCES empresas(id),
    usuario_abertura BIGINT REFERENCES usuarios(id),
    usuario_fechamento BIGINT REFERENCES usuarios(id),
    status TEXT NOT NULL DEFAULT 'aberto',
    saldo_inicial NUMERIC(14,2) NOT NULL DEFAULT 0,
    total_vendas NUMERIC(14,2) NOT NULL DEFAULT 0,
    saldo_esperado NUMERIC(14,2),
    valor_fechamento NUMERIC(14,2),
    diferenca_fechamento NUMERIC(14,2),
    observacoes TEXT,
    aberto_em TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    fechado_em TIMESTAMP
);

CREATE TABLE IF NOT EXISTS caixa_movimentacoes (
    id BIGSERIAL PRIMARY KEY,
    empresa_id BIGINT NOT NULL REFERENCES empresas(id),
    caixa_id BIGINT NOT NULL REFERENCES caixas(id) ON DELETE CASCADE,
    usuario_id BIGINT REFERENCES usuarios(id) ON DELETE SET NULL,
    tipo TEXT NOT NULL,
    valor NUMERIC(14,2) NOT NULL,
    motivo TEXT,
    criado_em TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS vendas (
    id BIGSERIAL PRIMARY KEY,
    empresa_id BIGINT NOT NULL REFERENCES empresas(id),
    usuario_id BIGINT REFERENCES usuarios(id) ON DELETE SET NULL,
    caixa_id BIGINT REFERENCES caixas(id) ON DELETE SET NULL,
    cliente_id BIGINT REFERENCES clientes_loja(id) ON DELETE SET NULL,
    canal TEXT NOT NULL DEFAULT 'loja',
    status TEXT NOT NULL DEFAULT 'confirmada',
    total_original NUMERIC(14,2) NOT NULL DEFAULT 0,
    desconto NUMERIC(14,2) NOT NULL DEFAULT 0,
    total_final NUMERIC(14,2) NOT NULL DEFAULT 0,
    forma_pagamento TEXT,
    cancelada_em TIMESTAMP,
    cancelada_por BIGINT REFERENCES usuarios(id) ON DELETE SET NULL,
    motivo_cancelamento TEXT,
    criado_em TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS venda_itens (
    id BIGSERIAL PRIMARY KEY,
    venda_id BIGINT NOT NULL REFERENCES vendas(id) ON DELETE CASCADE,
    produto_id BIGINT NOT NULL REFERENCES produtos(id),
    quantidade NUMERIC(14,3) NOT NULL,
    preco_unitario NUMERIC(14,2) NOT NULL,
    custo_unitario NUMERIC(14,2) NOT NULL DEFAULT 0,
    total NUMERIC(14,2) NOT NULL
);

CREATE TABLE IF NOT EXISTS auditoria (
    id BIGSERIAL PRIMARY KEY,
    empresa_id BIGINT REFERENCES empresas(id),
    usuario_id BIGINT REFERENCES usuarios(id) ON DELETE SET NULL,
    acao TEXT NOT NULL,
    entidade TEXT,
    entidade_id BIGINT,
    detalhes JSONB,
    ip TEXT,
    criado_em TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS rate_limits (
    chave TEXT PRIMARY KEY,
    tentativas INTEGER NOT NULL DEFAULT 0,
    janela_inicio BIGINT NOT NULL,
    bloqueado_ate BIGINT NOT NULL DEFAULT 0
);

CREATE TABLE IF NOT EXISTS whatsapp_eventos (
    id BIGSERIAL PRIMARY KEY,
    mensagem_id TEXT NOT NULL UNIQUE,
    remetente TEXT,
    payload JSONB,
    processado_em TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS whatsapp_canais (
    id BIGSERIAL PRIMARY KEY,
    empresa_id BIGINT NOT NULL UNIQUE REFERENCES empresas(id) ON DELETE CASCADE,
    ativo SMALLINT NOT NULL DEFAULT 0,
    phone_number_id TEXT,
    waba_id TEXT,
    access_token TEXT,
    verify_token TEXT,
    app_secret TEXT,
    mensagem_boas_vindas TEXT,
    horario_atendimento TEXT,
    numero_transbordo TEXT,
    reserva_ttl_minutos INTEGER NOT NULL DEFAULT 20,
    criado_em TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    atualizado_em TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS whatsapp_conversas (
    id BIGSERIAL PRIMARY KEY,
    empresa_id BIGINT NOT NULL REFERENCES empresas(id) ON DELETE CASCADE,
    telefone TEXT NOT NULL,
    nome_contato TEXT,
    status TEXT NOT NULL DEFAULT 'bot',
    contexto TEXT,
    atribuido_usuario_id BIGINT REFERENCES usuarios(id) ON DELETE SET NULL,
    ultima_mensagem TEXT,
    ultima_resposta TEXT,
    criado_em TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    atualizado_em TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (empresa_id, telefone)
);

CREATE TABLE IF NOT EXISTS reservas_estoque (
    id BIGSERIAL PRIMARY KEY,
    empresa_id BIGINT NOT NULL REFERENCES empresas(id) ON DELETE CASCADE,
    conversa_id BIGINT REFERENCES whatsapp_conversas(id) ON DELETE SET NULL,
    produto_id BIGINT NOT NULL REFERENCES produtos(id) ON DELETE CASCADE,
    telefone_cliente TEXT,
    quantidade NUMERIC(14,3) NOT NULL DEFAULT 1,
    status TEXT NOT NULL DEFAULT 'ativa',
    expira_em TIMESTAMP NOT NULL,
    criado_em TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS plataforma_operadores (
    id BIGSERIAL PRIMARY KEY,
    nome TEXT NOT NULL,
    login TEXT NOT NULL UNIQUE,
    senha_hash TEXT NOT NULL,
    ativo SMALLINT NOT NULL DEFAULT 1,
    sessao_versao INTEGER NOT NULL DEFAULT 1,
    criado_em TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS plataforma_eventos (
    id BIGSERIAL PRIMARY KEY,
    operador_id BIGINT REFERENCES plataforma_operadores(id) ON DELETE SET NULL,
    empresa_id BIGINT REFERENCES empresas(id) ON DELETE SET NULL,
    acao TEXT NOT NULL,
    detalhes JSONB,
    criado_em TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS plataforma_faturas (
    id BIGSERIAL PRIMARY KEY,
    empresa_id BIGINT NOT NULL REFERENCES empresas(id) ON DELETE CASCADE,
    competencia TEXT NOT NULL,
    valor NUMERIC(14,2) NOT NULL DEFAULT 0,
    vencimento DATE NOT NULL,
    status TEXT NOT NULL DEFAULT 'pendente',
    pago_em TIMESTAMP,
    forma_pagamento TEXT,
    observacoes TEXT,
    criado_em TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS plataforma_notas (
    id BIGSERIAL PRIMARY KEY,
    empresa_id BIGINT NOT NULL REFERENCES empresas(id) ON DELETE CASCADE,
    operador_id BIGINT REFERENCES plataforma_operadores(id) ON DELETE SET NULL,
    texto TEXT NOT NULL,
    fixada SMALLINT NOT NULL DEFAULT 0,
    criado_em TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS solicitacoes_acesso (
    id BIGSERIAL PRIMARY KEY,
    nome TEXT NOT NULL,
    cargo TEXT NOT NULL,
    telefone TEXT NOT NULL,
    email TEXT NOT NULL,
    empresa TEXT NOT NULL,
    confirmou_gestor SMALLINT NOT NULL DEFAULT 0,
    status TEXT NOT NULL DEFAULT 'pendente',
    observacoes TEXT,
    ip TEXT,
    user_agent TEXT,
    atendida_por BIGINT REFERENCES plataforma_operadores(id) ON DELETE SET NULL,
    criado_em TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    atualizado_em TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
);

ALTER TABLE empresas ADD COLUMN IF NOT EXISTS slug TEXT;
ALTER TABLE empresas ADD COLUMN IF NOT EXISTS email_contato TEXT;
ALTER TABLE empresas ADD COLUMN IF NOT EXISTS telefone_contato TEXT;
ALTER TABLE empresas ADD COLUMN IF NOT EXISTS documento TEXT;
ALTER TABLE empresas ADD COLUMN IF NOT EXISTS plano TEXT NOT NULL DEFAULT 'essencial';
ALTER TABLE empresas ADD COLUMN IF NOT EXISTS valor_mensal NUMERIC(14,2) NOT NULL DEFAULT 0;
ALTER TABLE empresas ADD COLUMN IF NOT EXISTS contrato_inicio DATE;
ALTER TABLE empresas ADD COLUMN IF NOT EXISTS contrato_vencimento DATE;
ALTER TABLE empresas ADD COLUMN IF NOT EXISTS exigir_caixa_aberto SMALLINT NOT NULL DEFAULT 0;
ALTER TABLE empresas ADD COLUMN IF NOT EXISTS observacoes TEXT;
ALTER TABLE empresas ADD COLUMN IF NOT EXISTS ultimo_acesso TIMESTAMP;
ALTER TABLE usuarios ADD COLUMN IF NOT EXISTS sessao_versao INTEGER NOT NULL DEFAULT 1;
ALTER TABLE plataforma_operadores ADD COLUMN IF NOT EXISTS sessao_versao INTEGER NOT NULL DEFAULT 1;
ALTER TABLE produtos ADD COLUMN IF NOT EXISTS lote TEXT;
ALTER TABLE produtos ADD COLUMN IF NOT EXISTS data_vencimento DATE;
ALTER TABLE venda_itens ADD COLUMN IF NOT EXISTS custo_unitario NUMERIC(14,2) NOT NULL DEFAULT 0;
ALTER TABLE vendas ADD COLUMN IF NOT EXISTS caixa_id BIGINT REFERENCES caixas(id) ON DELETE SET NULL;
ALTER TABLE vendas ADD COLUMN IF NOT EXISTS cliente_id BIGINT REFERENCES clientes_loja(id) ON DELETE SET NULL;
ALTER TABLE vendas ADD COLUMN IF NOT EXISTS cancelada_em TIMESTAMP;
ALTER TABLE vendas ADD COLUMN IF NOT EXISTS cancelada_por BIGINT REFERENCES usuarios(id) ON DELETE SET NULL;
ALTER TABLE vendas ADD COLUMN IF NOT EXISTS motivo_cancelamento TEXT;
ALTER TABLE caixas ADD COLUMN IF NOT EXISTS saldo_esperado NUMERIC(14,2);
ALTER TABLE caixas ADD COLUMN IF NOT EXISTS diferenca_fechamento NUMERIC(14,2);
ALTER TABLE caixas ADD COLUMN IF NOT EXISTS observacoes TEXT;
ALTER TABLE solicitacoes_acesso ADD COLUMN IF NOT EXISTS confirmou_gestor SMALLINT NOT NULL DEFAULT 0;
ALTER TABLE empresas ADD COLUMN IF NOT EXISTS responsavel_nome TEXT;
ALTER TABLE empresas ADD COLUMN IF NOT EXISTS limite_usuarios INTEGER NOT NULL DEFAULT 0;
ALTER TABLE empresas ADD COLUMN IF NOT EXISTS limite_produtos INTEGER NOT NULL DEFAULT 0;
ALTER TABLE empresas ADD COLUMN IF NOT EXISTS recurso_whatsapp SMALLINT NOT NULL DEFAULT 1;
ALTER TABLE empresas ADD COLUMN IF NOT EXISTS recurso_importacao SMALLINT NOT NULL DEFAULT 1;
ALTER TABLE empresas ADD COLUMN IF NOT EXISTS aviso_cliente TEXT;
ALTER TABLE empresas ADD COLUMN IF NOT EXISTS motivo_suspensao TEXT;
ALTER TABLE empresas ADD COLUMN IF NOT EXISTS suspensa_em TIMESTAMP;
ALTER TABLE empresas ADD COLUMN IF NOT EXISTS dia_vencimento INTEGER NOT NULL DEFAULT 10;
ALTER TABLE plataforma_faturas ADD COLUMN IF NOT EXISTS forma_pagamento TEXT;

CREATE UNIQUE INDEX IF NOT EXISTS idx_empresas_slug_unique ON empresas (LOWER(slug)) WHERE slug IS NOT NULL;
CREATE INDEX IF NOT EXISTS idx_usuarios_empresa_ativo ON usuarios (empresa_id, ativo);
CREATE INDEX IF NOT EXISTS idx_produtos_empresa_ativo ON produtos (empresa_id, ativo);
CREATE INDEX IF NOT EXISTS idx_produto_imagens_produto ON produto_imagens (produto_id, principal DESC, ordem ASC);
CREATE INDEX IF NOT EXISTS idx_vendas_empresa_data ON vendas (empresa_id, criado_em DESC);
CREATE INDEX IF NOT EXISTS idx_vendas_caixa ON vendas (caixa_id);
CREATE INDEX IF NOT EXISTS idx_venda_itens_venda ON venda_itens (venda_id);
CREATE INDEX IF NOT EXISTS idx_mov_empresa_data ON movimentacoes_estoque (empresa_id, criado_em DESC);
CREATE INDEX IF NOT EXISTS idx_auditoria_empresa_data ON auditoria (empresa_id, criado_em DESC);
CREATE INDEX IF NOT EXISTS idx_clientes_loja_empresa ON clientes_loja (empresa_id, ativo);
CREATE INDEX IF NOT EXISTS idx_caixas_empresa_status ON caixas (empresa_id, status);
CREATE INDEX IF NOT EXISTS idx_caixa_mov_caixa ON caixa_movimentacoes (caixa_id);
CREATE INDEX IF NOT EXISTS idx_faturas_empresa_status ON plataforma_faturas (empresa_id, status, vencimento);
CREATE INDEX IF NOT EXISTS idx_wa_canais_phone ON whatsapp_canais (phone_number_id);
CREATE INDEX IF NOT EXISTS idx_wa_conversas_empresa_status ON whatsapp_conversas (empresa_id, status, atualizado_em DESC);
CREATE INDEX IF NOT EXISTS idx_reservas_empresa_status ON reservas_estoque (empresa_id, status, expira_em);
CREATE INDEX IF NOT EXISTS idx_plataforma_notas_empresa ON plataforma_notas (empresa_id, criado_em DESC);
CREATE INDEX IF NOT EXISTS idx_plataforma_eventos_empresa ON plataforma_eventos (empresa_id, criado_em DESC);
