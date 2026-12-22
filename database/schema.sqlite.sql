PRAGMA foreign_keys = ON;

CREATE TABLE IF NOT EXISTS empresas (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    nome TEXT NOT NULL,
    slug TEXT UNIQUE,
    ativo INTEGER NOT NULL DEFAULT 1,
    email_contato TEXT,
    telefone_contato TEXT,
    documento TEXT,
    plano TEXT NOT NULL DEFAULT 'essencial',
    valor_mensal REAL NOT NULL DEFAULT 0,
    contrato_inicio TEXT,
    contrato_vencimento TEXT,
    exigir_caixa_aberto INTEGER NOT NULL DEFAULT 0,
    observacoes TEXT,
    criado_em TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    ultimo_acesso TEXT,
    responsavel_nome TEXT,
    limite_usuarios INTEGER NOT NULL DEFAULT 0,
    limite_produtos INTEGER NOT NULL DEFAULT 0,
    recurso_whatsapp INTEGER NOT NULL DEFAULT 1,
    recurso_importacao INTEGER NOT NULL DEFAULT 1,
    aviso_cliente TEXT,
    motivo_suspensao TEXT,
    suspensa_em TEXT,
    dia_vencimento INTEGER NOT NULL DEFAULT 10
);

CREATE TABLE IF NOT EXISTS usuarios (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    empresa_id INTEGER NOT NULL,
    nome TEXT NOT NULL,
    login TEXT NOT NULL,
    senha_hash TEXT NOT NULL,
    perfil TEXT NOT NULL DEFAULT 'funcionario',
    limite_desconto REAL NOT NULL DEFAULT 0,
    ativo INTEGER NOT NULL DEFAULT 1,
    sessao_versao INTEGER NOT NULL DEFAULT 1,
    criado_em TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (empresa_id, login),
    FOREIGN KEY (empresa_id) REFERENCES empresas(id)
);

CREATE TABLE IF NOT EXISTS produtos (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    empresa_id INTEGER NOT NULL,
    codigo TEXT NOT NULL,
    nome TEXT NOT NULL,
    marca TEXT,
    categoria TEXT,
    preco_custo REAL NOT NULL DEFAULT 0,
    preco_venda REAL NOT NULL DEFAULT 0,
    estoque_atual REAL NOT NULL DEFAULT 0,
    estoque_minimo REAL NOT NULL DEFAULT 0,
    unidade TEXT NOT NULL DEFAULT 'un',
    descricao TEXT,
    beneficios TEXT,
    observacoes TEXT,
    lote TEXT,
    data_vencimento TEXT,
    ativo INTEGER NOT NULL DEFAULT 1,
    criado_em TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    atualizado_em TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (empresa_id, codigo),
    FOREIGN KEY (empresa_id) REFERENCES empresas(id)
);

CREATE TABLE IF NOT EXISTS produto_imagens (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    produto_id INTEGER NOT NULL,
    url TEXT NOT NULL,
    ordem INTEGER NOT NULL DEFAULT 0,
    principal INTEGER NOT NULL DEFAULT 0,
    criado_em TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (produto_id) REFERENCES produtos(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS movimentacoes_estoque (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    empresa_id INTEGER NOT NULL,
    produto_id INTEGER NOT NULL,
    usuario_id INTEGER,
    tipo TEXT NOT NULL,
    quantidade REAL NOT NULL,
    motivo TEXT,
    criado_em TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (empresa_id) REFERENCES empresas(id),
    FOREIGN KEY (produto_id) REFERENCES produtos(id),
    FOREIGN KEY (usuario_id) REFERENCES usuarios(id) ON DELETE SET NULL
);

CREATE TABLE IF NOT EXISTS clientes_loja (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    empresa_id INTEGER NOT NULL,
    nome TEXT NOT NULL,
    telefone TEXT,
    email TEXT,
    documento TEXT,
    observacoes TEXT,
    ativo INTEGER NOT NULL DEFAULT 1,
    criado_em TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    atualizado_em TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (empresa_id) REFERENCES empresas(id)
);

CREATE TABLE IF NOT EXISTS caixas (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    empresa_id INTEGER NOT NULL,
    usuario_abertura INTEGER,
    usuario_fechamento INTEGER,
    status TEXT NOT NULL DEFAULT 'aberto',
    saldo_inicial REAL NOT NULL DEFAULT 0,
    total_vendas REAL NOT NULL DEFAULT 0,
    saldo_esperado REAL,
    valor_fechamento REAL,
    diferenca_fechamento REAL,
    observacoes TEXT,
    aberto_em TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    fechado_em TEXT,
    FOREIGN KEY (empresa_id) REFERENCES empresas(id)
);

CREATE TABLE IF NOT EXISTS caixa_movimentacoes (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    empresa_id INTEGER NOT NULL,
    caixa_id INTEGER NOT NULL,
    usuario_id INTEGER,
    tipo TEXT NOT NULL,
    valor REAL NOT NULL,
    motivo TEXT,
    criado_em TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (empresa_id) REFERENCES empresas(id),
    FOREIGN KEY (caixa_id) REFERENCES caixas(id) ON DELETE CASCADE,
    FOREIGN KEY (usuario_id) REFERENCES usuarios(id) ON DELETE SET NULL
);

CREATE TABLE IF NOT EXISTS vendas (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    empresa_id INTEGER NOT NULL,
    usuario_id INTEGER,
    caixa_id INTEGER,
    cliente_id INTEGER,
    canal TEXT NOT NULL DEFAULT 'loja',
    status TEXT NOT NULL DEFAULT 'confirmada',
    total_original REAL NOT NULL DEFAULT 0,
    desconto REAL NOT NULL DEFAULT 0,
    total_final REAL NOT NULL DEFAULT 0,
    forma_pagamento TEXT,
    cancelada_em TEXT,
    cancelada_por INTEGER,
    motivo_cancelamento TEXT,
    criado_em TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (empresa_id) REFERENCES empresas(id),
    FOREIGN KEY (usuario_id) REFERENCES usuarios(id) ON DELETE SET NULL,
    FOREIGN KEY (caixa_id) REFERENCES caixas(id) ON DELETE SET NULL,
    FOREIGN KEY (cliente_id) REFERENCES clientes_loja(id) ON DELETE SET NULL
);

CREATE TABLE IF NOT EXISTS venda_itens (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    venda_id INTEGER NOT NULL,
    produto_id INTEGER NOT NULL,
    quantidade REAL NOT NULL,
    preco_unitario REAL NOT NULL,
    custo_unitario REAL NOT NULL DEFAULT 0,
    total REAL NOT NULL,
    FOREIGN KEY (venda_id) REFERENCES vendas(id) ON DELETE CASCADE,
    FOREIGN KEY (produto_id) REFERENCES produtos(id)
);

CREATE TABLE IF NOT EXISTS auditoria (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    empresa_id INTEGER,
    usuario_id INTEGER,
    acao TEXT NOT NULL,
    entidade TEXT,
    entidade_id INTEGER,
    detalhes TEXT,
    ip TEXT,
    criado_em TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS rate_limits (
    chave TEXT PRIMARY KEY,
    tentativas INTEGER NOT NULL DEFAULT 0,
    janela_inicio INTEGER NOT NULL,
    bloqueado_ate INTEGER NOT NULL DEFAULT 0
);

CREATE TABLE IF NOT EXISTS whatsapp_eventos (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    mensagem_id TEXT NOT NULL UNIQUE,
    remetente TEXT,
    payload TEXT,
    processado_em TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS whatsapp_canais (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    empresa_id INTEGER NOT NULL UNIQUE,
    ativo INTEGER NOT NULL DEFAULT 0,
    phone_number_id TEXT,
    waba_id TEXT,
    access_token TEXT,
    verify_token TEXT,
    app_secret TEXT,
    mensagem_boas_vindas TEXT,
    horario_atendimento TEXT,
    numero_transbordo TEXT,
    reserva_ttl_minutos INTEGER NOT NULL DEFAULT 20,
    criado_em TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    atualizado_em TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (empresa_id) REFERENCES empresas(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS whatsapp_conversas (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    empresa_id INTEGER NOT NULL,
    telefone TEXT NOT NULL,
    nome_contato TEXT,
    status TEXT NOT NULL DEFAULT 'bot',
    contexto TEXT,
    atribuido_usuario_id INTEGER,
    ultima_mensagem TEXT,
    ultima_resposta TEXT,
    criado_em TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    atualizado_em TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (empresa_id, telefone),
    FOREIGN KEY (empresa_id) REFERENCES empresas(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS reservas_estoque (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    empresa_id INTEGER NOT NULL,
    conversa_id INTEGER,
    produto_id INTEGER NOT NULL,
    telefone_cliente TEXT,
    quantidade REAL NOT NULL DEFAULT 1,
    status TEXT NOT NULL DEFAULT 'ativa',
    expira_em TEXT NOT NULL,
    criado_em TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (empresa_id) REFERENCES empresas(id) ON DELETE CASCADE,
    FOREIGN KEY (conversa_id) REFERENCES whatsapp_conversas(id) ON DELETE SET NULL,
    FOREIGN KEY (produto_id) REFERENCES produtos(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS plataforma_operadores (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    nome TEXT NOT NULL,
    login TEXT NOT NULL UNIQUE,
    senha_hash TEXT NOT NULL,
    ativo INTEGER NOT NULL DEFAULT 1,
    sessao_versao INTEGER NOT NULL DEFAULT 1,
    criado_em TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS plataforma_eventos (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    operador_id INTEGER,
    empresa_id INTEGER,
    acao TEXT NOT NULL,
    detalhes TEXT,
    criado_em TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS plataforma_faturas (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    empresa_id INTEGER NOT NULL,
    competencia TEXT NOT NULL,
    valor REAL NOT NULL DEFAULT 0,
    vencimento TEXT NOT NULL,
    status TEXT NOT NULL DEFAULT 'pendente',
    pago_em TEXT,
    forma_pagamento TEXT,
    observacoes TEXT,
    criado_em TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (empresa_id) REFERENCES empresas(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS plataforma_notas (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    empresa_id INTEGER NOT NULL,
    operador_id INTEGER,
    texto TEXT NOT NULL,
    fixada INTEGER NOT NULL DEFAULT 0,
    criado_em TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (empresa_id) REFERENCES empresas(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS solicitacoes_acesso (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    nome TEXT NOT NULL,
    cargo TEXT NOT NULL,
    telefone TEXT NOT NULL,
    email TEXT NOT NULL,
    empresa TEXT NOT NULL,
    confirmou_gestor INTEGER NOT NULL DEFAULT 0,
    status TEXT NOT NULL DEFAULT 'pendente',
    observacoes TEXT,
    ip TEXT,
    user_agent TEXT,
    atendida_por INTEGER,
    criado_em TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    atualizado_em TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE INDEX IF NOT EXISTS idx_usuarios_empresa_ativo ON usuarios (empresa_id, ativo);
CREATE INDEX IF NOT EXISTS idx_produtos_empresa_ativo ON produtos (empresa_id, ativo);
CREATE INDEX IF NOT EXISTS idx_produto_imagens_produto ON produto_imagens (produto_id, principal, ordem);
CREATE INDEX IF NOT EXISTS idx_vendas_empresa_data ON vendas (empresa_id, criado_em);
CREATE INDEX IF NOT EXISTS idx_vendas_caixa ON vendas (caixa_id);
CREATE INDEX IF NOT EXISTS idx_venda_itens_venda ON venda_itens (venda_id);
CREATE INDEX IF NOT EXISTS idx_mov_empresa_data ON movimentacoes_estoque (empresa_id, criado_em);
CREATE INDEX IF NOT EXISTS idx_auditoria_empresa_data ON auditoria (empresa_id, criado_em);
CREATE INDEX IF NOT EXISTS idx_clientes_loja_empresa ON clientes_loja (empresa_id, ativo);
CREATE INDEX IF NOT EXISTS idx_caixas_empresa_status ON caixas (empresa_id, status);
CREATE INDEX IF NOT EXISTS idx_caixa_mov_caixa ON caixa_movimentacoes (caixa_id);
CREATE INDEX IF NOT EXISTS idx_faturas_empresa_status ON plataforma_faturas (empresa_id, status, vencimento);
CREATE INDEX IF NOT EXISTS idx_wa_canais_phone ON whatsapp_canais (phone_number_id);
CREATE INDEX IF NOT EXISTS idx_wa_conversas_empresa_status ON whatsapp_conversas (empresa_id, status, atualizado_em);
CREATE INDEX IF NOT EXISTS idx_reservas_empresa_status ON reservas_estoque (empresa_id, status, expira_em);
CREATE INDEX IF NOT EXISTS idx_plataforma_notas_empresa ON plataforma_notas (empresa_id, criado_em);
CREATE INDEX IF NOT EXISTS idx_plataforma_eventos_empresa ON plataforma_eventos (empresa_id, criado_em);
