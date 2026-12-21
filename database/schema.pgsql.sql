CREATE TABLE IF NOT EXISTS empresas (
    id BIGSERIAL PRIMARY KEY,
    nome TEXT NOT NULL,
    ativo SMALLINT NOT NULL DEFAULT 1,
    criado_em TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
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

CREATE TABLE IF NOT EXISTS vendas (
    id BIGSERIAL PRIMARY KEY,
    empresa_id BIGINT NOT NULL REFERENCES empresas(id),
    usuario_id BIGINT REFERENCES usuarios(id) ON DELETE SET NULL,
    canal TEXT NOT NULL DEFAULT 'loja',
    status TEXT NOT NULL DEFAULT 'confirmada',
    total_original NUMERIC(14,2) NOT NULL DEFAULT 0,
    desconto NUMERIC(14,2) NOT NULL DEFAULT 0,
    total_final NUMERIC(14,2) NOT NULL DEFAULT 0,
    forma_pagamento TEXT,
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

CREATE TABLE IF NOT EXISTS caixas (
    id BIGSERIAL PRIMARY KEY, empresa_id BIGINT NOT NULL REFERENCES empresas(id), usuario_abertura BIGINT REFERENCES usuarios(id), usuario_fechamento BIGINT REFERENCES usuarios(id), status TEXT NOT NULL DEFAULT 'aberto', saldo_inicial NUMERIC(14,2) NOT NULL DEFAULT 0, total_vendas NUMERIC(14,2) NOT NULL DEFAULT 0, valor_fechamento NUMERIC(14,2), aberto_em TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, fechado_em TIMESTAMP
);
CREATE TABLE IF NOT EXISTS auditoria (
    id BIGSERIAL PRIMARY KEY, empresa_id BIGINT REFERENCES empresas(id), usuario_id BIGINT REFERENCES usuarios(id) ON DELETE SET NULL, acao TEXT NOT NULL, entidade TEXT, entidade_id BIGINT, detalhes JSONB, ip TEXT, criado_em TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE TABLE IF NOT EXISTS whatsapp_eventos (id BIGSERIAL PRIMARY KEY, mensagem_id TEXT NOT NULL UNIQUE, remetente TEXT, payload JSONB, processado_em TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP);

CREATE TABLE IF NOT EXISTS plataforma_operadores (
    id BIGSERIAL PRIMARY KEY,
    nome TEXT NOT NULL,
    login TEXT NOT NULL UNIQUE,
    senha_hash TEXT NOT NULL,
    ativo SMALLINT NOT NULL DEFAULT 1,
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

ALTER TABLE solicitacoes_acesso ADD COLUMN IF NOT EXISTS confirmou_gestor SMALLINT NOT NULL DEFAULT 0;

ALTER TABLE empresas ADD COLUMN IF NOT EXISTS email_contato TEXT;
ALTER TABLE empresas ADD COLUMN IF NOT EXISTS telefone_contato TEXT;
ALTER TABLE empresas ADD COLUMN IF NOT EXISTS documento TEXT;
ALTER TABLE empresas ADD COLUMN IF NOT EXISTS plano TEXT NOT NULL DEFAULT 'essencial';
ALTER TABLE empresas ADD COLUMN IF NOT EXISTS valor_mensal NUMERIC(14,2) NOT NULL DEFAULT 0;
ALTER TABLE empresas ADD COLUMN IF NOT EXISTS contrato_inicio DATE;
ALTER TABLE empresas ADD COLUMN IF NOT EXISTS contrato_vencimento DATE;
ALTER TABLE empresas ADD COLUMN IF NOT EXISTS observacoes TEXT;
ALTER TABLE empresas ADD COLUMN IF NOT EXISTS ultimo_acesso TIMESTAMP;
