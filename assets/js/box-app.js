'use strict';

let usuarioLogado = null;
let caixaAtual = null;
let caixaHistorico = [];
let modoLogin = 'empresa';
let scannerStream = null;
let scannerAtivo = false;

const estado = {
  tela: 'dashboard',
  carrinho: [],
  clienteSelecionadoId: '',
  reservaAtivaId: null,
  conversaAtivaId: null,
  busca: '',
  filtroMarca: 'Todas',
  filtroCategoria: 'Todas',
  filtroProduto: '',
  filtroCategoriaProd: '',
  filtroMarcaProd: '',
  filtroCliente: '',
  paginaProduto: 1,
  itensPorPagina: 10,
  relInicio: '',
  relFim: '',
  simuladorMensagens: [],
};

const DB = {
  usuarios: [],
  produtos: [],
  vendas: [],
  movimentacoes: [],
  clientes: [],
  whatsapp: { conversas: [], reservas: [], canal: null },
};

/* =============================================
   UTILITÁRIOS SEGUROS
   ============================================= */
function esc(value) {
  return String(value ?? '').replace(/[&<>"']/g, ch => ({
    '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'
  }[ch]));
}

function fmt(v) {
  return 'R$\u00a0' + Number(v || 0).toFixed(2).replace('.', ',').replace(/\B(?=(\d{3})+(?!\d))/g, '.');
}

function fmtData(d) {
  if (!d) return '—';
  const dt = new Date(d);
  return isNaN(dt.getTime()) ? String(d) : dt.toLocaleDateString('pt-BR');
}

function fmtDataHora(d) {
  if (!d) return '—';
  const dt = new Date(d);
  return isNaN(dt.getTime()) ? String(d) : dt.toLocaleString('pt-BR');
}

function hoje() {
  return new Date().toISOString().split('T')[0];
}

function somenteDigitos(tel) {
  return String(tel || '').replace(/\D+/g, '');
}

function statusValidade(data) {
  if (!data) return { classe: '', texto: 'Sem validade' };
  const agora = new Date();
  const fim = new Date(`${String(data).slice(0, 10)}T23:59:59`);
  const dias = Math.ceil((fim - agora) / 86400000);
  if (dias < 0) return { classe: 'validade-vencida', texto: `Vencido em ${fmtData(data)}` };
  if (dias <= 30) return { classe: 'validade-proxima', texto: `Vence em ${fmtData(data)}` };
  return { classe: '', texto: `Vence em ${fmtData(data)}` };
}

let _toastTimer = null;
function showToast(msg, tipo = 'success') {
  const t = document.getElementById('toast');
  t.className = `toast toast-${tipo} show`;
  t.textContent = msg;
  clearTimeout(_toastTimer);
  _toastTimer = setTimeout(() => t.classList.remove('show'), 3800);
}

function fecharModal(id) {
  const el = document.getElementById(id);
  if (el) el.classList.remove('open');
  if (id === 'modal-generico') pararCameraScanner();
}

function fecharTodosModais() {
  ['modal-produto', 'modal-estoque', 'modal-usuario', 'modal-cadastros', 'modal-generico'].forEach(fecharModal);
}

function vendasConfirmadas(lista = DB.vendas) {
  return (lista || []).filter(v => (v.status || 'confirmada') === 'confirmada');
}

/* =============================================
   CARREGAMENTO DE DADOS
   ============================================= */
function montarUsuario(u) {
  return {
    id: Number(u.id),
    nome: u.nome || u.login,
    usuario: u.login,
    perfil: u.perfil || 'funcionario',
    limiteDesconto: Number(u.limite_desconto ?? 0),
    empresa_id: Number(u.empresa_id),
    empresa_nome: u.empresa_nome || 'StandardBox',
    empresa_slug: u.empresa_slug || '',
    exigir_caixa_aberto: Number(u.exigir_caixa_aberto || 0),
    recurso_whatsapp: Number(u.recurso_whatsapp ?? 1),
    recurso_importacao: Number(u.recurso_importacao ?? 1),
    aviso_cliente: String(u.aviso_cliente || ''),
    suporte: u.suporte || null,
  };
}

async function carregarProdutos() {
  const data = await BoxAPI.listarProdutos(usuarioLogado.empresa_id);
  DB.produtos = (data.produtos || []).map(p => ({
    id: Number(p.id),
    empresa_id: Number(p.empresa_id),
    codigo: String(p.codigo || ''),
    nome: String(p.nome || ''),
    marca: String(p.marca || ''),
    categoria: String(p.categoria || ''),
    precoCusto: Number(p.preco_custo ?? 0),
    precoVenda: Number(p.preco_venda ?? 0),
    estoqueAtual: Number(p.estoque_atual ?? 0),
    estoqueMinimo: Number(p.estoque_minimo ?? 5),
    unidade: String(p.unidade || 'un'),
    descricao: String(p.descricao || ''),
    beneficios: String(p.beneficios || ''),
    observacoes: String(p.observacoes || ''),
    lote: String(p.lote || ''),
    dataVencimento: p.data_vencimento || '',
    imagemPrincipalUrl: p.imagem_principal_url || '',
    imagens: Array.isArray(p.imagens) ? p.imagens : [],
    ativo: Number(p.ativo ?? 1) ? 1 : 0,
  }));
}

async function carregarVendas() {
  const data = await BoxAPI.listarVendas(usuarioLogado.empresa_id);
  DB.vendas = (data.vendas || []).map(v => ({
    id: Number(v.id),
    data: v.criado_em,
    usuario: v.usuario_nome || 'Usuário',
    usuarioId: Number(v.usuario_id || 0),
    caixaId: v.caixa_id ? Number(v.caixa_id) : null,
    clienteId: v.cliente_id ? Number(v.cliente_id) : null,
    clienteNome: v.cliente_nome || '',
    clienteTelefone: v.cliente_telefone || '',
    canal: v.canal || 'loja',
    status: v.status || 'confirmada',
    motivoCancelamento: v.motivo_cancelamento || '',
    canceladaEm: v.cancelada_em || null,
    itens: (v.itens || []).map(i => ({
      produtoId: Number(i.produto_id),
      codigo: String(i.codigo || ''),
      nome: String(i.nome || ''),
      unidade: String(i.unidade || 'un'),
      qtd: Number(i.quantidade || 0),
      precoUnit: Number(i.preco_unitario || 0),
      custoUnit: Number(i.custo_unitario || 0),
      total: Number(i.total || 0),
    })),
    totalOriginal: Number(v.total_original || 0),
    desconto: Number(v.desconto || 0),
    totalFinal: Number(v.total_final || 0),
    formaPagamento: String(v.forma_pagamento || ''),
  }));
}

async function carregarMovimentacoes() {
  const data = await BoxAPI.listarMovimentacoes(usuarioLogado.empresa_id);
  DB.movimentacoes = data.movimentacoes || [];
}

async function carregarUsuarios() {
  if (usuarioLogado?.perfil !== 'gestor') {
    DB.usuarios = [];
    return;
  }
  const data = await BoxAPI.listarUsuarios(usuarioLogado.empresa_id);
  DB.usuarios = (data.usuarios || []).map(u => ({
    ...u,
    usuario: u.login,
    limiteDesconto: Number(u.limite_desconto ?? 0),
    ativo: Boolean(Number(u.ativo)),
  }));
}

async function carregarClientes() {
  const data = await BoxAPI.listarClientes(usuarioLogado.empresa_id);
  DB.clientes = data.clientes || [];
}

async function carregarCaixa() {
  const data = await BoxAPI.consultarCaixa(usuarioLogado.empresa_id);
  caixaAtual = data.caixa || null;
  caixaHistorico = data.historico || [];
  if (usuarioLogado && data.exigir_caixa_aberto !== undefined) {
    usuarioLogado.exigir_caixa_aberto = Number(data.exigir_caixa_aberto);
  }
}

async function carregarWhatsApp() {
  const data = await BoxAPI.listarWhatsApp(usuarioLogado.empresa_id);
  DB.whatsapp = {
    conversas: data.conversas || [],
    reservas: data.reservas || [],
    canal: data.canal || null,
  };
}

async function carregarTudo() {
  await Promise.all([
    carregarProdutos(),
    carregarVendas(),
    carregarMovimentacoes(),
    carregarUsuarios(),
    carregarClientes(),
    carregarCaixa(),
    carregarWhatsApp(),
  ]);
}

/* =============================================
   AUTENTICAÇÃO E SESSÃO
   ============================================= */
function tratarSessaoExpirada() {
  if (!usuarioLogado) return;
  usuarioLogado = null;
  fecharTodosModais();
  document.getElementById('app-shell').classList.remove('visible');
  document.getElementById('tela-login').style.display = 'flex';
  document.getElementById('login-pass').value = '';
  document.getElementById('login-alert').innerHTML =
    '<div class="alert alert-danger">Sua sessão expirou ou o acesso da empresa foi alterado. Entre novamente.</div>';
}

function alternarModoLogin(modo) {
  modoLogin = modo;
  const plataforma = modo === 'plataforma';
  document.getElementById('campo-empresa-login').style.display = plataforma ? 'none' : '';
  document.getElementById('login-empresa').required = !plataforma;
  document.getElementById('label-login-user').textContent = plataforma ? 'Login da plataforma' : 'Usuário / Login';
  document.getElementById('login-user').placeholder = plataforma ? 'Login interno' : 'Digite seu usuário';
  document.getElementById('btn-login').textContent = plataforma ? 'Entrar na plataforma' : 'Entrar no sistema';
  document.getElementById('modo-empresa').className = `btn ${plataforma ? 'btn-outline' : 'btn-primary'}`;
  document.getElementById('modo-plataforma').className = `btn ${plataforma ? 'btn-primary' : 'btn-outline'}`;
  const blocoAcesso = document.getElementById('bloco-primeiro-acesso');
  const hintPlat = document.getElementById('login-hint-plataforma');
  if (blocoAcesso) blocoAcesso.style.display = plataforma ? 'none' : 'flex';
  if (hintPlat) hintPlat.style.display = plataforma ? 'block' : 'none';
  document.getElementById('login-alert').innerHTML = '';
}

function formatarTelefoneBR(valor) {
  const dig = String(valor || '').replace(/\D+/g, '').slice(0, 11);
  if (dig.length <= 2) return dig;
  if (dig.length <= 6) return `(${dig.slice(0, 2)}) ${dig.slice(2)}`;
  if (dig.length <= 10) return `(${dig.slice(0, 2)}) ${dig.slice(2, 6)}-${dig.slice(6)}`;
  return `(${dig.slice(0, 2)}) ${dig.slice(2, 7)}-${dig.slice(7)}`;
}

function prepararFormSolicitacao() {
  document.getElementById('solicitacao-alert').innerHTML = '';
  const sucessoEl = document.getElementById('solicitacao-sucesso');
  const formEl = document.getElementById('form-primeiro-acesso');
  if (sucessoEl) {
    sucessoEl.style.display = 'none';
    sucessoEl.innerHTML = '';
  }
  if (formEl) {
    formEl.style.display = '';
    const cargo = document.getElementById('sol-cargo');
    if (cargo && !cargo.value) cargo.value = 'gestor';
  }
}

function abrirSolicitacaoAcesso(ev) {
  ev?.preventDefault();
  prepararFormSolicitacao();
  document.getElementById('modal-primeiro-acesso')?.classList.add('open');
  setTimeout(() => document.getElementById('sol-nome')?.focus(), 50);
}

function fecharSolicitacaoAcesso() {
  document.getElementById('modal-primeiro-acesso')?.classList.remove('open');
}

async function enviarSolicitacaoAcesso(ev) {
  ev.preventDefault();
  const btn = document.getElementById('btn-solicitacao');
  const alertEl = document.getElementById('solicitacao-alert');
  const payload = {
    nome: document.getElementById('sol-nome').value.trim(),
    cargo: document.getElementById('sol-cargo').value.trim(),
    telefone: document.getElementById('sol-telefone').value.trim(),
    email: document.getElementById('sol-email').value.trim(),
    empresa: document.getElementById('sol-empresa').value.trim(),
    observacoes: document.getElementById('sol-observacoes')?.value.trim() || '',
    confirmou_gestor: Boolean(document.getElementById('sol-confirmacao')?.checked),
  };
  btn.disabled = true;
  btn.textContent = 'Enviando...';
  alertEl.innerHTML = '';
  try {
    const data = await BoxAPI.solicitarPrimeiroAcesso(payload);
    ev.target.reset();
    document.getElementById('sol-cargo').value = 'gestor';
    const sucessoEl = document.getElementById('solicitacao-sucesso');
    if (sucessoEl) {
      ev.target.style.display = 'none';
      const prot = data.protocolo ? ` · Protocolo #${Number(data.protocolo)}` : '';
      sucessoEl.style.display = 'block';
      sucessoEl.innerHTML = `
        <h3>✅ Solicitação recebida${esc(prot)}</h3>
        <p>${esc(data.mensagem)}</p>
        <p style="font-size:12.5px;margin-bottom:14px">
          <strong>Empresa:</strong> ${esc(payload.empresa)} · <strong>Responsável:</strong> ${esc(payload.nome)} (${esc(payload.email)})
        </p>
        <div style="display:flex;gap:8px;justify-content:flex-end;flex-wrap:wrap">
          <button type="button" class="btn btn-outline btn-sm" data-action="nova-solicitacao-acesso">Enviar outra</button>
          <button type="button" class="btn btn-primary btn-sm" data-action="fechar-primeiro-acesso">Voltar ao login</button>
        </div>`;
    } else {
      alertEl.innerHTML = `<div class="alert alert-success">${esc(data.mensagem)}</div>`;
    }
  } catch (e) {
    alertEl.innerHTML = `<div class="alert alert-danger">${esc(e.message)}</div>`;
  } finally {
    btn.disabled = false;
    btn.textContent = 'Enviar solicitação';
  }
}

async function fazerLogin(ev) {
  ev?.preventDefault();
  const empresaSlug = document.getElementById('login-empresa').value.trim();
  const login = document.getElementById('login-user').value.trim();
  const senha = document.getElementById('login-pass').value;
  const alertEl = document.getElementById('login-alert');
  const btn = document.getElementById('btn-login');

  alertEl.innerHTML = '';
  if ((modoLogin === 'empresa' && !empresaSlug) || !login || !senha) {
    alertEl.innerHTML = '<div class="alert alert-danger">Preencha todos os campos.</div>';
    return;
  }

  btn.disabled = true;
  btn.textContent = 'Entrando...';
  try {
    if (modoLogin === 'plataforma') {
      await BoxAPI.loginPlataforma(login, senha);
      window.location.href = '/painel.html';
      return;
    }
    const data = await BoxAPI.loginEmpresa(empresaSlug, login, senha);
    usuarioLogado = montarUsuario(data.usuario);
    await carregarTudo();
    entrarNoApp();
  } catch (e) {
    alertEl.innerHTML = `<div class="alert alert-danger">${esc(e.message)}</div>`;
    document.getElementById('login-pass').value = '';
  } finally {
    btn.disabled = false;
    btn.textContent = modoLogin === 'plataforma' ? 'Entrar na plataforma' : 'Entrar no sistema';
  }
}

function atualizarBannersSessao() {
  const supEl = document.getElementById('suporte-banner');
  const avEl = document.getElementById('aviso-empresa-banner');
  if (supEl) {
    if (usuarioLogado?.suporte) {
      supEl.style.display = 'flex';
      supEl.innerHTML = `
        <span>🛠️ <strong>Modo Suporte StandardBox</strong> · Operador <strong>${esc(usuarioLogado.suporte.operador_nome)}</strong> acessando <strong>${esc(usuarioLogado.empresa_nome)}</strong> como <code>${esc(usuarioLogado.usuario)}</code></span>
        <button type="button" class="btn-suporte-voltar" data-action="sair-suporte">← Voltar ao painel da plataforma</button>`;
    } else {
      supEl.style.display = 'none';
      supEl.innerHTML = '';
    }
  }
  if (avEl) {
    if (usuarioLogado?.aviso_cliente) {
      avEl.style.display = 'flex';
      avEl.innerHTML = `
        <span>📢 <strong>Comunicado StandardBox:</strong> ${esc(usuarioLogado.aviso_cliente)}</span>
        <button type="button" class="btn btn-outline btn-sm" data-action="fechar-aviso-empresa">Entendi</button>`;
    } else {
      avEl.style.display = 'none';
      avEl.innerHTML = '';
    }
  }
}

async function sairModoSuporte() {
  try {
    await BoxAPI.sairSuporte();
  } catch (e) {}
  window.location.href = '/painel.html';
}

function entrarNoApp() {
  if (!usuarioLogado) return;
  document.getElementById('tela-login').style.display = 'none';
  document.getElementById('app-shell').classList.add('visible');
  atualizarSidebarUsuario();
  atualizarBannersSessao();
  construirNav();
  navegar('dashboard');
}

async function logout() {
  if (usuarioLogado?.suporte) {
    await sairModoSuporte();
    return;
  }
  await BoxAPI.logout();
  usuarioLogado = null;
  estado.carrinho = [];
  fecharTodosModais();
  document.getElementById('app-shell').classList.remove('visible');
  document.getElementById('tela-login').style.display = 'flex';
  document.getElementById('login-pass').value = '';
  document.getElementById('login-alert').innerHTML = '';
}

function atualizarSidebarUsuario() {
  const u = usuarioLogado;
  document.getElementById('s-avatar').textContent = (u.nome || '?').charAt(0).toUpperCase();
  document.getElementById('s-uname').textContent = u.nome;
  document.getElementById('s-urole').textContent = u.perfil === 'gestor' ? 'Gestor' : 'Funcionário';
  document.getElementById('s-empresa-nome').textContent = u.empresa_nome || 'StandardBox';
  const badge = document.getElementById('topbar-user-badge');
  badge.innerHTML = `<span style="font-weight:600">${esc(u.nome)}</span><span style="color:var(--text-3)">${esc(u.perfil)}</span>`;
}

/* =============================================
   NAVEGAÇÃO
   ============================================= */
const NAV_ITEMS = [
  { id: 'dashboard', icon: '🏠', label: 'Dashboard', perfil: null },
  { id: 'catalogo', icon: '📖', label: 'Catálogo', perfil: null },
  { id: 'estoque', icon: '📦', label: 'Estoque', perfil: null },
  { id: 'caixa', icon: '💰', label: 'Caixa / PDV', perfil: null },
  { id: 'clientes', icon: '🤝', label: 'Clientes', perfil: null },
  { id: 'whatsapp', icon: '💬', label: 'WhatsApp', perfil: null },
  { id: 'relatorios', icon: '📊', label: 'Relatórios', perfil: 'gestor' },
  { id: 'usuarios', icon: '👥', label: 'Usuários', perfil: 'gestor' },
];

function construirNav() {
  const nav = document.getElementById('sidebar-nav');
  const pendentesWa = (DB.whatsapp.conversas || []).filter(c => c.status === 'aguardando_humano').length;
  nav.innerHTML = NAV_ITEMS
    .filter(n => (!n.perfil || n.perfil === usuarioLogado.perfil) && (n.id !== 'whatsapp' || usuarioLogado.recurso_whatsapp !== 0))
    .map(n => {
      const badge = n.id === 'whatsapp' && pendentesWa > 0
        ? ` <span class="badge badge-danger" style="margin-left:auto;font-size:10px">${pendentesWa}</span>`
        : '';
      return `<div class="nav-item" data-action="navegar" data-tela="${esc(n.id)}">
        <span class="n-icon">${n.icon}</span><span>${esc(n.label)}</span>${badge}
      </div>`;
    }).join('');
}

function navegar(tela) {
  estado.tela = tela;
  const titles = {
    dashboard: 'Dashboard',
    catalogo: 'Catálogo de Produtos',
    estoque: 'Estoque e Movimentações',
    caixa: 'Caixa / PDV',
    clientes: 'Clientes da Loja',
    whatsapp: 'Atendimentos WhatsApp',
    relatorios: 'Relatórios Gerenciais',
    usuarios: 'Usuários e Permissões',
  };
  document.getElementById('topbar-title').textContent = titles[tela] || tela;
  document.querySelectorAll('.nav-item').forEach(el => {
    el.classList.toggle('active', el.dataset.tela === tela);
  });
  renderPagina();
  fecharSidebar();
}

function renderPagina() {
  const el = document.getElementById('page-content');
  const map = {
    dashboard: renderDashboard,
    catalogo: renderCatalogo,
    estoque: renderEstoque,
    caixa: renderCaixa,
    clientes: renderClientes,
    whatsapp: renderWhatsApp,
    relatorios: renderRelatorios,
    usuarios: renderUsuarios,
  };
  const fn = map[estado.tela];
  if (fn) el.innerHTML = fn();
  if (estado.tela === 'caixa') {
    setTimeout(() => {
      renderListaCaixa(document.getElementById('busca-caixa')?.value || '');
      document.getElementById('leitor-codigo')?.focus();
    }, 30);
  }
}

function toggleSidebar() {
  document.getElementById('sidebar').classList.toggle('open');
  document.getElementById('sidebar-overlay').classList.toggle('visible');
}

function fecharSidebar() {
  document.getElementById('sidebar').classList.remove('open');
  document.getElementById('sidebar-overlay').classList.remove('visible');
}

/* =============================================
   DASHBOARD
   ============================================= */
function renderDashboard() {
  const isGestor = usuarioLogado.perfil === 'gestor';
  const ativos = DB.produtos.filter(p => p.ativo !== 0);
  const prodBaixos = ativos.filter(p => p.estoqueAtual <= (p.estoqueMinimo || 5));
  const confirmadas = vendasConfirmadas();
  const vendasHoje = confirmadas.filter(v => String(v.data || '').startsWith(hoje()));
  const fatHoje = vendasHoje.reduce((s, v) => s + v.totalFinal, 0);
  const fatTotal = confirmadas.reduce((s, v) => s + v.totalFinal, 0);
  const totalEstoque = ativos.reduce((s, p) => s + (p.estoqueAtual * p.precoVenda), 0);

  let custoTotal = 0;
  let lucroTotal = 0;
  if (isGestor) {
    confirmadas.forEach(v => {
      (v.itens || []).forEach(i => {
        const prod = DB.produtos.find(p => p.id === i.produtoId || p.codigo === i.codigo);
        custoTotal += (i.custoUnit || prod?.precoCusto || 0) * i.qtd;
      });
    });
    lucroTotal = fatTotal - custoTotal;
  }

  return `
  <div class="stat-grid stat-grid-4">
    <div class="stat-card">
      <div class="stat-icon" style="background:var(--info-bg)">📦</div>
      <div><div class="stat-value">${ativos.length}</div><div class="stat-label">Produtos Ativos</div></div>
    </div>
    <div class="stat-card">
      <div class="stat-icon" style="background:${prodBaixos.length > 0 ? 'var(--danger-bg)' : 'var(--success-bg)'}">⚠️</div>
      <div><div class="stat-value ${prodBaixos.length > 0 ? 'estoque-low' : ''}">${prodBaixos.length}</div><div class="stat-label">Estoque Crítico</div></div>
    </div>
    ${isGestor ? `
    <div class="stat-card">
      <div class="stat-icon" style="background:var(--success-bg)">💰</div>
      <div><div class="stat-value" style="font-size:18px">${fmt(fatHoje)}</div><div class="stat-label">Faturamento Hoje</div></div>
    </div>
    <div class="stat-card">
      <div class="stat-icon" style="background:var(--warning-bg)">📈</div>
      <div><div class="stat-value" style="font-size:18px;color:${lucroTotal >= 0 ? 'var(--success)' : 'var(--danger)'}">${fmt(lucroTotal)}</div><div class="stat-label">Lucro Total</div></div>
    </div>` : `
    <div class="stat-card">
      <div class="stat-icon" style="background:var(--success-bg)">🧾</div>
      <div><div class="stat-value">${vendasHoje.length}</div><div class="stat-label">Vendas Hoje</div></div>
    </div>
    <div class="stat-card" style="cursor:pointer" data-action="navegar" data-tela="caixa">
      <div class="stat-icon" style="background:var(--info-bg)">🛒</div>
      <div><div class="stat-value" style="color:var(--primary)">${estado.carrinho.reduce((s, i) => s + i.qtd, 0)}</div><div class="stat-label">Itens no Carrinho</div></div>
    </div>`}
  </div>

  <div class="grid-2">
    <div class="card">
      <div class="card-title">⚠️ Alertas de Estoque Crítico</div>
      <div style="max-height:300px;overflow-y:auto">
        ${prodBaixos.length === 0
          ? '<p style="color:var(--text-3);font-size:13px;text-align:center;padding:20px 0">✅ Todos os produtos com estoque adequado</p>'
          : prodBaixos.slice(0, 10).map(p => {
            const pct = Math.min(100, Math.round((p.estoqueAtual / Math.max(1, p.estoqueMinimo || 5)) * 100));
            return `<div class="alerta-box">
              <div>
                <div style="font-weight:600;font-size:13px">${esc(p.nome)}</div>
                <div style="font-size:11.5px;color:var(--text-3)">${esc(p.marca || p.categoria || '')}</div>
                <div class="progress" style="width:100px">
                  <div class="progress-fill" style="width:${pct}%;background:${p.estoqueAtual === 0 ? 'var(--danger)' : 'var(--warning)'}"></div>
                </div>
              </div>
              <span class="badge badge-danger">${p.estoqueAtual} ${esc(p.unidade)}</span>
            </div>`;
          }).join('')}
      </div>
    </div>

    ${isGestor ? `
    <div class="card">
      <div class="card-title">💼 Resumo Financeiro</div>
      <div class="grid-2" style="gap:12px;margin:0">
        <div class="rel-card"><div style="font-size:11px;color:var(--text-3);margin-bottom:4px">FATURAMENTO LÍQUIDO</div><div style="font-size:20px;font-weight:700;color:var(--success)">${fmt(fatTotal)}</div></div>
        <div class="rel-card"><div style="font-size:11px;color:var(--text-3);margin-bottom:4px">VALOR EM ESTOQUE</div><div style="font-size:20px;font-weight:700;color:var(--primary)">${fmt(totalEstoque)}</div></div>
        <div class="rel-card"><div style="font-size:11px;color:var(--text-3);margin-bottom:4px">CUSTO HISTÓRICO</div><div style="font-size:20px;font-weight:700;color:var(--warning)">${fmt(custoTotal)}</div></div>
        <div class="rel-card"><div style="font-size:11px;color:var(--text-3);margin-bottom:4px">LUCRO REAL</div><div style="font-size:20px;font-weight:700;color:${lucroTotal >= 0 ? 'var(--success)' : 'var(--danger)'}">${fmt(lucroTotal)}</div></div>
      </div>
      <button type="button" class="btn btn-primary" style="width:100%;margin-top:16px" data-action="navegar" data-tela="relatorios">📊 Ver Relatórios Completos</button>
    </div>` : `
    <div class="card">
      <div class="card-title">📈 Minhas Últimas Vendas</div>
      ${confirmadas.filter(v => v.usuarioId === usuarioLogado.id).slice(0, 5).map(v => `
        <div style="display:flex;justify-content:space-between;align-items:center;padding:8px 0;border-bottom:1px solid var(--bg-2)">
          <div>
            <div style="font-weight:600;font-size:13px">Venda #${v.id}</div>
            <div style="font-size:11.5px;color:var(--text-3)">${fmtData(v.data)} · ${v.itens.length} item(s) · ${esc(v.formaPagamento)}</div>
          </div>
          <span style="font-weight:700;color:var(--success)">${fmt(v.totalFinal)}</span>
        </div>`).join('') || '<p style="color:var(--text-3);font-size:13px;padding:16px 0;text-align:center">Nenhuma venda realizada ainda</p>'}
      <button type="button" class="btn btn-primary" style="width:100%;margin-top:16px" data-action="navegar" data-tela="caixa">💰 Nova Venda</button>
    </div>`}
  </div>

  <div class="grid-2" style="margin-top:20px">
    <div class="card">
      <div class="card-title">🧾 Últimas vendas</div>
      <div class="dashboard-detail">
        ${DB.vendas.slice(0, 8).map(v => `
          <div class="rel-card ${v.status === 'cancelada' ? 'venda-cancelada' : ''}">
            <div style="display:flex;justify-content:space-between;gap:10px;align-items:center">
              <div>
                <strong>Venda #${v.id}</strong> ${v.status === 'cancelada' ? '<span class="badge badge-danger">Estornada</span>' : ''}
                <div style="font-size:11px;color:var(--text-3)">${fmtDataHora(v.data)} · ${esc(v.usuario)}${v.clienteNome ? ` · ${esc(v.clienteNome)}` : ''}</div>
              </div>
              <div style="display:flex;align-items:center;gap:6px">
                <strong style="color:${v.status === 'cancelada' ? 'var(--danger)' : 'var(--success)'}">${fmt(v.totalFinal)}</strong>
                <button type="button" class="btn btn-outline btn-sm" data-action="ver-recibo" data-id="${v.id}" title="Ver comprovante">🧾</button>
              </div>
            </div>
            <div style="font-size:11.5px;color:var(--text-2);margin-top:7px">
              ${v.itens.map(i => `${i.qtd}× ${esc(i.nome || i.codigo)} (${fmt(i.total)})`).join(' · ') || 'Sem itens'}
            </div>
          </div>`).join('') || '<p style="color:var(--text-3);font-size:13px;text-align:center;padding:20px">Nenhuma venda registrada.</p>'}
      </div>
    </div>
    <div class="card">
      <div class="card-title">🔄 Últimas movimentações de estoque</div>
      <div class="dashboard-detail">
        ${(DB.movimentacoes || []).slice(0, 10).map(m => `
          <div class="rel-card" style="display:flex;justify-content:space-between;align-items:center;gap:12px">
            <div>
              <strong>${esc(m.produto_nome || m.codigo || 'Produto')}</strong>
              <div style="font-size:11px;color:var(--text-3)">${fmtDataHora(m.criado_em)} · ${esc(m.motivo || 'Sem motivo')}</div>
            </div>
            <span class="badge ${m.tipo === 'entrada' ? 'badge-success' : m.tipo === 'saida' ? 'badge-danger' : 'badge-warning'}">${m.tipo === 'entrada' ? '+' : m.tipo === 'saida' ? '−' : '↕'} ${m.quantidade} ${esc(m.unidade || 'un')}</span>
          </div>`).join('') || '<p style="color:var(--text-3);font-size:13px;text-align:center;padding:20px">Nenhuma movimentação registrada.</p>'}
      </div>
      <button type="button" class="btn btn-outline btn-sm" style="width:100%;margin-top:10px" data-action="navegar" data-tela="estoque">Ver movimentações completas</button>
    </div>
  </div>`;
}

/* =============================================
   CATÁLOGO
   ============================================= */
function imagemProdutoHTML(produto, tamanho = 58) {
  const url = produto?.imagemPrincipalUrl || '';
  const nomeSeguro = esc(produto?.nome || 'Produto');
  const estilo = `width:${tamanho}px;height:${tamanho}px;object-fit:cover;border-radius:10px;flex:0 0 ${tamanho}px`;
  return url
    ? `<img src="${esc(url)}" alt="${nomeSeguro}" loading="lazy" style="${estilo};border:1px solid var(--border);background:var(--card-2)">`
    : `<div aria-label="Produto sem imagem" style="${estilo};display:flex;align-items:center;justify-content:center;background:var(--bg);border:1px dashed var(--border);font-size:${Math.max(18, Math.round(tamanho * 0.42))}px">📦</div>`;
}

function renderCatalogo() {
  const marcas = ['Todas', ...new Set(DB.produtos.map(p => p.marca).filter(Boolean))];
  const cats = ['Todas', ...new Set(DB.produtos.map(p => p.categoria).filter(Boolean))];
  const prods = DB.produtos.filter(p => p.ativo !== 0).filter(p => {
    const okM = estado.filtroMarca === 'Todas' || p.marca === estado.filtroMarca;
    const okC = estado.filtroCategoria === 'Todas' || p.categoria === estado.filtroCategoria;
    const okB = !estado.busca || [p.nome, p.marca, p.codigo, p.categoria].join(' ').toLowerCase().includes(estado.busca.toLowerCase());
    return okM && okC && okB;
  });
  const isGestor = usuarioLogado.perfil === 'gestor';

  return `
  <div class="card">
    <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:14px;flex-wrap:wrap;gap:10px">
      <div class="card-title" style="margin:0">📖 Catálogo — ${prods.length} produto(s)</div>
      ${isGestor ? `<div style="display:flex;gap:8px;flex-wrap:wrap">
        <button type="button" class="btn btn-outline btn-sm" data-action="abrir-cadastros">⚙️ Marcas e categorias</button>
        ${usuarioLogado.recurso_importacao !== 0 ? `<button type="button" class="btn btn-outline btn-sm" data-action="acionar-importacao">⬆️ Importar Excel</button>
        <input id="arquivo-importacao" type="file" accept=".xlsx,.xls,.csv" style="display:none">` : ''}
        <button type="button" class="btn btn-primary btn-sm" data-action="novo-produto">+ Novo Produto</button>
      </div>` : ''}
    </div>

    <input class="form-control" id="busca-catalogo" type="search" placeholder="🔍 Buscar produto, marca ou código..." value="${esc(estado.busca)}" style="margin-bottom:12px">

    <div style="margin-bottom:8px">
      <div style="font-size:11px;color:var(--text-3);font-weight:600;margin-bottom:6px">MARCA</div>
      <div class="filtros">
        ${marcas.map(m => `<button type="button" class="filtro-btn ${estado.filtroMarca === m ? 'ativo' : ''}" data-action="filtrar-marca" data-valor="${esc(m)}">${esc(m)}</button>`).join('')}
      </div>
    </div>
    <div style="margin-bottom:16px">
      <div style="font-size:11px;color:var(--text-3);font-weight:600;margin-bottom:6px">CATEGORIA</div>
      <div class="filtros">
        ${cats.map(c => `<button type="button" class="filtro-btn ${estado.filtroCategoria === c ? 'ativo' : ''}" data-action="filtrar-categoria" data-valor="${esc(c)}">${esc(c)}</button>`).join('')}
      </div>
    </div>

    <div class="grid-auto">
      ${prods.length === 0
        ? '<p style="color:var(--text-3);text-align:center;padding:40px;grid-column:1/-1">Nenhum produto encontrado.</p>'
        : prods.map(p => {
          const baixo = p.estoqueAtual <= (p.estoqueMinimo || 5);
          const val = statusValidade(p.dataVencimento);
          return `<div class="produto-card">
            <div style="display:flex;gap:12px;align-items:flex-start;margin-bottom:10px">
              ${imagemProdutoHTML(p, 64)}
              <div style="flex:1;min-width:0">
                <div style="font-weight:700;font-size:14px;color:var(--text)">${esc(p.nome)}</div>
                <div style="font-size:11.5px;color:var(--text-3);margin-top:2px">${esc(p.codigo)}</div>
              </div>
              <div style="text-align:right">
                <div style="font-size:17px;font-weight:700;color:var(--primary)">${fmt(p.precoVenda)}</div>
                <span class="badge ${baixo ? 'badge-danger' : 'badge-success'}" style="font-size:10px">${p.estoqueAtual} ${esc(p.unidade)}</span>
              </div>
            </div>
            <div style="display:flex;gap:6px;flex-wrap:wrap;margin-bottom:10px">
              ${p.marca ? `<span class="tag tag-brand">${esc(p.marca)}</span>` : ''}
              ${p.categoria ? `<span class="tag tag-cat">${esc(p.categoria)}</span>` : ''}
            </div>
            ${p.descricao ? `<div style="font-size:12px;color:var(--text-2);margin-bottom:8px;line-height:1.5">${esc(p.descricao)}</div>` : ''}
            <div style="display:flex;gap:8px;flex-wrap:wrap;margin:8px 0;font-size:11.5px">
              ${p.lote ? `<span class="tag tag-neutral">Lote: ${esc(p.lote)}</span>` : ''}
              ${p.dataVencimento ? `<span class="tag tag-cat ${esc(val.classe)}">${esc(val.texto)}</span>` : ''}
            </div>
            <div style="display:flex;gap:6px;flex-wrap:wrap;margin-top:8px">
              <button type="button" class="btn btn-success btn-sm" data-action="add-carrinho" data-id="${p.id}">🛒 Venda</button>
              ${isGestor ? `<button type="button" class="btn btn-outline btn-sm" data-action="mov-estoque" data-id="${p.id}">📦 Estoque</button>` : ''}
              ${isGestor ? `<button type="button" class="btn btn-outline btn-sm" data-action="editar-produto" data-id="${p.id}">✏️</button>` : ''}
              ${isGestor ? `<button type="button" class="btn btn-danger btn-sm" data-action="remover-produto" data-id="${p.id}">🗑️</button>` : ''}
            </div>
          </div>`;
        }).join('')}
    </div>
  </div>`;
}

/* =============================================
   ESTOQUE
   ============================================= */
function renderEstoque() {
  const isGestor = usuarioLogado.perfil === 'gestor';
  const cats = [...new Set(DB.produtos.map(p => p.categoria).filter(Boolean))];
  const marcas = [...new Set(DB.produtos.map(p => p.marca).filter(Boolean))];
  const busca = estado.filtroProduto.toLowerCase();

  const prods = DB.produtos.filter(p => p.ativo !== 0 &&
    (!busca || (p.nome + p.codigo + p.categoria + p.marca).toLowerCase().includes(busca)) &&
    (!estado.filtroCategoriaProd || p.categoria === estado.filtroCategoriaProd) &&
    (!estado.filtroMarcaProd || p.marca === estado.filtroMarcaProd)
  );

  const total = prods.length;
  const paginas = Math.max(1, Math.ceil(total / estado.itensPorPagina));
  if (estado.paginaProduto > paginas) estado.paginaProduto = 1;
  const inicio = (estado.paginaProduto - 1) * estado.itensPorPagina;
  const prodsPage = prods.slice(inicio, inicio + estado.itensPorPagina);

  return `
  <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:16px;flex-wrap:wrap;gap:10px">
    <h2 style="font-size:17px;font-weight:700">Estoque de Produtos</h2>
    ${isGestor ? '<button type="button" class="btn btn-primary btn-sm" data-action="novo-produto">+ Novo Produto</button>' : ''}
  </div>

  <div class="card">
    <div class="search-bar">
      <input class="form-control" id="filtro-estoque-busca" placeholder="Buscar produto..." value="${esc(estado.filtroProduto)}">
      <select class="form-control" id="filtro-estoque-cat" style="width:180px">
        <option value="">Todas Categorias</option>
        ${cats.map(c => `<option value="${esc(c)}" ${estado.filtroCategoriaProd === c ? 'selected' : ''}>${esc(c)}</option>`).join('')}
      </select>
      <select class="form-control" id="filtro-estoque-marca" style="width:180px">
        <option value="">Todas Marcas</option>
        ${marcas.map(m => `<option value="${esc(m)}" ${estado.filtroMarcaProd === m ? 'selected' : ''}>${esc(m)}</option>`).join('')}
      </select>
    </div>

    <div class="table-wrap">
      <table class="table">
        <thead>
          <tr>
            <th>Código</th><th>Produto</th><th>Marca</th><th>Categoria</th><th>Lote / Validade</th>
            <th>Preço Venda</th>${isGestor ? '<th>Custo</th>' : ''}<th>Estoque</th>${isGestor ? '<th>Ações</th>' : ''}
          </tr>
        </thead>
        <tbody>
          ${prodsPage.map(p => {
            const baixo = p.estoqueAtual <= (p.estoqueMinimo || 5);
            const val = statusValidade(p.dataVencimento);
            return `<tr class="${baixo ? 'estoque-low-row' : ''}">
              <td><span style="font-family:var(--mono);font-size:12px">${esc(p.codigo || '—')}</span></td>
              <td>
                <div style="display:flex;align-items:center;gap:8px">${imagemProdutoHTML(p, 38)}<div style="font-weight:600">${esc(p.nome)}</div></div>
                <div style="font-size:11.5px;color:var(--text-3)">${esc(p.descricao.slice(0, 48))}${p.descricao.length > 48 ? '…' : ''}</div>
              </td>
              <td><span class="tag tag-brand">${esc(p.marca || '—')}</span></td>
              <td><span class="tag tag-cat">${esc(p.categoria || '—')}</span></td>
              <td>
                <div style="font-family:var(--mono);font-size:11px">${esc(p.lote || '—')}</div>
                ${p.dataVencimento ? `<div class="${esc(val.classe)}" style="font-size:11px">${esc(val.texto)}</div>` : '<div style="font-size:11px;color:var(--text-3)">Sem validade</div>'}
              </td>
              <td><strong>${fmt(p.precoVenda)}</strong></td>
              ${isGestor ? `<td style="color:var(--text-2)">${fmt(p.precoCusto)}</td>` : ''}
              <td>
                <span class="${baixo ? 'estoque-low' : ''}">${p.estoqueAtual} ${esc(p.unidade)}</span>
                ${baixo ? ' <span class="badge badge-danger" style="font-size:10px">crítico</span>' : ''}
                <div style="font-size:10.5px;color:var(--text-3)">mín: ${p.estoqueMinimo}</div>
              </td>
              ${isGestor ? `<td style="white-space:nowrap">
                <button type="button" class="btn btn-outline btn-sm" data-action="editar-produto" data-id="${p.id}" title="Editar">✏️</button>
                <button type="button" class="btn btn-outline btn-sm" data-action="mov-estoque" data-id="${p.id}" title="Movimentar">📦</button>
                <button type="button" class="btn btn-danger btn-sm" data-action="remover-produto" data-id="${p.id}" title="Remover">🗑️</button>
              </td>` : ''}
            </tr>`;
          }).join('') || '<tr><td colspan="9" style="text-align:center;color:var(--text-3)">Nenhum produto encontrado</td></tr>'}
        </tbody>
      </table>
    </div>
    ${paginas > 1 ? `<div class="pagination">${Array.from({ length: paginas }, (_, i) => `<button type="button" class="page-btn ${estado.paginaProduto === i + 1 ? 'active' : ''}" data-action="pagina-estoque" data-page="${i + 1}">${i + 1}</button>`).join('')}</div>` : ''}
    <div style="font-size:12px;color:var(--text-3);margin-top:10px">${total} produto(s) encontrado(s)</div>
  </div>

  <div class="card" style="margin-top:16px">
    <div class="card-title">🧾 Últimas movimentações de estoque</div>
    <div class="table-wrap">
      <table class="table">
        <thead><tr><th>Data</th><th>Produto</th><th>Tipo</th><th>Quantidade</th><th>Motivo</th><th>Usuário</th></tr></thead>
        <tbody>
          ${(DB.movimentacoes || []).slice(0, 30).map(m => `
            <tr>
              <td style="white-space:nowrap">${fmtDataHora(m.criado_em)}</td>
              <td><strong>${esc(m.produto_nome || m.codigo || '—')}</strong><div style="font-size:11px;color:var(--text-3)">${esc(m.codigo || '')}</div></td>
              <td><span class="badge ${m.tipo === 'entrada' ? 'badge-success' : m.tipo === 'saida' ? 'badge-danger' : 'badge-warning'}">${esc(m.tipo)}</span></td>
              <td>${m.quantidade} ${esc(m.unidade || 'un')}</td>
              <td>${esc(m.motivo || '—')}</td>
              <td>${esc(m.usuario_nome || '—')}</td>
            </tr>`).join('') || '<tr><td colspan="6" style="text-align:center;color:var(--text-3)">Nenhuma movimentação registrada</td></tr>'}
        </tbody>
      </table>
    </div>
  </div>`;
}

/* =============================================
   CAIXA / PDV + SCANNER DE CÂMERA + RECIBO
   ============================================= */
function renderCaixa() {
  const isGestor = usuarioLogado.perfil === 'gestor';
  const total = estado.carrinho.reduce((s, i) => s + i.qtd * i.precoVenda, 0);

  return `
  <div class="card" style="margin-bottom:16px">
    <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap">
      <div>
        <strong>💵 Controle de Caixa</strong>
        <div style="font-size:12.5px;color:var(--text-2);margin-top:2px">
          ${caixaAtual
            ? `Aberto desde ${fmtDataHora(caixaAtual.aberto_em)} por ${esc(caixaAtual.usuario_abertura_nome || usuarioLogado.nome)}`
            : 'Nenhum caixa aberto no momento.'}
        </div>
      </div>
      <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center">
        ${isGestor ? `<label style="font-size:12px;display:flex;align-items:center;gap:5px;color:var(--text-2)">
          <input type="checkbox" id="chk-exigir-caixa" ${usuarioLogado.exigir_caixa_aberto ? 'checked' : ''}> Exigir caixa aberto p/ vender
        </label>` : ''}
        ${isGestor && !caixaAtual ? '<button type="button" class="btn btn-primary btn-sm" data-action="abrir-caixa-modal">Abrir caixa</button>' : ''}
        ${isGestor && caixaAtual ? `
          <button type="button" class="btn btn-outline btn-sm" data-action="caixa-mov-modal" data-tipo="suprimento">+ Suprimento</button>
          <button type="button" class="btn btn-outline btn-sm" data-action="caixa-mov-modal" data-tipo="sangria">− Sangria</button>
          <button type="button" class="btn btn-danger btn-sm" data-action="fechar-caixa-modal">Fechar caixa</button>` : ''}
        <button type="button" class="btn btn-outline btn-sm" data-action="ver-historico-caixa">Histórico (${caixaHistorico.length})</button>
      </div>
    </div>
    ${caixaAtual ? `
      <div class="caixa-resumo-grid">
        <div class="caixa-kpi"><span>Saldo Inicial</span><strong>${fmt(caixaAtual.saldo_inicial)}</strong></div>
        <div class="caixa-kpi"><span>Vendas (${caixaAtual.qtd_vendas || 0})</span><strong style="color:var(--success)">${fmt(caixaAtual.total_vendas)}</strong></div>
        <div class="caixa-kpi"><span>Em Dinheiro</span><strong>${fmt(caixaAtual.vendas_dinheiro)}</strong></div>
        <div class="caixa-kpi"><span>Suprimentos / Sangrias</span><strong>+${fmt(caixaAtual.total_suprimentos)} / −${fmt(caixaAtual.total_sangrias)}</strong></div>
        <div class="caixa-kpi"><span>Esperado na Gaveta</span><strong style="color:var(--primary)">${fmt(caixaAtual.saldo_esperado_dinheiro)}</strong></div>
      </div>` : ''}
  </div>

  ${estado.reservaAtivaId ? `<div class="empresa-banner">
    <span>💬 Finalizando venda a partir da <strong>Reserva WhatsApp #${estado.reservaAtivaId}</strong></span>
    <button type="button" class="btn btn-outline btn-sm" data-action="limpar-reserva-pdv">Desvincular</button>
  </div>` : ''}

  <div class="grid-2" style="align-items:start">
    <div>
      <div class="card">
        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:10px;gap:8px;flex-wrap:wrap">
          <div class="card-title" style="margin:0">🔍 Buscar Produto</div>
          <button type="button" class="btn btn-outline btn-sm" data-action="abrir-camera-scanner">📷 Ler com câmera</button>
        </div>
        <label class="form-label" for="leitor-codigo">Leitor de código de barras (USB ou digitação + Enter)</label>
        <input class="form-control" id="leitor-codigo" inputmode="numeric" autocomplete="off" placeholder="Bipe o código de barras e aguarde o Enter" style="margin-bottom:8px">
        <input class="form-control" type="search" id="busca-caixa" placeholder="Buscar por nome, marca ou código..." style="margin-bottom:12px">
        <div id="lista-caixa" style="max-height:430px;overflow-y:auto"></div>
      </div>
    </div>

    <div style="position:sticky;top:calc(var(--topbar-h) + 16px)">
      <div class="caixa-total">
        <div class="total-label">Total da Venda</div>
        <div class="total-valor">${fmt(total)}</div>
        <div class="total-sub">${estado.carrinho.reduce((s, i) => s + i.qtd, 0)} item(s) · ${esc(usuarioLogado.nome)}</div>
      </div>

      <div class="card">
        <div class="card-title">🛒 Carrinho</div>
        <div style="max-height:260px;overflow-y:auto">
          ${estado.carrinho.length === 0
            ? '<p style="color:var(--text-3);text-align:center;padding:20px;font-size:13px">Nenhum item adicionado</p>'
            : estado.carrinho.map((it, i) => `
              <div class="venda-item">
                <div class="venda-item-info">
                  <div class="nome">${esc(it.nome)}</div>
                  <div class="detalhe">${it.qtd}× ${fmt(it.precoVenda)}</div>
                </div>
                <span class="venda-item-total">${fmt(it.qtd * it.precoVenda)}</span>
                <button type="button" class="btn btn-danger btn-sm" data-action="remover-item-caixa" data-index="${i}">×</button>
              </div>`).join('')}
        </div>

        ${estado.carrinho.length > 0 ? `
          <div style="border-top:1px solid var(--bg-2);padding-top:14px;margin-top:4px">
            <div class="form-group">
              <label class="form-label" for="cliente-caixa">Cliente (opcional)</label>
              <select class="form-control" id="cliente-caixa">
                <option value="">Consumidor avulso</option>
                ${DB.clientes.map(c => `<option value="${c.id}" ${String(estado.clienteSelecionadoId) === String(c.id) ? 'selected' : ''}>${esc(c.nome)}${c.telefone ? ` · ${esc(c.telefone)}` : ''}</option>`).join('')}
              </select>
            </div>
            <div class="form-row">
              <div class="form-group">
                <label class="form-label" for="desc-caixa">Desconto % (máx. ${usuarioLogado.limiteDesconto}%)</label>
                <input class="form-control" id="desc-caixa" type="number" min="0" max="${usuarioLogado.limiteDesconto}" value="0">
              </div>
              <div class="form-group">
                <label class="form-label" for="pgto-caixa">Forma de Pagamento</label>
                <select class="form-control" id="pgto-caixa">
                  <option>Dinheiro</option><option>PIX</option><option>Cartão Débito</option><option>Cartão Crédito</option>
                </select>
              </div>
            </div>
            <div id="desc-preview" style="font-size:12px;color:var(--text-3);margin-bottom:12px;text-align:right"></div>
            <button type="button" id="btn-finalizar-venda" class="btn btn-success btn-full btn-lg" data-action="finalizar-venda">✅ Finalizar Venda</button>
            <button type="button" class="btn btn-outline btn-full" data-action="limpar-carrinho" style="margin-top:8px">Cancelar Carrinho</button>
          </div>` : ''}
      </div>
    </div>
  </div>`;
}

function renderListaCaixa(busca = '') {
  const div = document.getElementById('lista-caixa');
  if (!div) return;
  const termo = busca.toLowerCase();
  const lista = DB.produtos.filter(p => p.ativo !== 0 && p.estoqueAtual > 0 &&
    (!termo || (p.nome + ' ' + p.codigo + ' ' + p.marca).toLowerCase().includes(termo))
  ).slice(0, 30);

  div.innerHTML = lista.length === 0
    ? '<p style="color:var(--text-3);text-align:center;padding:20px;font-size:13px">Nenhum produto com estoque</p>'
    : lista.map(p => `
      <div style="display:flex;align-items:center;gap:10px;padding:10px;border-radius:var(--radius);cursor:pointer" data-action="add-carrinho" data-id="${p.id}">
        <div style="flex:1;min-width:0">
          <div style="display:flex;align-items:center;gap:8px">${imagemProdutoHTML(p, 42)}<div style="font-weight:600;font-size:13px">${esc(p.nome)} ${p.marca ? `<span class="tag tag-brand" style="font-size:10px">${esc(p.marca)}</span>` : ''}</div></div>
          <div style="font-size:12px;color:var(--text-2)">${fmt(p.precoVenda)} · ${p.estoqueAtual} ${esc(p.unidade)} disponível</div>
        </div>
        <button type="button" class="btn btn-success btn-sm" data-action="add-carrinho" data-id="${p.id}">+ Add</button>
      </div>`).join('');
}

function adicionarCarrinhoPorId(produtoId, qtdAdicionar = 1) {
  const prod = DB.produtos.find(p => p.id === Number(produtoId) && p.ativo !== 0);
  if (!prod) return showToast('Produto não encontrado ou inativo.', 'error');
  if (prod.estoqueAtual <= 0) return showToast('Sem estoque disponível!', 'error');
  const item = estado.carrinho.find(i => i.id === prod.id);
  if (item) {
    if (item.qtd + qtdAdicionar > prod.estoqueAtual) return showToast('Quantidade máxima em estoque atingida!', 'error');
    item.qtd += qtdAdicionar;
  } else {
    estado.carrinho.push({ ...prod, qtd: Math.min(qtdAdicionar, prod.estoqueAtual) });
  }
  if (estado.tela !== 'caixa') {
    showToast(`${prod.nome} adicionado ao carrinho!`, 'success');
  } else {
    renderPagina();
  }
}

function atualizarDesconto() {
  const input = document.getElementById('desc-caixa');
  const preview = document.getElementById('desc-preview');
  if (!input || !preview) return;
  const desc = Math.max(0, Math.min(parseFloat(input.value) || 0, usuarioLogado.limiteDesconto));
  input.value = desc;
  const total = estado.carrinho.reduce((s, i) => s + i.qtd * i.precoVenda, 0);
  const valDesc = total * (desc / 100);
  preview.innerHTML = valDesc > 0
    ? `Desconto: -${fmt(valDesc)} → <strong style="color:var(--success)">${fmt(total - valDesc)}</strong>`
    : '';
}

async function finalizarVenda() {
  if (!estado.carrinho.length) return showToast('Carrinho vazio!', 'error');
  const desconto = Math.max(0, Math.min(parseFloat(document.getElementById('desc-caixa')?.value || '0') || 0, usuarioLogado.limiteDesconto));
  const pgto = document.getElementById('pgto-caixa')?.value || 'Dinheiro';
  const clienteId = Number(document.getElementById('cliente-caixa')?.value || 0) || null;

  const btn = document.getElementById('btn-finalizar-venda');
  if (btn) { btn.disabled = true; btn.textContent = 'Registrando...'; }
  try {
    const resp = await BoxAPI.criarVenda({
      empresa_id: usuarioLogado.empresa_id,
      canal: estado.reservaAtivaId ? 'whatsapp' : 'loja',
      desconto,
      forma_pagamento: pgto,
      cliente_id: clienteId,
      reserva_id: estado.reservaAtivaId,
      conversa_id: estado.conversaAtivaId,
      itens: estado.carrinho.map(i => ({ produto_id: i.id, codigo: i.codigo, quantidade: i.qtd })),
    });
    estado.carrinho = [];
    estado.clienteSelecionadoId = '';
    estado.reservaAtivaId = null;
    estado.conversaAtivaId = null;
    await carregarTudo();
    construirNav();
    renderPagina();
    showToast(`✅ Venda #${resp.id} registrada — ${fmt(resp.total_final)}`, 'success');
    abrirReciboVenda(resp.id);
  } catch (e) {
    showToast(e.message, 'error');
  } finally {
    if (btn) { btn.disabled = false; btn.textContent = '✅ Finalizar Venda'; }
  }
}

function abrirReciboVenda(vendaId) {
  const v = DB.vendas.find(x => x.id === Number(vendaId));
  if (!v) return showToast('Venda não encontrada.', 'error');
  const textoWa = [
    `*${usuarioLogado.empresa_nome} — Comprovante de Venda #${v.id}*`,
    `Data: ${fmtDataHora(v.data)}`,
    v.clienteNome ? `Cliente: ${v.clienteNome}` : '',
    'Itens:',
    ...v.itens.map(i => `- ${i.qtd}x ${i.nome}: ${fmt(i.total)}`),
    v.desconto > 0 ? `Desconto: ${v.desconto}%` : '',
    `*Total: ${fmt(v.totalFinal)} (${v.formaPagamento})*`,
    'Obrigado pela preferência!',
  ].filter(Boolean).join('\n');
  const tel = somenteDigitos(v.clienteTelefone);
  const waUrl = `https://wa.me/${tel}?text=${encodeURIComponent(textoWa)}`;

  document.getElementById('modal-generico-content').innerHTML = `
    <div class="modal-header">
      <span class="modal-title">🧾 Comprovante Não Fiscal #${v.id}</span>
      <button type="button" class="modal-close" data-action="fechar-modal" data-modal="modal-generico">×</button>
    </div>
    <div id="area-impressao-recibo" class="recibo-papel">
      <div style="text-align:center">
        <strong>${esc(usuarioLogado.empresa_nome)}</strong><br>
        <small>COMPROVANTE NÃO FISCAL · VENDA #${v.id}</small>
      </div>
      <hr>
      <div>Data: ${esc(fmtDataHora(v.data))}</div>
      <div>Atendente: ${esc(v.usuario)}</div>
      ${v.clienteNome ? `<div>Cliente: ${esc(v.clienteNome)}</div>` : ''}
      <div>Status: ${v.status === 'cancelada' ? 'ESTORNADA' : 'CONFIRMADA'}</div>
      <hr>
      ${v.itens.map(i => `<div style="display:flex;justify-content:space-between;gap:8px">
        <span>${i.qtd}x ${esc(i.nome)}</span><span>${fmt(i.total)}</span>
      </div>`).join('')}
      <hr>
      ${v.desconto > 0 ? `<div style="display:flex;justify-content:space-between"><span>Subtotal</span><span>${fmt(v.totalOriginal)}</span></div>
      <div style="display:flex;justify-content:space-between"><span>Desconto (${v.desconto}%)</span><span>-${fmt(v.totalOriginal - v.totalFinal)}</span></div>` : ''}
      <div style="display:flex;justify-content:space-between;font-weight:700;font-size:14px">
        <span>TOTAL (${esc(v.formaPagamento)})</span><span>${fmt(v.totalFinal)}</span>
      </div>
    </div>
    <div style="display:flex;gap:8px;margin-top:14px;flex-wrap:wrap">
      <button type="button" class="btn btn-primary" style="flex:1" data-action="imprimir-recibo">🖨️ Imprimir</button>
      <a class="btn btn-success" style="flex:1;text-align:center" href="${esc(waUrl)}" target="_blank" rel="noopener noreferrer">💬 Enviar WhatsApp</a>
    </div>`;
  document.getElementById('modal-generico').classList.add('open');
}

function abrirModalAbrirCaixa() {
  document.getElementById('modal-generico-content').innerHTML = `
    <div class="modal-header"><span class="modal-title">💵 Abrir Caixa</span><button type="button" class="modal-close" data-action="fechar-modal" data-modal="modal-generico">×</button></div>
    <form id="form-abrir-caixa">
      <div class="form-group"><label class="form-label" for="cx-saldo-inicial">Saldo inicial em gaveta (R$)</label><input id="cx-saldo-inicial" type="number" step="0.01" min="0" value="0" class="form-control" required></div>
      <button class="btn btn-primary btn-full" type="submit">Confirmar abertura</button>
    </form>`;
  document.getElementById('modal-generico').classList.add('open');
  document.getElementById('form-abrir-caixa').addEventListener('submit', async ev => {
    ev.preventDefault();
    try {
      await BoxAPI.acaoCaixa({ empresa_id: usuarioLogado.empresa_id, acao: 'abrir', saldo_inicial: parseFloat(document.getElementById('cx-saldo-inicial').value || '0') || 0 });
      fecharModal('modal-generico');
      await carregarCaixa();
      renderPagina();
      showToast('Caixa aberto com sucesso!', 'success');
    } catch (e) { showToast(e.message, 'error'); }
  });
}

function abrirModalMovCaixa(tipo) {
  const titulo = tipo === 'suprimento' ? '➕ Suprimento de Caixa' : '➖ Sangria de Caixa';
  document.getElementById('modal-generico-content').innerHTML = `
    <div class="modal-header"><span class="modal-title">${titulo}</span><button type="button" class="modal-close" data-action="fechar-modal" data-modal="modal-generico">×</button></div>
    <form id="form-mov-caixa">
      <div class="form-group"><label class="form-label" for="cx-mov-valor">Valor (R$)</label><input id="cx-mov-valor" type="number" step="0.01" min="0.01" class="form-control" required></div>
      <div class="form-group"><label class="form-label" for="cx-mov-motivo">Motivo *</label><input id="cx-mov-motivo" class="form-control" placeholder="Ex.: troco inicial, retirada para banco..." required></div>
      <button class="btn btn-primary btn-full" type="submit">Registrar</button>
    </form>`;
  document.getElementById('modal-generico').classList.add('open');
  document.getElementById('form-mov-caixa').addEventListener('submit', async ev => {
    ev.preventDefault();
    try {
      await BoxAPI.acaoCaixa({
        empresa_id: usuarioLogado.empresa_id,
        acao: tipo,
        valor: parseFloat(document.getElementById('cx-mov-valor').value || '0'),
        motivo: document.getElementById('cx-mov-motivo').value.trim(),
      });
      fecharModal('modal-generico');
      await carregarCaixa();
      renderPagina();
      showToast('Movimentação de caixa registrada.', 'success');
    } catch (e) { showToast(e.message, 'error'); }
  });
}

function abrirModalFecharCaixa() {
  if (!caixaAtual) return showToast('Não há caixa aberto.', 'warning');
  const esperado = Number(caixaAtual.saldo_esperado_dinheiro || 0);
  document.getElementById('modal-generico-content').innerHTML = `
    <div class="modal-header"><span class="modal-title">🔒 Fechamento de Caixa</span><button type="button" class="modal-close" data-action="fechar-modal" data-modal="modal-generico">×</button></div>
    <div class="rel-card" style="margin-bottom:14px">
      <div>Saldo inicial: <strong>${fmt(caixaAtual.saldo_inicial)}</strong></div>
      <div>Vendas em dinheiro: <strong>${fmt(caixaAtual.vendas_dinheiro)}</strong> · Total vendas: <strong>${fmt(caixaAtual.total_vendas)}</strong></div>
      <div>Suprimentos: <strong>+${fmt(caixaAtual.total_suprimentos)}</strong> · Sangrias: <strong>−${fmt(caixaAtual.total_sangrias)}</strong></div>
      <div style="margin-top:6px;font-size:15px">Saldo esperado em dinheiro: <strong style="color:var(--primary)">${fmt(esperado)}</strong></div>
    </div>
    <form id="form-fechar-caixa">
      <div class="form-group"><label class="form-label" for="cx-valor-fech">Valor contado na gaveta (R$)</label><input id="cx-valor-fech" type="number" step="0.01" min="0" value="${esperado.toFixed(2)}" class="form-control" required></div>
      <div id="cx-dif-preview" style="font-size:13px;margin-bottom:10px"></div>
      <div class="form-group"><label class="form-label" for="cx-obs-fech">Observações</label><input id="cx-obs-fech" class="form-control" placeholder="Opcional"></div>
      <button class="btn btn-danger btn-full" type="submit">Confirmar fechamento</button>
    </form>`;
  document.getElementById('modal-generico').classList.add('open');
  const inp = document.getElementById('cx-valor-fech');
  const updDif = () => {
    const dif = (parseFloat(inp.value || '0') || 0) - esperado;
    const el = document.getElementById('cx-dif-preview');
    el.innerHTML = Math.abs(dif) < 0.01
      ? '<span style="color:var(--success)">✅ Caixa batido (diferença R$ 0,00)</span>'
      : `<span style="color:${dif > 0 ? 'var(--warning)' : 'var(--danger)'}">Diferença: ${dif > 0 ? '+' : ''}${fmt(dif)}</span>`;
  };
  inp.addEventListener('input', updDif);
  updDif();
  document.getElementById('form-fechar-caixa').addEventListener('submit', async ev => {
    ev.preventDefault();
    try {
      const r = await BoxAPI.acaoCaixa({
        empresa_id: usuarioLogado.empresa_id,
        acao: 'fechar',
        id: caixaAtual.id,
        valor_fechamento: parseFloat(inp.value || '0') || 0,
        observacoes: document.getElementById('cx-obs-fech').value.trim(),
      });
      fecharModal('modal-generico');
      await carregarCaixa();
      renderPagina();
      showToast(`Caixa fechado. Diferença: ${fmt(r.resumo?.diferenca_fechamento || 0)}`, 'success');
    } catch (e) { showToast(e.message, 'error'); }
  });
}

function abrirHistoricoCaixa() {
  document.getElementById('modal-generico-content').innerHTML = `
    <div class="modal-header"><span class="modal-title">📋 Histórico de Fechamentos de Caixa</span><button type="button" class="modal-close" data-action="fechar-modal" data-modal="modal-generico">×</button></div>
    <div class="table-wrap">
      <table class="table">
        <thead><tr><th>Abertura</th><th>Fechamento</th><th>Vendas</th><th>Esperado</th><th>Contado</th><th>Diferença</th></tr></thead>
        <tbody>
          ${caixaHistorico.map(c => `<tr>
            <td>${fmtDataHora(c.aberto_em)}<br><small>${esc(c.usuario_abertura_nome || '')}</small></td>
            <td>${fmtDataHora(c.fechado_em)}<br><small>${esc(c.usuario_fechamento_nome || '')}</small></td>
            <td>${fmt(c.total_vendas)}</td>
            <td>${fmt(c.saldo_esperado)}</td>
            <td>${fmt(c.valor_fechamento)}</td>
            <td style="font-weight:700;color:${Math.abs(c.diferenca_fechamento || 0) < 0.01 ? 'var(--success)' : 'var(--danger)'}">${fmt(c.diferenca_fechamento)}</td>
          </tr>`).join('') || '<tr><td colspan="6" style="text-align:center;color:var(--text-3)">Nenhum fechamento anterior.</td></tr>'}
        </tbody>
      </table>
    </div>`;
  document.getElementById('modal-generico').classList.add('open');
}

/* Scanner de código de barras pela câmera do celular */
async function abrirCameraScanner() {
  document.getElementById('modal-generico-content').innerHTML = `
    <div class="modal-header"><span class="modal-title">📷 Leitor de Código de Barras (Câmera)</span><button type="button" class="modal-close" data-action="fechar-modal" data-modal="modal-generico">×</button></div>
    <video id="scanner-video" class="scanner-video" autoplay playsinline muted></video>
    <p id="scanner-status" style="font-size:12.5px;color:var(--text-2);margin-top:10px">Iniciando câmera...</p>`;
  document.getElementById('modal-generico').classList.add('open');

  if (!navigator.mediaDevices?.getUserMedia) {
    document.getElementById('scanner-status').textContent = 'Câmera não disponível neste navegador/dispositivo.';
    return;
  }
  if (!('BarcodeDetector' in window)) {
    document.getElementById('scanner-status').textContent = 'Seu navegador não suporta leitura nativa BarcodeDetector. Use Chrome/Edge no Android ou um leitor USB.';
    return;
  }
  try {
    scannerStream = await navigator.mediaDevices.getUserMedia({ video: { facingMode: 'environment' } });
    const video = document.getElementById('scanner-video');
    video.srcObject = scannerStream;
    scannerAtivo = true;
    const detector = new window.BarcodeDetector({ formats: ['ean_13', 'ean_8', 'code_128', 'code_39', 'qr_code', 'upc_a'] });
    document.getElementById('scanner-status').textContent = 'Aponte a câmera para o código de barras do produto...';

    const loop = async () => {
      if (!scannerAtivo) return;
      try {
        const codes = await detector.detect(video);
        if (codes.length > 0) {
          const code = String(codes[0].rawValue || '').trim();
          pararCameraScanner();
          fecharModal('modal-generico');
          const prod = DB.produtos.find(p => p.ativo !== 0 && p.codigo === code);
          if (prod) {
            adicionarCarrinhoPorId(prod.id);
            showToast(`Código ${code} lido com sucesso!`, 'success');
          } else {
            showToast(`Código lido (${code}), mas não cadastrado no estoque.`, 'warning');
          }
          return;
        }
      } catch (e) {}
      if (scannerAtivo) requestAnimationFrame(loop);
    };
    requestAnimationFrame(loop);
  } catch (err) {
    document.getElementById('scanner-status').textContent = 'Não foi possível acessar a câmera: ' + (err.message || 'permissão negada');
  }
}

function pararCameraScanner() {
  scannerAtivo = false;
  if (scannerStream) {
    scannerStream.getTracks().forEach(t => t.stop());
    scannerStream = null;
  }
}

/* =============================================
   CLIENTES DA LOJA (CRM)
   ============================================= */
function renderClientes() {
  const q = estado.filtroCliente.toLowerCase();
  const lista = DB.clientes.filter(c =>
    !q || (c.nome + ' ' + (c.telefone || '') + ' ' + (c.email || '')).toLowerCase().includes(q)
  );
  const isGestor = usuarioLogado.perfil === 'gestor';

  return `
  <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:16px;flex-wrap:wrap;gap:10px">
    <h2 style="font-size:17px;font-weight:700">Clientes da Loja (${lista.length})</h2>
    <button type="button" class="btn btn-primary btn-sm" data-action="novo-cliente-loja">+ Novo Cliente</button>
  </div>
  <div class="card">
    <input id="busca-clientes-loja" class="form-control" type="search" placeholder="🔍 Buscar cliente por nome, telefone ou e-mail..." value="${esc(estado.filtroCliente)}" style="margin-bottom:14px">
    <div class="table-wrap">
      <table class="table">
        <thead><tr><th>Cliente</th><th>WhatsApp / Contato</th><th>Documento</th><th>Compras</th><th>Total Gasto</th><th>Última Compra</th><th>Ações</th></tr></thead>
        <tbody>
          ${lista.map(c => {
            const tel = somenteDigitos(c.telefone);
            return `<tr>
              <td><strong>${esc(c.nome)}</strong>${c.observacoes ? `<div style="font-size:11px;color:var(--text-3)">${esc(c.observacoes.slice(0, 60))}</div>` : ''}</td>
              <td>${esc(c.telefone || '—')}<div style="font-size:11px;color:var(--text-3)">${esc(c.email || '')}</div></td>
              <td>${esc(c.documento || '—')}</td>
              <td>${Number(c.total_compras || 0)}</td>
              <td style="font-weight:700;color:var(--success)">${fmt(c.total_gasto)}</td>
              <td>${fmtData(c.ultima_compra)}</td>
              <td style="white-space:nowrap">
                ${tel ? `<a class="btn btn-success btn-sm" href="https://wa.me/${esc(tel)}" target="_blank" rel="noopener noreferrer" title="Abrir WhatsApp">💬</a>` : ''}
                <button type="button" class="btn btn-outline btn-sm" data-action="editar-cliente-loja" data-id="${c.id}">✏️</button>
                ${isGestor ? `<button type="button" class="btn btn-danger btn-sm" data-action="remover-cliente-loja" data-id="${c.id}">🗑️</button>` : ''}
              </td>
            </tr>`;
          }).join('') || '<tr><td colspan="7" style="text-align:center;color:var(--text-3)">Nenhum cliente cadastrado.</td></tr>'}
        </tbody>
      </table>
    </div>
  </div>`;
}

function abrirModalClienteLoja(id = 0) {
  const c = id ? DB.clientes.find(x => x.id === Number(id)) : null;
  document.getElementById('modal-generico-content').innerHTML = `
    <div class="modal-header"><span class="modal-title">${c ? '✏️ Editar Cliente' : '➕ Novo Cliente'}</span><button type="button" class="modal-close" data-action="fechar-modal" data-modal="modal-generico">×</button></div>
    <form id="form-cliente-loja">
      <div class="form-group"><label class="form-label" for="cl-nome">Nome completo *</label><input id="cl-nome" class="form-control" value="${esc(c?.nome || '')}" required></div>
      <div class="form-row">
        <div class="form-group"><label class="form-label" for="cl-tel">Telefone / WhatsApp</label><input id="cl-tel" class="form-control" value="${esc(c?.telefone || '')}" placeholder="5511999999999"></div>
        <div class="form-group"><label class="form-label" for="cl-email">E-mail</label><input id="cl-email" type="email" class="form-control" value="${esc(c?.email || '')}"></div>
      </div>
      <div class="form-group"><label class="form-label" for="cl-doc">CPF / CNPJ</label><input id="cl-doc" class="form-control" value="${esc(c?.documento || '')}"></div>
      <div class="form-group"><label class="form-label" for="cl-obs">Observações</label><textarea id="cl-obs" rows="2" class="form-control">${esc(c?.observacoes || '')}</textarea></div>
      <button class="btn btn-primary btn-full" type="submit">💾 Salvar cliente</button>
    </form>`;
  document.getElementById('modal-generico').classList.add('open');
  document.getElementById('form-cliente-loja').addEventListener('submit', async ev => {
    ev.preventDefault();
    try {
      await BoxAPI.salvarCliente({
        empresa_id: usuarioLogado.empresa_id,
        id: c?.id || 0,
        nome: document.getElementById('cl-nome').value.trim(),
        telefone: document.getElementById('cl-tel').value.trim(),
        email: document.getElementById('cl-email').value.trim(),
        documento: document.getElementById('cl-doc').value.trim(),
        observacoes: document.getElementById('cl-obs').value.trim(),
      });
      fecharModal('modal-generico');
      await carregarClientes();
      renderPagina();
      showToast('Cliente salvo com sucesso!', 'success');
    } catch (e) { showToast(e.message, 'error'); }
  });
}

/* =============================================
   ATENDIMENTOS WHATSAPP + SIMULADOR + CANAL
   ============================================= */
function renderWhatsApp() {
  const isGestor = usuarioLogado.perfil === 'gestor';
  const conversas = DB.whatsapp.conversas || [];
  const reservas = DB.whatsapp.reservas || [];
  const canal = DB.whatsapp.canal || {};

  return `
  <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:16px;flex-wrap:wrap;gap:10px">
    <div>
      <h2 style="font-size:17px;font-weight:700">💬 Atendente Virtual & Fila WhatsApp</h2>
      <div style="font-size:12px;color:var(--text-3)">Memória de conversa, reservas temporárias de estoque e transbordo para vendedores.</div>
    </div>
    <button type="button" class="btn btn-outline btn-sm" data-action="atualizar-whatsapp">🔄 Atualizar fila</button>
  </div>

  <div class="grid-2" style="align-items:start">
    <div class="card">
      <div class="card-title">⏳ Reservas de Estoque Ativas (${reservas.length})</div>
      ${reservas.length === 0
        ? '<p style="color:var(--text-3);font-size:13px">Nenhuma reserva ativa no momento.</p>'
        : reservas.map(r => `
          <div class="rel-card" style="margin-bottom:10px">
            <div style="display:flex;justify-content:space-between;gap:8px;align-items:center">
              <div>
                <strong>${r.quantidade}× ${esc(r.produto_nome)}</strong>
                <div style="font-size:11.5px;color:var(--text-3)">Tel: ${esc(r.telefone_cliente || 'Simulador')} · Expira: ${fmtDataHora(r.expira_em)}</div>
              </div>
              <strong style="color:var(--primary)">${fmt(r.preco_venda * r.quantidade)}</strong>
            </div>
            <div style="display:flex;gap:6px;margin-top:8px;flex-wrap:wrap">
              <button type="button" class="btn btn-success btn-sm" data-action="converter-reserva" data-id="${r.id}">💰 Levar p/ PDV</button>
              <button type="button" class="btn btn-danger btn-sm" data-action="cancelar-reserva" data-id="${r.id}">Cancelar</button>
            </div>
          </div>`).join('')}

      <div class="card-title" style="margin-top:18px">📥 Fila de Conversas (${conversas.length})</div>
      <div style="max-height:360px;overflow-y:auto">
        ${conversas.length === 0
          ? '<p style="color:var(--text-3);font-size:13px">Nenhuma conversa registrada ainda. Teste no simulador ao lado!</p>'
          : conversas.map(c => {
            const stBadge = c.status === 'aguardando_humano'
              ? '<span class="badge badge-danger">Aguardando vendedor</span>'
              : c.status === 'em_atendimento'
                ? `<span class="badge badge-warning">Em atendimento (${esc(c.atribuido_nome || 'Equipe')})</span>`
                : c.status === 'bot'
                  ? '<span class="badge badge-info">Bot ativo</span>'
                  : '<span class="badge badge-success">Encerrado</span>';
            const tel = somenteDigitos(c.telefone);
            return `<div class="rel-card" style="margin-bottom:10px">
              <div style="display:flex;justify-content:space-between;gap:8px;align-items:center;flex-wrap:wrap">
                <div><strong>${esc(c.nome_contato || c.telefone)}</strong> <small style="color:var(--text-3)">${esc(c.telefone)}</small></div>
                ${stBadge}
              </div>
              <div style="font-size:12px;color:var(--text-2);margin-top:6px"><strong>Cliente:</strong> ${esc(c.ultima_mensagem || '—')}</div>
              <div style="font-size:12px;color:var(--text-3);margin-top:2px"><strong>Bot:</strong> ${esc((c.ultima_resposta || '—').slice(0, 140))}</div>
              <div style="display:flex;gap:6px;margin-top:8px;flex-wrap:wrap">
                ${c.status !== 'em_atendimento' ? `<button type="button" class="btn btn-primary btn-sm" data-action="wa-status" data-id="${c.id}" data-acao="assumir">Assumir</button>` : ''}
                ${c.status !== 'bot' ? `<button type="button" class="btn btn-outline btn-sm" data-action="wa-status" data-id="${c.id}" data-acao="devolver_bot">Devolver ao bot</button>` : ''}
                ${c.status !== 'encerrado' ? `<button type="button" class="btn btn-outline btn-sm" data-action="wa-status" data-id="${c.id}" data-acao="encerrar">Encerrar</button>` : ''}
                ${tel ? `<a class="btn btn-success btn-sm" href="https://wa.me/${esc(tel)}" target="_blank" rel="noopener noreferrer">Abrir WhatsApp</a>` : ''}
              </div>
            </div>`;
          }).join('')}
      </div>
    </div>

    <div>
      <div class="card" style="margin-bottom:16px">
        <div class="card-title">🤖 Simulador do Atendente Virtual (Teste Ao Vivo)</div>
        <p style="font-size:12px;color:var(--text-3);margin-bottom:10px">Teste busca por nome/marca/erro de digitação, pedido de <strong>foto</strong> e comando <strong>reservar</strong> direto no catálogo real desta empresa.</p>
        <div id="simulador-chat" class="simulador-chat">
          ${estado.simuladorMensagens.length === 0
            ? '<div class="chat-bubble bot">Digite "oi" ou o nome de um produto cadastrado para testar o atendente virtual!</div>'
            : estado.simuladorMensagens.map(m => `<div class="chat-bubble ${m.autor === 'cliente' ? 'cliente' : 'bot'}">${esc(m.texto)}${m.imagens?.length ? `<div style="display:flex;gap:6px;margin-top:6px;flex-wrap:wrap">${m.imagens.slice(0, 3).map(im => `<img src="${esc(im.url)}" alt="Foto produto" style="width:68px;height:68px;object-fit:cover;border-radius:6px">`).join('')}</div>` : ''}</div>`).join('')}
        </div>
        <form id="form-simulador-wa" style="display:flex;gap:8px">
          <input id="sim-wa-msg" class="form-control" placeholder='Ex.: "oi", nome do produto, "foto", "reservar"...' required>
          <button type="submit" class="btn btn-primary">Enviar</button>
        </form>
      </div>

      ${isGestor ? `
      <div class="card">
        <div class="card-title">⚙️ Configuração do Canal WhatsApp desta Empresa</div>
        <form id="form-canal-wa">
          <label style="display:flex;gap:8px;align-items:center;margin-bottom:12px;font-weight:600">
            <input type="checkbox" id="wa-ativo" ${Number(canal.ativo) ? 'checked' : ''}> Canal WhatsApp ativo para esta empresa
          </label>
          <div class="form-row">
            <div class="form-group"><label class="form-label" for="wa-phone-id">Phone Number ID (Meta)</label><input id="wa-phone-id" class="form-control" value="${esc(canal.phone_number_id || '')}"></div>
            <div class="form-group"><label class="form-label" for="wa-waba-id">WABA ID</label><input id="wa-waba-id" class="form-control" value="${esc(canal.waba_id || '')}"></div>
          </div>
          <div class="form-row">
            <div class="form-group"><label class="form-label" for="wa-verify">Verify Token</label><input id="wa-verify" class="form-control" value="${esc(canal.verify_token || '')}"></div>
            <div class="form-group"><label class="form-label" for="wa-ttl">Validade da reserva (min)</label><input id="wa-ttl" type="number" min="5" max="240" class="form-control" value="${Number(canal.reserva_ttl_minutos || 20)}"></div>
          </div>
          <div class="form-row">
            <div class="form-group"><label class="form-label" for="wa-token">Access Token ${Number(canal.tem_access_token) ? '(salvo — deixe vazio p/ manter)' : ''}</label><input id="wa-token" type="password" class="form-control" placeholder="EAAG..."></div>
            <div class="form-group"><label class="form-label" for="wa-secret">App Secret ${Number(canal.tem_app_secret) ? '(salvo — deixe vazio p/ manter)' : ''}</label><input id="wa-secret" type="password" class="form-control" placeholder="Segredo do app Meta"></div>
          </div>
          <div class="form-group"><label class="form-label" for="wa-boas">Mensagem de boas-vindas</label><textarea id="wa-boas" rows="2" class="form-control" placeholder="Olá! Como posso ajudar hoje?">${esc(canal.mensagem_boas_vindas || '')}</textarea></div>
          <div class="form-row">
            <div class="form-group"><label class="form-label" for="wa-horario">Horário de atendimento</label><input id="wa-horario" class="form-control" value="${esc(canal.horario_atendimento || '')}" placeholder="Seg a Sex 08h às 18h"></div>
            <div class="form-group"><label class="form-label" for="wa-transbordo">WhatsApp do vendedor</label><input id="wa-transbordo" class="form-control" value="${esc(canal.numero_transbordo || '')}" placeholder="5511999999999"></div>
          </div>
          <button type="submit" class="btn btn-primary btn-full">💾 Salvar canal WhatsApp</button>
        </form>
      </div>` : ''}
    </div>
  </div>`;
}

/* =============================================
   MODAIS DE PRODUTO, GALERIA, ESTOQUE E CADASTROS
   ============================================= */
function abrirModalMovEstoque(produtoId) {
  if (usuarioLogado.perfil !== 'gestor') return showToast('Acesso restrito a gestores.', 'error');
  const prod = DB.produtos.find(p => p.id === Number(produtoId));
  if (!prod) return;
  document.getElementById('modal-estoque-content').innerHTML = `
    <div class="modal-header">
      <span class="modal-title">📦 Movimentação de Estoque</span>
      <button type="button" class="modal-close" data-action="fechar-modal" data-modal="modal-estoque">×</button>
    </div>
    <p style="color:var(--text-2);margin-bottom:16px;font-size:13px">${esc(prod.nome)} · <strong>${esc(prod.marca || '')}</strong></p>
    <div style="display:flex;gap:16px;background:var(--card-2);border-radius:var(--radius);padding:14px;margin-bottom:18px">
      <div><div style="font-size:11px;color:var(--text-3)">ATUAL</div><div style="font-size:22px;font-weight:700;color:var(--primary)">${prod.estoqueAtual}</div></div>
      <div><div style="font-size:11px;color:var(--text-3)">MÍNIMO</div><div style="font-size:22px;font-weight:700;color:var(--warning)">${prod.estoqueMinimo}</div></div>
      <div><div style="font-size:11px;color:var(--text-3)">UNIDADE</div><div style="font-size:22px;font-weight:700;color:var(--text)">${esc(prod.unidade)}</div></div>
    </div>
    <form id="form-mov-estoque">
      <div class="form-row">
        <div class="form-group">
          <label class="form-label" for="mov-tipo">Tipo</label>
          <select class="form-control" id="mov-tipo">
            <option value="entrada">➕ Entrada</option>
            <option value="saida">➖ Saída</option>
            <option value="ajuste">↕ Ajuste (definir saldo exato)</option>
          </select>
        </div>
        <div class="form-group">
          <label class="form-label" for="mov-qtd">Quantidade</label>
          <input class="form-control" type="number" step="0.001" id="mov-qtd" min="0" value="1" required>
        </div>
      </div>
      <div class="form-group">
        <label class="form-label" for="mov-motivo">Motivo / Observação</label>
        <input class="form-control" id="mov-motivo" placeholder="Ex: Compra de fornecedor, inventário, perda..." required>
      </div>
      <div style="display:flex;gap:10px;margin-top:6px">
        <button type="submit" class="btn btn-primary" style="flex:1">✅ Confirmar</button>
        <button type="button" class="btn btn-outline" style="flex:1" data-action="fechar-modal" data-modal="modal-estoque">Cancelar</button>
      </div>
    </form>`;
  document.getElementById('modal-estoque').classList.add('open');
  document.getElementById('form-mov-estoque').addEventListener('submit', async ev => {
    ev.preventDefault();
    const tipo = document.getElementById('mov-tipo').value;
    const qtd = parseFloat(document.getElementById('mov-qtd').value);
    const motivo = document.getElementById('mov-motivo').value.trim();
    if (!Number.isFinite(qtd) || (tipo === 'ajuste' ? qtd < 0 : qtd <= 0)) {
      return showToast('Informe uma quantidade válida.', 'error');
    }
    try {
      const resp = await BoxAPI.criarMovimentacao({
        empresa_id: usuarioLogado.empresa_id,
        produto_id: prod.id,
        tipo,
        quantidade: qtd,
        motivo,
      });
      fecharModal('modal-estoque');
      await Promise.all([carregarProdutos(), carregarMovimentacoes()]);
      renderPagina();
      showToast(`Estoque atualizado para ${resp.estoque_atual} ${prod.unidade}.`, 'success');
    } catch (e) { showToast(e.message, 'error'); }
  });
}

function abrirModalCadastros() {
  if (usuarioLogado.perfil !== 'gestor') return showToast('Acesso restrito a gestores.', 'error');
  const marcas = [...new Set(DB.produtos.map(p => p.marca).filter(Boolean))].sort();
  const categorias = [...new Set(DB.produtos.map(p => p.categoria).filter(Boolean))].sort();
  const lista = (campo, valores) => valores.length ? valores.map(valor => `
    <div style="display:flex;gap:8px;align-items:center;margin-bottom:8px">
      <input class="form-control" data-campo="${esc(campo)}" data-antigo="${esc(valor)}" value="${esc(valor)}">
      <button type="button" class="btn btn-outline btn-sm" data-action="renomear-classificacao">Salvar</button>
    </div>`).join('') : '<p style="font-size:12px;color:var(--text-3)">Nenhum cadastro usado ainda.</p>';

  document.getElementById('modal-cadastros-content').innerHTML = `
    <div class="modal-header"><span class="modal-title">⚙️ Marcas e Categorias</span><button type="button" class="modal-close" data-action="fechar-modal" data-modal="modal-cadastros">×</button></div>
    <p style="font-size:12.5px;color:var(--text-2);margin-bottom:18px">Renomeie em massa de forma atômica em todos os produtos que usam esse valor.</p>
    <div class="form-group"><label class="form-label">Marcas</label>${lista('marca', marcas)}</div>
    <div class="form-group"><label class="form-label">Categorias</label>${lista('categoria', categorias)}</div>
    <button type="button" class="btn btn-outline btn-full" data-action="fechar-modal" data-modal="modal-cadastros">Fechar</button>`;
  document.getElementById('modal-cadastros').classList.add('open');
}

function abrirModalProduto(produtoId = 0) {
  if (usuarioLogado.perfil !== 'gestor') return showToast('Acesso restrito a gestores.', 'error');
  const prod = produtoId ? DB.produtos.find(p => p.id === Number(produtoId)) : null;
  const marcas = [...new Set(DB.produtos.map(p => p.marca).filter(Boolean))];
  const cats = [...new Set(DB.produtos.map(p => p.categoria).filter(Boolean))];
  const imgs = prod?.imagens || [];

  document.getElementById('modal-produto-content').innerHTML = `
    <div class="modal-header">
      <span class="modal-title">${prod ? '✏️ Editar Produto' : '➕ Novo Produto'}</span>
      <button type="button" class="modal-close" data-action="fechar-modal" data-modal="modal-produto">×</button>
    </div>
    <form id="form-produto">
      <div class="form-row">
        <div class="form-group"><label class="form-label" for="mp-codigo">Código *</label><input class="form-control" id="mp-codigo" value="${esc(prod?.codigo || '')}" required></div>
        <div class="form-group"><label class="form-label" for="mp-nome">Nome *</label><input class="form-control" id="mp-nome" value="${esc(prod?.nome || '')}" required></div>
      </div>
      <div class="form-row">
        <div class="form-group"><label class="form-label" for="mp-marca">Marca</label><input class="form-control" id="mp-marca" list="lista-marcas" value="${esc(prod?.marca || '')}"><datalist id="lista-marcas">${marcas.map(m => `<option value="${esc(m)}">`).join('')}</datalist></div>
        <div class="form-group"><label class="form-label" for="mp-cat">Categoria</label><input class="form-control" id="mp-cat" list="lista-categorias" value="${esc(prod?.categoria || '')}"><datalist id="lista-categorias">${cats.map(c => `<option value="${esc(c)}">`).join('')}</datalist></div>
      </div>
      <div class="form-row-3">
        <div class="form-group"><label class="form-label" for="mp-custo">Custo R$</label><input class="form-control" type="number" step="0.01" min="0" id="mp-custo" value="${prod ? prod.precoCusto : ''}"></div>
        <div class="form-group"><label class="form-label" for="mp-venda">Venda R$</label><input class="form-control" type="number" step="0.01" min="0" id="mp-venda" value="${prod ? prod.precoVenda : ''}"></div>
        <div class="form-group"><label class="form-label" for="mp-un">Unidade</label>
          <select class="form-control" id="mp-un">
            ${['un', 'cx', 'kg', 'lt', 'pc'].map(u => `<option value="${u}" ${(prod?.unidade || 'un') === u ? 'selected' : ''}>${u}</option>`).join('')}
          </select>
        </div>
      </div>
      <div class="form-row">
        <div class="form-group">
          <label class="form-label" for="mp-estq">${prod ? 'Estoque Atual (use Estoque p/ movimentar)' : 'Estoque Inicial'}</label>
          <input class="form-control" type="number" step="0.001" min="0" id="mp-estq" value="${prod ? prod.estoqueAtual : 0}" ${prod ? 'disabled' : ''}>
          ${prod ? '<label style="font-size:11.5px;color:var(--text-2);display:flex;gap:5px;align-items:center;margin-top:4px"><input type="checkbox" id="mp-ajustar-estq"> Permitir ajuste manual aqui (gera registro)</label>' : ''}
        </div>
        <div class="form-group"><label class="form-label" for="mp-min">Estoque Mínimo</label><input class="form-control" type="number" step="0.001" min="0" id="mp-min" value="${prod ? prod.estoqueMinimo : 5}"></div>
      </div>
      <div class="form-row">
        <div class="form-group"><label class="form-label" for="mp-lote">Lote</label><input class="form-control" id="mp-lote" value="${esc(prod?.lote || '')}"></div>
        <div class="form-group"><label class="form-label" for="mp-validade">Data de vencimento</label><input class="form-control" type="date" id="mp-validade" value="${esc(prod?.dataVencimento || '')}"></div>
      </div>
      <div class="form-group"><label class="form-label" for="mp-desc">Descrição</label><input class="form-control" id="mp-desc" value="${esc(prod?.descricao || '')}"></div>
      <div class="form-group">
        <label class="form-label">Galeria de imagens (${imgs.length}/5)</label>
        ${imgs.length ? `<div style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:10px">${imgs.map((img, idx) => `
          <div class="galeria-item ${Number(img.principal) ? 'principal' : ''}">
            <img src="${esc(img.url)}" alt="${esc(prod.nome)}">
            <div style="font-size:10px;color:var(--primary);margin-bottom:4px">${Number(img.principal) ? '★ Principal' : `#${idx + 1}`}</div>
            <div class="galeria-actions">
              ${!Number(img.principal) ? `<button type="button" data-action="img-principal" data-img-id="${img.id}" data-prod-id="${prod.id}" title="Definir como principal">★</button>` : ''}
              ${idx > 0 ? `<button type="button" data-action="img-mover" data-dir="-1" data-idx="${idx}" data-prod-id="${prod.id}" title="Mover à esquerda">◀</button>` : ''}
              ${idx < imgs.length - 1 ? `<button type="button" data-action="img-mover" data-dir="1" data-idx="${idx}" data-prod-id="${prod.id}" title="Mover à direita">▶</button>` : ''}
              <button type="button" data-action="img-excluir" data-img-id="${img.id}" data-prod-id="${prod.id}" title="Excluir" style="color:var(--danger)">×</button>
            </div>
          </div>`).join('')}</div>` : '<div style="font-size:12px;color:var(--text-3);margin-bottom:8px">Nenhuma imagem cadastrada.</div>'}
        <input class="form-control" type="file" id="mp-imagem" accept="image/jpeg,image/png,image/webp,image/gif" multiple>
        <small style="display:block;color:var(--text-3);margin-top:5px">Máximo 5 imagens por produto · JPG, PNG, WEBP ou GIF (até 5 MB cada).</small>
      </div>
      <div class="form-group"><label class="form-label" for="mp-benef">Informações adicionais</label><textarea class="form-control" id="mp-benef" rows="2">${esc(prod?.beneficios || '')}</textarea></div>
      <div class="form-group"><label class="form-label" for="mp-obs">Observações de Uso</label><input class="form-control" id="mp-obs" value="${esc(prod?.observacoes || '')}"></div>
      <div style="display:flex;gap:10px;margin-top:6px">
        <button type="submit" class="btn btn-primary" style="flex:1">💾 Salvar</button>
        <button type="button" class="btn btn-outline" style="flex:1" data-action="fechar-modal" data-modal="modal-produto">Cancelar</button>
      </div>
    </form>`;
  document.getElementById('modal-produto').classList.add('open');
  document.getElementById('mp-ajustar-estq')?.addEventListener('change', ev => {
    document.getElementById('mp-estq').disabled = !ev.target.checked;
  });
  document.getElementById('form-produto').addEventListener('submit', async ev => {
    ev.preventDefault();
    const ajustarEstq = Boolean(document.getElementById('mp-ajustar-estq')?.checked);
    const payload = {
      empresa_id: usuarioLogado.empresa_id,
      id: prod?.id || 0,
      codigo: document.getElementById('mp-codigo').value.trim(),
      nome: document.getElementById('mp-nome').value.trim(),
      marca: document.getElementById('mp-marca').value.trim(),
      categoria: document.getElementById('mp-cat').value.trim(),
      preco_custo: parseFloat(document.getElementById('mp-custo').value || '0') || 0,
      preco_venda: parseFloat(document.getElementById('mp-venda').value || '0') || 0,
      unidade: document.getElementById('mp-un').value,
      estoque_minimo: parseFloat(document.getElementById('mp-min').value || '5') || 0,
      lote: document.getElementById('mp-lote').value.trim(),
      data_vencimento: document.getElementById('mp-validade').value || null,
      descricao: document.getElementById('mp-desc').value.trim(),
      beneficios: document.getElementById('mp-benef').value.trim(),
      observacoes: document.getElementById('mp-obs').value.trim(),
      ativo: 1,
    };
    if (!prod || ajustarEstq) {
      payload.estoque_atual = parseFloat(document.getElementById('mp-estq').value || '0') || 0;
      if (prod && ajustarEstq) payload.ajustar_estoque = true;
    }

    try {
      const salvo = await BoxAPI.salvarProduto(payload);
      const pid = Number(salvo.id || prod?.id || 0);
      const arquivos = Array.from(document.getElementById('mp-imagem')?.files || []).slice(0, Math.max(0, 5 - imgs.length));
      for (let i = 0; i < arquivos.length; i++) {
        try {
          await BoxAPI.enviarImagem(usuarioLogado.empresa_id, pid, arquivos[i], imgs.length === 0 && i === 0, imgs.length + i);
        } catch (errImg) {
          showToast(`Imagem não enviada: ${errImg.message}`, 'warning');
        }
      }
      await Promise.all([carregarProdutos(), carregarMovimentacoes()]);
      fecharModal('modal-produto');
      renderPagina();
      showToast(prod ? 'Produto atualizado!' : 'Produto cadastrado!', 'success');
    } catch (e) { showToast(e.message, 'error'); }
  });
}

/* =============================================
   RELATÓRIOS + ESTORNO
   ============================================= */
function renderRelatorios() {
  if (usuarioLogado.perfil !== 'gestor') {
    return '<div class="card"><p style="color:var(--text-3)">Acesso restrito a gestores.</p></div>';
  }
  const inicioRel = estado.relInicio || '';
  const fimRel = estado.relFim || '';
  const todasFiltradas = DB.vendas.filter(v => {
    const d = String(v.data || '').slice(0, 10);
    return (!inicioRel || d >= inicioRel) && (!fimRel || d <= fimRel);
  });
  const confirmadas = vendasConfirmadas(todasFiltradas);
  let totalFat = 0;
  let totalCusto = 0;
  const porForma = {};
  const porUsuario = {};

  confirmadas.forEach(v => {
    totalFat += v.totalFinal;
    const forma = v.formaPagamento || 'Outro';
    porForma[forma] = (porForma[forma] || 0) + v.totalFinal;
    if (!porUsuario[v.usuario]) porUsuario[v.usuario] = { qtd: 0, total: 0 };
    porUsuario[v.usuario].qtd++;
    porUsuario[v.usuario].total += v.totalFinal;
    (v.itens || []).forEach(i => {
      const prod = DB.produtos.find(p => p.id === i.produtoId || p.codigo === i.codigo);
      totalCusto += (i.custoUnit || prod?.precoCusto || 0) * i.qtd;
    });
  });
  const lucro = totalFat - totalCusto;

  const rentabilidade = DB.produtos
    .filter(p => p.precoCusto > 0)
    .map(p => ({ ...p, margem: (((p.precoVenda - p.precoCusto) / p.precoCusto) * 100).toFixed(1) }))
    .sort((a, b) => Number(b.margem) - Number(a.margem));

  return `
  <div class="card" style="margin-bottom:16px">
    <div class="card-title">Período do relatório</div>
    <div class="form-row">
      <div class="form-group"><label class="form-label" for="rel-de">De</label><input id="rel-de" class="form-control" type="date" value="${esc(inicioRel)}"></div>
      <div class="form-group"><label class="form-label" for="rel-ate">Até</label><input id="rel-ate" class="form-control" type="date" value="${esc(fimRel)}"></div>
    </div>
    <small style="color:var(--text-3)">Indicadores financeiros consideram ${confirmadas.length} venda(s) confirmada(s) (${todasFiltradas.length - confirmadas.length} estornada(s) excluída(s) do faturamento).</small>
  </div>

  <div class="summary-row">
    <div class="summary-item"><div class="s-value">${fmt(totalFat)}</div><div class="s-label">💰 Faturamento Líquido</div></div>
    <div class="summary-item"><div class="s-value">${fmt(totalCusto)}</div><div class="s-label">📦 Custo Histórico</div></div>
    <div class="summary-item"><div class="s-value" style="color:${lucro >= 0 ? 'var(--success)' : 'var(--danger)'}">${fmt(lucro)}</div><div class="s-label">📈 Lucro</div></div>
    <div class="summary-item"><div class="s-value">${confirmadas.length}</div><div class="s-label">🧾 Vendas no período</div></div>
  </div>

  <div class="grid-2">
    <div class="card">
      <div class="card-title">💳 Formas de Pagamento</div>
      ${Object.entries(porForma).sort((a, b) => b[1] - a[1]).map(([k, v]) => `
        <div class="rel-card" style="display:flex;justify-content:space-between;align-items:center">
          <span style="font-weight:500">${esc(k)}</span><strong style="color:var(--primary)">${fmt(v)}</strong>
        </div>`).join('') || '<p style="color:var(--text-3);font-size:13px">Sem dados</p>'}
    </div>
    <div class="card">
      <div class="card-title">👥 Desempenho por Funcionário</div>
      ${Object.entries(porUsuario).sort((a, b) => b[1].total - a[1].total).map(([usr, d]) => `
        <div class="rel-card" style="display:flex;justify-content:space-between;align-items:center">
          <div><div style="font-weight:600;font-size:13px">${esc(usr)}</div><div style="font-size:11.5px;color:var(--text-3)">${d.qtd} venda(s)</div></div>
          <strong style="color:var(--success)">${fmt(d.total)}</strong>
        </div>`).join('') || '<p style="color:var(--text-3);font-size:13px">Sem dados</p>'}
    </div>
  </div>

  <div class="card">
    <div class="card-title">📈 Rentabilidade por Produto (Top 20)</div>
    <div class="table-wrap">
      <table class="table">
        <thead><tr><th>Produto</th><th>Marca</th><th>Custo</th><th>Venda</th><th>Margem</th><th>Estoque</th></tr></thead>
        <tbody>
          ${rentabilidade.slice(0, 20).map(p => `
            <tr>
              <td style="font-weight:500">${esc(p.nome)}</td>
              <td><span class="tag tag-brand">${esc(p.marca || '—')}</span></td>
              <td>${fmt(p.precoCusto)}</td>
              <td>${fmt(p.precoVenda)}</td>
              <td><span class="badge ${parseFloat(p.margem) > 40 ? 'badge-success' : parseFloat(p.margem) > 20 ? 'badge-warning' : 'badge-danger'}">${esc(p.margem)}%</span></td>
              <td>${p.estoqueAtual} ${esc(p.unidade)}</td>
            </tr>`).join('') || '<tr><td colspan="6" style="text-align:center;color:var(--text-3)">Cadastre preço de custo nos produtos para ver margens.</td></tr>'}
        </tbody>
      </table>
    </div>
  </div>

  <div class="card">
    <div class="card-title">🧾 Histórico de Vendas e Estornos</div>
    <div class="table-wrap">
      <table class="table">
        <thead><tr><th>#</th><th>Data</th><th>Vendedor / Cliente</th><th>Itens</th><th>Total</th><th>Pagamento</th><th>Status</th><th>Ações</th></tr></thead>
        <tbody>
          ${todasFiltradas.slice(0, 50).map(v => `
            <tr class="${v.status === 'cancelada' ? 'venda-cancelada' : ''}">
              <td style="font-family:var(--mono);font-size:12px">#${v.id}</td>
              <td style="white-space:nowrap">${fmtDataHora(v.data)}</td>
              <td>${esc(v.usuario)}${v.clienteNome ? `<div style="font-size:11px;color:var(--text-3)">Cliente: ${esc(v.clienteNome)}</div>` : ''}</td>
              <td>${v.itens.length} item(s)</td>
              <td style="font-weight:700;color:${v.status === 'cancelada' ? 'var(--danger)' : 'var(--success)'}">${fmt(v.totalFinal)}</td>
              <td>${esc(v.formaPagamento || '—')}</td>
              <td>${v.status === 'cancelada' ? `<span class="badge badge-danger" title="${esc(v.motivoCancelamento)}">Estornada</span>` : '<span class="badge badge-success">Confirmada</span>'}</td>
              <td style="white-space:nowrap">
                <button type="button" class="btn btn-outline btn-sm" data-action="ver-recibo" data-id="${v.id}">🧾</button>
                ${v.status !== 'cancelada' ? `<button type="button" class="btn btn-danger btn-sm" data-action="estornar-venda" data-id="${v.id}">↩️ Estornar</button>` : ''}
              </td>
            </tr>`).join('') || '<tr><td colspan="8" style="text-align:center;color:var(--text-3)">Sem vendas registradas</td></tr>'}
        </tbody>
      </table>
    </div>
  </div>`;
}

function abrirModalEstorno(vendaId) {
  document.getElementById('modal-generico-content').innerHTML = `
    <div class="modal-header"><span class="modal-title">↩️ Estornar Venda #${vendaId}</span><button type="button" class="modal-close" data-action="fechar-modal" data-modal="modal-generico">×</button></div>
    <p style="font-size:13px;color:var(--text-2);margin-bottom:12px">Os itens serão devolvidos automaticamente ao estoque e a operação ficará registrada na auditoria.</p>
    <form id="form-estorno">
      <div class="form-group"><label class="form-label" for="est-motivo">Motivo do estorno *</label><input id="est-motivo" class="form-control" placeholder="Ex.: devolução do cliente, lançamento duplicado..." required></div>
      <button type="submit" class="btn btn-danger btn-full">Confirmar estorno</button>
    </form>`;
  document.getElementById('modal-generico').classList.add('open');
  document.getElementById('form-estorno').addEventListener('submit', async ev => {
    ev.preventDefault();
    try {
      await BoxAPI.estornarVenda(usuarioLogado.empresa_id, Number(vendaId), document.getElementById('est-motivo').value.trim());
      fecharModal('modal-generico');
      await Promise.all([carregarVendas(), carregarProdutos(), carregarMovimentacoes(), carregarCaixa()]);
      renderPagina();
      showToast(`Venda #${vendaId} estornada e estoque devolvido.`, 'success');
    } catch (e) { showToast(e.message, 'error'); }
  });
}

/* =============================================
   USUÁRIOS
   ============================================= */
function renderUsuarios() {
  if (usuarioLogado.perfil !== 'gestor') {
    return '<div class="card"><p style="color:var(--text-3)">Acesso restrito a gestores.</p></div>';
  }
  const confirmadas = vendasConfirmadas();
  return `
  <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:16px;flex-wrap:wrap;gap:10px">
    <h2 style="font-size:17px;font-weight:700">Gerenciar Usuários</h2>
    <button type="button" class="btn btn-primary btn-sm" data-action="novo-usuario">+ Novo Usuário</button>
  </div>
  <div class="card">
    <div class="table-wrap">
      <table class="table">
        <thead><tr><th>Nome</th><th>Login</th><th>Perfil</th><th>Limite Desc.</th><th>Vendas</th><th>Faturamento</th><th>Status</th><th>Ações</th></tr></thead>
        <tbody>
          ${DB.usuarios.map(u => {
            const vs = confirmadas.filter(v => v.usuarioId === u.id);
            const fat = vs.reduce((s, v) => s + v.totalFinal, 0);
            return `<tr>
              <td style="font-weight:600">${esc(u.nome)}</td>
              <td style="font-family:var(--mono);font-size:12px">${esc(u.login)}</td>
              <td><span class="badge ${u.perfil === 'gestor' ? 'badge-info' : 'badge-success'}">${u.perfil === 'gestor' ? '🔑 Gestor' : '👷 Funcionário'}</span></td>
              <td>${u.limiteDesconto}%</td>
              <td>${vs.length}</td>
              <td style="font-weight:600;color:var(--success)">${fmt(fat)}</td>
              <td><span class="badge ${u.ativo ? 'badge-success' : 'badge-danger'}">${u.ativo ? 'Ativo' : 'Inativo'}</span></td>
              <td style="white-space:nowrap">
                <button type="button" class="btn btn-outline btn-sm" data-action="editar-usuario" data-id="${u.id}">✏️</button>
                ${u.id !== usuarioLogado.id ? `<button type="button" class="btn btn-${u.ativo ? 'danger' : 'success'} btn-sm" data-action="toggle-usuario" data-id="${u.id}">${u.ativo ? 'Desativar' : 'Ativar'}</button>` : ''}
              </td>
            </tr>`;
          }).join('')}
        </tbody>
      </table>
    </div>
  </div>`;
}

function abrirModalUsuario(id = 0) {
  if (usuarioLogado.perfil !== 'gestor') return;
  const u = id ? DB.usuarios.find(x => x.id === Number(id)) : null;
  document.getElementById('modal-usuario-content').innerHTML = `
    <div class="modal-header">
      <span class="modal-title">${u ? '✏️ Editar Usuário' : '➕ Novo Usuário'}</span>
      <button type="button" class="modal-close" data-action="fechar-modal" data-modal="modal-usuario">×</button>
    </div>
    <form id="form-usuario">
      <div class="form-row">
        <div class="form-group"><label class="form-label" for="usr-nome">Nome Completo *</label><input class="form-control" id="usr-nome" value="${esc(u?.nome || '')}" required></div>
        <div class="form-group"><label class="form-label" for="usr-login">Login *</label><input class="form-control" id="usr-login" value="${esc(u?.login || '')}" required></div>
      </div>
      <div class="form-row">
        <div class="form-group">
          <label class="form-label" for="usr-perfil">Perfil</label>
          <select class="form-control" id="usr-perfil">
            <option value="funcionario" ${u?.perfil === 'funcionario' ? 'selected' : ''}>👷 Funcionário</option>
            <option value="gestor" ${u?.perfil === 'gestor' ? 'selected' : ''}>🔑 Gestor</option>
          </select>
        </div>
        <div class="form-group"><label class="form-label" for="usr-desc">Limite de Desconto %</label><input class="form-control" type="number" id="usr-desc" min="0" max="100" value="${u?.limiteDesconto ?? 10}"></div>
      </div>
      <div class="form-group"><label class="form-label" for="usr-senha">${u ? 'Nova senha (opcional)' : 'Senha inicial *'}</label><input class="form-control" type="password" id="usr-senha" ${u ? '' : 'required'} minlength="10" placeholder="10+ caracteres, maiúscula, minúscula e número"></div>
      <div style="display:flex;gap:10px">
        <button type="submit" class="btn btn-primary" style="flex:1">💾 Salvar</button>
        <button type="button" class="btn btn-outline" style="flex:1" data-action="fechar-modal" data-modal="modal-usuario">Cancelar</button>
      </div>
    </form>`;
  document.getElementById('modal-usuario').classList.add('open');
  document.getElementById('form-usuario').addEventListener('submit', async ev => {
    ev.preventDefault();
    try {
      await BoxAPI.salvarUsuario({
        empresa_id: usuarioLogado.empresa_id,
        id: u?.id || 0,
        nome: document.getElementById('usr-nome').value.trim(),
        login: document.getElementById('usr-login').value.trim(),
        perfil: document.getElementById('usr-perfil').value,
        limite_desconto: parseFloat(document.getElementById('usr-desc').value || '0') || 0,
        senha: document.getElementById('usr-senha').value,
      });
      fecharModal('modal-usuario');
      await carregarUsuarios();
      renderPagina();
      showToast(u ? 'Usuário atualizado!' : 'Usuário criado!', 'success');
    } catch (e) { showToast(e.message, 'error'); }
  });
}

/* =============================================
   EXPORTAÇÃO EXCEL MULTI-ABAS
   ============================================= */
function exportExcel() {
  if (typeof XLSX === 'undefined') return showToast('Biblioteca XLSX não carregada.', 'error');
  const wb = XLSX.utils.book_new();
  const confirmadas = vendasConfirmadas();
  const totalVendas = confirmadas.reduce((s, v) => s + v.totalFinal, 0);
  const totalCusto = confirmadas.reduce((s, v) => s + v.itens.reduce((si, i) => si + (i.custoUnit * i.qtd), 0), 0);

  XLSX.utils.book_append_sheet(wb, XLSX.utils.json_to_sheet([
    { Indicador: 'Empresa', Valor: usuarioLogado.empresa_nome },
    { Indicador: 'Exportado em', Valor: new Date().toLocaleString('pt-BR') },
    { Indicador: 'Produtos ativos', Valor: DB.produtos.filter(p => p.ativo !== 0).length },
    { Indicador: 'Vendas confirmadas', Valor: confirmadas.length },
    { Indicador: 'Faturamento líquido', Valor: totalVendas },
    { Indicador: 'Custo histórico', Valor: totalCusto },
    { Indicador: 'Lucro estimado', Valor: totalVendas - totalCusto },
  ]), 'Resumo Financeiro');

  XLSX.utils.book_append_sheet(wb, XLSX.utils.json_to_sheet(DB.produtos.map(p => ({
    Código: p.codigo, Produto: p.nome, Marca: p.marca, Categoria: p.categoria, Lote: p.lote,
    'Data de vencimento': p.dataVencimento, Unidade: p.unidade, 'Preço de custo': p.precoCusto,
    'Preço de venda': p.precoVenda, 'Estoque atual': p.estoqueAtual, 'Estoque mínimo': p.estoqueMinimo,
  }))), 'Catálogo e Estoque');

  XLSX.utils.book_append_sheet(wb, XLSX.utils.json_to_sheet(DB.vendas.flatMap(v => v.itens.map(i => ({
    'Venda ID': v.id, Status: v.status, Data: fmtDataHora(v.data), Vendedor: v.usuario, Cliente: v.clienteNome,
    Código: i.codigo, Produto: i.nome, Quantidade: i.qtd, 'Preço unitário': i.precoUnit,
    'Custo histórico': i.custoUnit, Total: i.total, 'Total venda': v.totalFinal, Pagamento: v.formaPagamento,
  })))), 'Vendas');

  XLSX.utils.book_append_sheet(wb, XLSX.utils.json_to_sheet(DB.clientes.map(c => ({
    Nome: c.nome, Telefone: c.telefone, Email: c.email, Documento: c.documento,
    Compras: c.total_compras, 'Total gasto': c.total_gasto,
  }))), 'Clientes');

  XLSX.writeFile(wb, `StandardBox-${usuarioLogado.empresa_slug || 'export'}-${hoje()}.xlsx`);
  showToast('Planilha Excel exportada!', 'success');
}

/* =============================================
   DELEGAÇÃO GLOBAL DE EVENTOS (100% SEM XSS)
   ============================================= */
document.addEventListener('click', async ev => {
  const target = ev.target.closest('[data-action]');
  if (!target) return;
  const action = target.dataset.action;

  if (action === 'navegar') {
    navegar(target.dataset.tela);
  } else if (action === 'fechar-modal') {
    fecharModal(target.dataset.modal);
  } else if (action === 'filtrar-marca') {
    estado.filtroMarca = target.dataset.valor;
    renderPagina();
  } else if (action === 'filtrar-categoria') {
    estado.filtroCategoria = target.dataset.valor;
    renderPagina();
  } else if (action === 'pagina-estoque') {
    estado.paginaProduto = Number(target.dataset.page);
    renderPagina();
  } else if (action === 'add-carrinho') {
    ev.stopPropagation();
    adicionarCarrinhoPorId(target.dataset.id);
  } else if (action === 'remover-item-caixa') {
    estado.carrinho.splice(Number(target.dataset.index), 1);
    renderPagina();
  } else if (action === 'limpar-carrinho') {
    estado.carrinho = [];
    estado.reservaAtivaId = null;
    estado.conversaAtivaId = null;
    renderPagina();
  } else if (action === 'limpar-reserva-pdv') {
    estado.reservaAtivaId = null;
    estado.conversaAtivaId = null;
    renderPagina();
  } else if (action === 'finalizar-venda') {
    await finalizarVenda();
  } else if (action === 'ver-recibo') {
    abrirReciboVenda(target.dataset.id);
  } else if (action === 'imprimir-recibo') {
    window.print();
  } else if (action === 'estornar-venda') {
    abrirModalEstorno(target.dataset.id);
  } else if (action === 'abrir-caixa-modal') {
    abrirModalAbrirCaixa();
  } else if (action === 'caixa-mov-modal') {
    abrirModalMovCaixa(target.dataset.tipo);
  } else if (action === 'fechar-caixa-modal') {
    abrirModalFecharCaixa();
  } else if (action === 'ver-historico-caixa') {
    abrirHistoricoCaixa();
  } else if (action === 'abrir-camera-scanner') {
    abrirCameraScanner();
  } else if (action === 'novo-produto') {
    abrirModalProduto(0);
  } else if (action === 'editar-produto') {
    abrirModalProduto(target.dataset.id);
  } else if (action === 'mov-estoque') {
    abrirModalMovEstoque(target.dataset.id);
  } else if (action === 'remover-produto') {
    const prod = DB.produtos.find(p => p.id === Number(target.dataset.id));
    if (!prod || !confirm(`Desativar "${prod.nome}"?`)) return;
    try {
      await BoxAPI.removerProduto(prod.id, usuarioLogado.empresa_id);
      await carregarProdutos();
      renderPagina();
      showToast('Produto desativado.', 'success');
    } catch (e) { showToast(e.message, 'error'); }
  } else if (action === 'abrir-cadastros') {
    abrirModalCadastros();
  } else if (action === 'renomear-classificacao') {
    const inp = target.previousElementSibling;
    const campo = inp.dataset.campo;
    const antigo = inp.dataset.antigo;
    const novo = inp.value.trim();
    if (!novo || novo === antigo) return showToast('Informe um novo nome diferente.', 'warning');
    try {
      const r = await BoxAPI.renomearClassificacao(usuarioLogado.empresa_id, campo, antigo, novo);
      await carregarProdutos();
      abrirModalCadastros();
      renderPagina();
      showToast(`Atualizado em ${r.afetados} produto(s).`, 'success');
    } catch (e) { showToast(e.message, 'error'); }
  } else if (action === 'abrir-primeiro-acesso') {
    abrirSolicitacaoAcesso(ev);
  } else if (action === 'fechar-primeiro-acesso') {
    fecharSolicitacaoAcesso();
  } else if (action === 'nova-solicitacao-acesso') {
    prepararFormSolicitacao();
    document.getElementById('sol-nome')?.focus();
  } else if (action === 'sair-suporte') {
    await sairModoSuporte();
  } else if (action === 'fechar-aviso-empresa') {
    const av = document.getElementById('aviso-empresa-banner');
    if (av) av.style.display = 'none';
  } else if (action === 'acionar-importacao') {
    document.getElementById('arquivo-importacao')?.click();
  } else if (action === 'img-principal') {
    try {
      await BoxAPI.definirImagemPrincipal(usuarioLogado.empresa_id, Number(target.dataset.imgId));
      await carregarProdutos();
      abrirModalProduto(Number(target.dataset.prodId));
      renderPagina();
      showToast('Imagem principal atualizada.', 'success');
    } catch (e) { showToast(e.message, 'error'); }
  } else if (action === 'img-mover') {
    const prod = DB.produtos.find(p => p.id === Number(target.dataset.prodId));
    if (!prod) return;
    const idx = Number(target.dataset.idx);
    const dir = Number(target.dataset.dir);
    const ids = prod.imagens.map(i => i.id);
    const alvoIdx = idx + dir;
    if (alvoIdx < 0 || alvoIdx >= ids.length) return;
    [ids[idx], ids[alvoIdx]] = [ids[alvoIdx], ids[idx]];
    try {
      await BoxAPI.reordenarImagens(usuarioLogado.empresa_id, prod.id, ids);
      await carregarProdutos();
      abrirModalProduto(prod.id);
      renderPagina();
      showToast('Ordem das imagens atualizada.', 'success');
    } catch (e) { showToast(e.message, 'error'); }
  } else if (action === 'img-excluir') {
    if (!confirm('Excluir esta imagem?')) return;
    try {
      await BoxAPI.excluirImagem(Number(target.dataset.imgId), usuarioLogado.empresa_id);
      await carregarProdutos();
      abrirModalProduto(Number(target.dataset.prodId));
      renderPagina();
      showToast('Imagem excluída.', 'success');
    } catch (e) { showToast(e.message, 'error'); }
  } else if (action === 'novo-usuario') {
    abrirModalUsuario(0);
  } else if (action === 'editar-usuario') {
    abrirModalUsuario(target.dataset.id);
  } else if (action === 'toggle-usuario') {
    try {
      await BoxAPI.alternarUsuario(usuarioLogado.empresa_id, Number(target.dataset.id));
      await carregarUsuarios();
      renderPagina();
      showToast('Status do usuário atualizado.', 'success');
    } catch (e) { showToast(e.message, 'error'); }
  } else if (action === 'novo-cliente-loja') {
    abrirModalClienteLoja(0);
  } else if (action === 'editar-cliente-loja') {
    abrirModalClienteLoja(target.dataset.id);
  } else if (action === 'remover-cliente-loja') {
    if (!confirm('Remover este cliente da lista ativa?')) return;
    try {
      await BoxAPI.removerCliente(Number(target.dataset.id), usuarioLogado.empresa_id);
      await carregarClientes();
      renderPagina();
      showToast('Cliente removido.', 'success');
    } catch (e) { showToast(e.message, 'error'); }
  } else if (action === 'atualizar-whatsapp') {
    await carregarWhatsApp();
    construirNav();
    renderPagina();
    showToast('Fila WhatsApp atualizada.', 'success');
  } else if (action === 'wa-status') {
    try {
      await BoxAPI.acaoWhatsApp({ empresa_id: usuarioLogado.empresa_id, acao: target.dataset.acao, id: Number(target.dataset.id) });
      await carregarWhatsApp();
      construirNav();
      renderPagina();
      showToast('Atendimento atualizado.', 'success');
    } catch (e) { showToast(e.message, 'error'); }
  } else if (action === 'cancelar-reserva') {
    try {
      await BoxAPI.acaoWhatsApp({ empresa_id: usuarioLogado.empresa_id, acao: 'cancelar_reserva', id: Number(target.dataset.id) });
      await carregarWhatsApp();
      renderPagina();
      showToast('Reserva cancelada.', 'success');
    } catch (e) { showToast(e.message, 'error'); }
  } else if (action === 'converter-reserva') {
    const res = (DB.whatsapp.reservas || []).find(r => r.id === Number(target.dataset.id));
    if (!res) return;
    estado.carrinho = [];
    estado.reservaAtivaId = res.id;
    estado.conversaAtivaId = res.conversa_id || null;
    adicionarCarrinhoPorId(res.produto_id, res.quantidade);
    navegar('caixa');
    showToast('Reserva carregada no PDV! Conclua a venda para dar baixa.', 'success');
  }
});

document.addEventListener('input', ev => {
  const id = ev.target.id;
  if (id === 'busca-catalogo') {
    estado.busca = ev.target.value;
    renderPagina();
    const el = document.getElementById('busca-catalogo');
    el?.focus();
    el?.setSelectionRange(el.value.length, el.value.length);
  } else if (id === 'filtro-estoque-busca') {
    estado.filtroProduto = ev.target.value;
    estado.paginaProduto = 1;
    renderPagina();
    const el = document.getElementById('filtro-estoque-busca');
    el?.focus();
    el?.setSelectionRange(el.value.length, el.value.length);
  } else if (id === 'busca-clientes-loja') {
    estado.filtroCliente = ev.target.value;
    renderPagina();
    const el = document.getElementById('busca-clientes-loja');
    el?.focus();
    el?.setSelectionRange(el.value.length, el.value.length);
  } else if (id === 'busca-caixa') {
    renderListaCaixa(ev.target.value);
  } else if (id === 'desc-caixa') {
    atualizarDesconto();
  }
});

document.addEventListener('change', async ev => {
  const id = ev.target.id;
  if (id === 'filtro-estoque-cat') {
    estado.filtroCategoriaProd = ev.target.value;
    estado.paginaProduto = 1;
    renderPagina();
  } else if (id === 'filtro-estoque-marca') {
    estado.filtroMarcaProd = ev.target.value;
    estado.paginaProduto = 1;
    renderPagina();
  } else if (id === 'cliente-caixa') {
    estado.clienteSelecionadoId = ev.target.value;
  } else if (id === 'rel-de') {
    estado.relInicio = ev.target.value;
    renderPagina();
  } else if (id === 'rel-ate') {
    estado.relFim = ev.target.value;
    renderPagina();
  } else if (id === 'chk-exigir-caixa') {
    try {
      await BoxAPI.acaoCaixa({ empresa_id: usuarioLogado.empresa_id, acao: 'configurar', exigir_caixa_aberto: ev.target.checked ? 1 : 0 });
      usuarioLogado.exigir_caixa_aberto = ev.target.checked ? 1 : 0;
      showToast('Política de caixa atualizada.', 'success');
    } catch (e) { showToast(e.message, 'error'); }
  } else if (id === 'arquivo-importacao') {
    const arquivo = ev.target.files?.[0];
    if (!arquivo) return;
    if (typeof XLSX === 'undefined') return showToast('Biblioteca XLSX não carregada.', 'error');
    try {
      const wb = XLSX.read(await arquivo.arrayBuffer(), { type: 'array' });
      const linhas = XLSX.utils.sheet_to_json(wb.Sheets[wb.SheetNames[0]], { defval: '' });
      const d = await BoxAPI.importarCatalogo(usuarioLogado.empresa_id, linhas);
      await carregarProdutos();
      renderPagina();
      showToast(`${d.processados} produto(s) importado(s). ${d.erros?.length || 0} erro(s).`, d.erros?.length ? 'warning' : 'success');
    } catch (e) { showToast(e.message, 'error'); }
    finally { ev.target.value = ''; }
  }
});

document.addEventListener('keydown', ev => {
  if (ev.target.id === 'leitor-codigo' && ev.key === 'Enter') {
    ev.preventDefault();
    const codigo = ev.target.value.trim();
    if (!codigo) return;
    const prod = DB.produtos.find(p => p.ativo !== 0 && p.codigo === codigo);
    if (!prod) {
      showToast(`Código não encontrado: ${codigo}`, 'error');
      ev.target.select();
      return;
    }
    adicionarCarrinhoPorId(prod.id);
    ev.target.value = '';
    ev.target.focus();
  }
  if (ev.key === 'Escape') {
    fecharTodosModais();
    fecharSolicitacaoAcesso();
    fecharSidebar();
  }
});

document.addEventListener('submit', async ev => {
  if (ev.target.id === 'form-simulador-wa') {
    ev.preventDefault();
    const inp = document.getElementById('sim-wa-msg');
    const msg = inp.value.trim();
    if (!msg) return;
    estado.simuladorMensagens.push({ autor: 'cliente', texto: msg });
    inp.value = '';
    renderPagina();
    try {
      const r = await BoxAPI.acaoWhatsApp({ empresa_id: usuarioLogado.empresa_id, acao: 'simular', mensagem: msg });
      const imgs = r.enviar_imagens && r.produtos?.[0]?.imagens ? r.produtos[0].imagens : [];
      estado.simuladorMensagens.push({ autor: 'bot', texto: r.resposta || 'Sem resposta.', imagens: imgs });
      await carregarWhatsApp();
      construirNav();
      renderPagina();
      const chat = document.getElementById('simulador-chat');
      if (chat) chat.scrollTop = chat.scrollHeight;
    } catch (e) { showToast(e.message, 'error'); }
  } else if (ev.target.id === 'form-canal-wa') {
    ev.preventDefault();
    try {
      await BoxAPI.acaoWhatsApp({
        empresa_id: usuarioLogado.empresa_id,
        acao: 'configurar_canal',
        ativo: document.getElementById('wa-ativo').checked ? 1 : 0,
        phone_number_id: document.getElementById('wa-phone-id').value.trim(),
        waba_id: document.getElementById('wa-waba-id').value.trim(),
        verify_token: document.getElementById('wa-verify').value.trim(),
        reserva_ttl_minutos: Number(document.getElementById('wa-ttl').value || 20),
        access_token: document.getElementById('wa-token').value.trim(),
        app_secret: document.getElementById('wa-secret').value.trim(),
        mensagem_boas_vindas: document.getElementById('wa-boas').value.trim(),
        horario_atendimento: document.getElementById('wa-horario').value.trim(),
        numero_transbordo: document.getElementById('wa-transbordo').value.trim(),
      });
      await carregarWhatsApp();
      renderPagina();
      showToast('Canal WhatsApp salvo com sucesso!', 'success');
    } catch (e) { showToast(e.message, 'error'); }
  }
});

/* =============================================
   INICIALIZAÇÃO
   ============================================= */
async function init() {
  BoxAPI.setOnSessaoExpirada(tratarSessaoExpirada);

  const params = new URLSearchParams(window.location.search);
  const slugUrl = (params.get('empresa') || '').trim();

  // 1º Verifica sessão ativa de empresa (inclusive Modo Suporte iniciado pelo painel)
  try {
    const data = await BoxAPI.sessao();
    if (data && data.usuario) {
      usuarioLogado = montarUsuario(data.usuario);
      await carregarTudo();
      entrarNoApp();
      return;
    }
  } catch (e) {}

  // 2º Se não há sessão de empresa nem link dedicado (?empresa=), redireciona operador logado ao painel
  if (!slugUrl) {
    try {
      await BoxAPI.sessaoPlataforma();
      window.location.href = '/painel.html';
      return;
    } catch (e) {}
  }

  // 3º Suporta link dedicado de empresa (?empresa=slug) sem expor a lista pública de clientes
  if (slugUrl) {
    document.getElementById('login-empresa').value = slugUrl;
    try {
      const res = await BoxAPI.resolverEmpresa(slugUrl);
      if (res.empresa) {
        const banner = document.getElementById('empresa-url-banner');
        banner.style.display = 'flex';
        banner.innerHTML = `<span>🏢 Entrando em <strong>${esc(res.empresa.nome)}</strong></span><code>${esc(res.empresa.slug)}</code>`;
        document.getElementById('login-empresa').value = res.empresa.slug;
      }
    } catch (e) {}
  }

  document.getElementById('tela-login').style.display = 'flex';
}

document.addEventListener('DOMContentLoaded', () => {
  document.getElementById('modo-empresa').addEventListener('click', () => alternarModoLogin('empresa'));
  document.getElementById('modo-plataforma').addEventListener('click', () => alternarModoLogin('plataforma'));
  document.getElementById('form-login').addEventListener('submit', fazerLogin);
  document.getElementById('form-primeiro-acesso').addEventListener('submit', enviarSolicitacaoAcesso);
  document.getElementById('sol-telefone')?.addEventListener('input', ev => {
    ev.target.value = formatarTelefoneBR(ev.target.value);
  });
  document.getElementById('btn-logout').addEventListener('click', logout);
  document.getElementById('hamburger').addEventListener('click', toggleSidebar);
  document.getElementById('sidebar-overlay').addEventListener('click', fecharSidebar);
  document.getElementById('btn-export-excel').addEventListener('click', exportExcel);

  ['modal-produto', 'modal-estoque', 'modal-usuario', 'modal-cadastros', 'modal-generico'].forEach(id => {
    document.getElementById(id).addEventListener('click', ev => {
      if (ev.target.id === id) fecharModal(id);
    });
  });
  document.getElementById('modal-primeiro-acesso').addEventListener('click', ev => {
    if (ev.target.id === 'modal-primeiro-acesso') fecharSolicitacaoAcesso();
  });

  if ('serviceWorker' in navigator) {
    window.addEventListener('load', () => navigator.serviceWorker.register('/sw.js').catch(() => {}));
  }
  init();
});
