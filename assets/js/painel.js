'use strict';

const PLANO_PRESETS = {
  essencial:     { valor: 149.90, usuarios: 3,  produtos: 500,  whatsapp: 0, importacao: 1 },
  profissional:  { valor: 249.90, usuarios: 10, produtos: 3000, whatsapp: 1, importacao: 1 },
  premium:       { valor: 399.90, usuarios: 0,  produtos: 0,    whatsapp: 1, importacao: 1 },
  personalizado: null,
};

let dados = {
  clientes: [],
  metricas: {},
  solicitacoes: [],
  faturas: [],
  operadores: [],
  euOperadorId: 0,
  eventos: [],
  usuariosEmpresa: [],
  operador: null,
  csrfToken: '',
  abaAtual: 'clientes',
  detalhe: null,
  abaDetalhe: 'visao',
};

const $ = id => document.getElementById(id);

function esc(v) {
  return String(v ?? '').replace(/[&<>"']/g, c => ({
    '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;',
  }[c]));
}

function moeda(v) {
  return Number(v || 0).toLocaleString('pt-BR', { style: 'currency', currency: 'BRL' });
}

function dataBR(v) {
  if (!v) return '—';
  const iso = String(v).slice(0, 10);
  const dt = new Date(`${iso}T12:00:00`);
  return Number.isNaN(dt.getTime()) ? esc(v) : dt.toLocaleDateString('pt-BR');
}

function dataHoraBR(v) {
  if (!v) return '—';
  const norm = String(v).replace(' ', 'T');
  const dt = new Date(norm);
  return Number.isNaN(dt.getTime()) ? esc(v) : dt.toLocaleString('pt-BR', { dateStyle: 'short', timeStyle: 'short' });
}

function waUrl(telefone, texto = '') {
  let dig = String(telefone || '').replace(/\D+/g, '');
  if (!dig) return '';
  if (dig.length === 10 || dig.length === 11) dig = '55' + dig;
  const q = texto ? `?text=${encodeURIComponent(texto)}` : '';
  return `https://wa.me/${dig}${q}`;
}

function gerarSenhaForte() {
  const upper = 'ABCDEFGHJKLMNPQRSTUVWXYZ';
  const lower = 'abcdefghijkmnopqrstuvwxyz';
  const nums = '23456789';
  const syms = '!@#$%&*';
  const all = upper + lower + nums + syms;
  const rnd = str => str[Math.floor(Math.random() * str.length)];
  const chars = [rnd(upper), rnd(upper), rnd(lower), rnd(lower), rnd(nums), rnd(nums), rnd(syms)];
  while (chars.length < 13) chars.push(rnd(all));
  for (let i = chars.length - 1; i > 0; i--) {
    const j = Math.floor(Math.random() * (i + 1));
    [chars[i], chars[j]] = [chars[j], chars[i]];
  }
  return chars.join('');
}

let toastTimer = null;
function aviso(msg) {
  const el = $('toast');
  if (!el) return;
  el.textContent = msg;
  el.classList.add('show');
  clearTimeout(toastTimer);
  toastTimer = setTimeout(() => el.classList.remove('show'), 4000);
}

async function copiarTexto(texto, rotulo = 'Copiado') {
  try {
    if (navigator.clipboard?.writeText) {
      await navigator.clipboard.writeText(texto);
      aviso(`${rotulo}: ${texto}`);
      return;
    }
  } catch (e) {}
  aviso(texto);
}

async function api(url, opt = {}) {
  const headers = { ...(opt.headers || {}) };
  const method = (opt.method || 'GET').toUpperCase();
  if (method !== 'GET' && method !== 'HEAD' && dados.csrfToken) {
    headers['X-CSRF-Token'] = dados.csrfToken;
  }
  const r = await fetch(url, { credentials: 'include', ...opt, headers });
  const d = await r.json().catch(() => ({}));
  if (d && d.csrf_token) dados.csrfToken = d.csrf_token;
  if (!r.ok || d.ok === false) {
    throw new Error(d.mensagem || 'Falha na comunicação com o servidor.');
  }
  return d;
}

function apiPost(url, payload) {
  return api(url, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify(payload),
  });
}

/* =============================================
   AUTENTICAÇÃO E CARREGAMENTO GERAL
   ============================================= */
async function entrar(e) {
  e.preventDefault();
  $('login-msg').innerHTML = '';
  try {
    const d = await apiPost('/api/plataforma/login.php', {
      login: $('login-user').value.trim(),
      senha: $('login-pass').value,
    });
    dados.operador = d.operador;
    mostrarApp();
    await carregar();
  } catch (x) {
    $('login-msg').innerHTML = `<div class="alert">${esc(x.message)}</div>`;
  }
}

async function iniciar() {
  try {
    const d = await api('/api/plataforma/sessao.php');
    dados.operador = d.operador;
    mostrarApp();
    await carregar();
  } catch (e) {
    $('login').classList.remove('hidden');
    $('app').classList.add('hidden');
  }
}

function mostrarApp() {
  $('login').classList.add('hidden');
  $('app').classList.remove('hidden');
  $('operator').textContent = `Operador: ${dados.operador.nome} (${dados.operador.login})`;
}

async function carregar() {
  const d = await api('/api/plataforma/dashboard.php');
  dados.clientes = d.clientes || [];
  dados.metricas = d.metricas || {};
  $('clientes-count').textContent = String(dados.clientes.length);
  renderMetricas();
  renderTabela();
  preencherEmpresasSelects();
  await Promise.all([carregarSolicitacoes(), carregarFaturas()]);
  if (dados.abaAtual === 'usuarios' && $('u-empresa').value) await carregarUsuariosEmpresa();
  if (dados.abaAtual === 'equipe') await carregarOperadores();
  if (dados.abaAtual === 'auditoria') await carregarAuditoria();
  if (dados.detalhe?.cliente?.id && !$('drawer-cliente').classList.contains('hidden')) {
    await recarregarDetalheAtual();
  }
}

function renderMetricas() {
  const m = dados.metricas;
  const cartoes = [
    { label: 'Clientes cadastrados', val: m.clientes_total ?? 0, sub: `${m.clientes_inativos ?? 0} suspenso(s)`, cls: 'clickable', act: 'filtrar-kpi', filtro: 'todos' },
    { label: 'Clientes ativos', val: m.clientes_ativos ?? 0, sub: 'Operando normalmente', cls: 'clickable ok-card', act: 'filtrar-kpi', filtro: 'ativos' },
    { label: 'Inadimplentes', val: m.clientes_inadimplentes ?? 0, sub: `Em aberto: ${moeda(m.a_receber_aberto)}`, cls: `clickable ${(m.clientes_inadimplentes || 0) > 0 ? 'danger-card' : ''}`, act: 'filtrar-kpi', filtro: 'inadimplentes' },
    { label: 'Contratos (30d)', val: m.contratos_vencendo ?? 0, sub: 'Vencem em até 30 dias', cls: `clickable ${(m.contratos_vencendo || 0) > 0 ? 'warn-card' : ''}`, act: 'filtrar-kpi', filtro: 'vencendo' },
    { label: 'Solicitações pendentes', val: m.solicitacoes_pendentes ?? 0, sub: 'Novas empresas aguardando', cls: `clickable ${(m.solicitacoes_pendentes || 0) > 0 ? 'warn-card' : ''}`, act: 'ir-solicitacoes', filtro: '' },
    { label: 'MRR contratado', val: moeda(m.mrr), sub: 'Receita mensal recorrente', cls: '' },
    { label: 'Recebido no mês', val: moeda(m.recebido_mes), sub: 'Faturas pagas no mês atual', cls: 'ok-card' },
    { label: 'GMV clientes · 30d', val: moeda(m.vendas_30d), sub: 'Volume vendido nas lojas', cls: '' },
  ];
  $('metrics').innerHTML = cartoes.map(c => {
    const attrs = c.act ? `data-action="${c.act}" data-filtro="${esc(c.filtro || '')}"` : '';
    return `<div class="metric ${c.cls}" ${attrs}>
      <span>${esc(c.label)}</span>
      <b>${esc(c.val)}</b>
      <small>${esc(c.sub)}</small>
    </div>`;
  }).join('');
}

/* =============================================
   ABA 1: TABELA DE CLIENTES + FILTROS + CSV
   ============================================= */
function clientesFiltrados() {
  const q = ($('filtro').value || '').trim().toLowerCase();
  const st = $('filtro-status').value;
  const pl = $('filtro-plano').value;
  return dados.clientes.filter(c => {
    if (q) {
      const alvo = [c.nome, c.slug, c.email_contato, c.telefone_contato, c.documento, c.responsavel_nome]
        .map(x => String(x || '').toLowerCase()).join(' ');
      if (!alvo.includes(q)) return false;
    }
    if (pl !== 'todos' && String(c.plano || '') !== pl) return false;
    if (st === 'ativos' && !c.ativo) return false;
    if (st === 'suspensos' && c.ativo) return false;
    if (st === 'inadimplentes' && !(c.faturas_atrasadas > 0)) return false;
    if (st === 'vencendo' && !['vencido', 'vence_em_breve'].includes(c.contrato_status)) return false;
    return true;
  });
}

function badgeContrato(cs, venc) {
  if (cs === 'vencido') return `<span class="badge off">Vencido (${dataBR(venc)})</span>`;
  if (cs === 'vence_em_breve') return `<span class="badge soon">Vence ${dataBR(venc)}</span>`;
  if (cs === 'vigente') return `<span class="badge ok">Até ${dataBR(venc)}</span>`;
  return '<span class="badge soon">Sem vigência</span>';
}

function renderTabela() {
  const lista = clientesFiltrados();
  $('clientes').innerHTML = lista.map(c => {
    const atraso = c.faturas_atrasadas > 0
      ? `<br><span class="badge off" style="margin-top:3px">${c.faturas_atrasadas} fatura(s) atrasada(s)</span>`
      : '';
    const limU = c.limite_usuarios > 0 ? `${c.usuarios_ativos}/${c.limite_usuarios}` : `${c.usuarios_ativos}/∞`;
    const limP = c.limite_produtos > 0 ? `${c.produtos_total}/${c.limite_produtos}` : `${c.produtos_total}/∞`;
    const mods = [
      c.recurso_whatsapp ? '<span class="badge info" title="Módulo WhatsApp liberado">💬 WA</span>' : '',
      c.recurso_importacao ? '<span class="badge info" title="Importação Excel liberada">⬆️ XLS</span>' : '',
      c.aviso_cliente ? '<span class="badge soon" title="Comunicado ativo no BOX">📢 Aviso</span>' : '',
      c.notas_total > 0 ? `<span class="badge outline" style="border:1px solid var(--border)" title="Notas internas">📝 ${c.notas_total}</span>` : '',
    ].filter(Boolean).join(' ');
    const contato = c.responsavel_nome || c.email_contato || c.telefone_contato || 'Sem contato';

    return `<tr>
      <td>
        <button type="button" class="client-link" data-action="controlar-cliente" data-id="${Number(c.id)}">${esc(c.nome)}</button><br>
        <code class="slug-pill">${esc(c.slug || '')}</code>
        <small style="color:var(--muted)"> · ${esc(contato)}</small>
      </td>
      <td>
        ${c.ativo ? '<span class="badge ok">Ativo</span>' : `<span class="badge off" title="${esc(c.motivo_suspensao || '')}">Suspenso</span>`}
        <div style="margin-top:4px">${badgeContrato(c.contrato_status, c.contrato_vencimento)}</div>
        ${atraso}
      </td>
      <td>
        <strong style="text-transform:capitalize">${esc(c.plano || '—')}</strong>
        <div style="margin-top:4px;display:flex;gap:4px;flex-wrap:wrap">${mods || '<small style="color:var(--muted)">Padrão</small>'}</div>
      </td>
      <td>
        <strong>${moeda(c.valor_mensal)}</strong><br>
        <small style="color:var(--muted)">Venc. dia ${Number(c.dia_vencimento || 10)}</small>
      </td>
      <td>
        <span>👥 ${esc(limU)} usuários</span><br>
        <small style="color:var(--muted)">📦 ${esc(limP)} produtos</small>
      </td>
      <td>
        <strong>${moeda(c.vendas_30d)}</strong><br>
        <small style="color:var(--muted)">${Number(c.vendas_30d_qtd || 0)} venda(s)</small>
      </td>
      <td>${dataBR(c.ultimo_acesso)}</td>
      <td>
        <div class="actions">
          <button type="button" class="btn btn-sm primary" data-action="controlar-cliente" data-id="${Number(c.id)}">🎛️ Controlar</button>
          ${c.ativo ? `<button type="button" class="btn btn-sm indigo" data-action="acessar-suporte" data-id="${Number(c.id)}" title="Entrar no BOX do cliente em Modo Suporte">🛠️ BOX</button>` : ''}
          <button type="button" class="btn btn-sm outline" data-action="copiar-link" data-slug="${esc(c.slug || '')}" title="Copiar link de login">🔗</button>
          <button type="button" class="btn btn-sm outline" data-action="editar-cliente" data-id="${Number(c.id)}" title="Editar cadastro">✏️</button>
          ${c.ativo
            ? `<button type="button" class="btn btn-sm danger" data-action="abrir-suspender" data-id="${Number(c.id)}">Suspender</button>`
            : `<button type="button" class="btn btn-sm success" data-action="reativar-cliente" data-id="${Number(c.id)}">Reativar</button>`}
        </div>
      </td>
    </tr>`;
  }).join('') || '<tr><td colspan="8" style="text-align:center;color:var(--muted);padding:34px">Nenhum cliente encontrado para os filtros selecionados.</td></tr>';
}

function exportarClientesCSV() {
  const lista = clientesFiltrados();
  if (!lista.length) return aviso('Nenhum cliente para exportar.');
  const cols = ['ID', 'Nome', 'Slug', 'Status', 'Plano', 'Mensalidade', 'Dia_Vencimento', 'Responsavel', 'Email', 'Telefone', 'Documento', 'Contrato_Inicio', 'Contrato_Vencimento', 'Usuarios_Ativos', 'Limite_Usuarios', 'Produtos_Ativos', 'Limite_Produtos', 'Vendas_30d', 'Faturas_Atrasadas', 'Ultimo_Acesso'];
  const escCsv = v => `"${String(v ?? '').replace(/"/g, '""')}"`;
  const linhas = [cols.join(';')];
  lista.forEach(c => {
    linhas.push([
      c.id, c.nome, c.slug, c.ativo ? 'Ativo' : 'Suspenso', c.plano,
      Number(c.valor_mensal || 0).toFixed(2).replace('.', ','), c.dia_vencimento || 10,
      c.responsavel_nome || '', c.email_contato || '', c.telefone_contato || '', c.documento || '',
      c.contrato_inicio || '', c.contrato_vencimento || '',
      c.usuarios_ativos, c.limite_usuarios, c.produtos_total, c.limite_produtos,
      Number(c.vendas_30d || 0).toFixed(2).replace('.', ','), c.faturas_atrasadas, c.ultimo_acesso || '',
    ].map(escCsv).join(';'));
  });
  const blob = new Blob(['\uFEFF' + linhas.join('\r\n')], { type: 'text/csv;charset=utf-8;' });
  const a = document.createElement('a');
  a.href = URL.createObjectURL(blob);
  a.download = `clientes-standardbox-${new Date().toISOString().slice(0, 10)}.csv`;
  a.click();
  URL.revokeObjectURL(a.href);
  aviso('Arquivo CSV exportado.');
}

async function suspenderInadimplentesLote() {
  const diasStr = prompt('Suspender automaticamente clientes ativos com fatura vencida há mais de quantos dias?', '5');
  if (diasStr === null) return;
  const dias = Math.max(0, Math.min(120, Number(diasStr || 5)));
  try {
    const r = await apiPost('/api/plataforma/cliente.php', { acao: 'suspender_inadimplentes', dias_tolerancia: dias });
    await carregar();
    aviso(r.suspensos > 0
      ? `${r.suspensos} cliente(s) suspenso(s): ${r.clientes.join(', ')}`
      : `Nenhum cliente ativo com atraso superior a ${dias} dia(s).`);
  } catch (e) {
    aviso(e.message);
  }
}

/* =============================================
   MODAL DE CADASTRO / EDIÇÃO DE CLIENTE
   ============================================= */
function aplicarPresetPlanoNoModal(plano) {
  const p = PLANO_PRESETS[plano];
  if (!p) return;
  $('c-valor').value = p.valor.toFixed(2);
  $('c-lim-usuarios').value = String(p.usuarios);
  $('c-lim-produtos').value = String(p.produtos);
  $('c-rec-whatsapp').checked = Boolean(p.whatsapp);
  $('c-rec-importacao').checked = Boolean(p.importacao);
}

function limparFormCliente() {
  ['c-id', 'c-solicitacao-id', 'c-nome', 'c-slug', 'c-responsavel', 'c-email', 'c-telefone', 'c-documento', 'c-inicio', 'c-vencimento', 'c-obs', 'c-gestor-nome', 'c-gestor-login', 'c-gestor-senha'].forEach(i => {
    const el = $(i);
    if (el) el.value = '';
  });
  $('c-solicitacao-banner').classList.add('hidden');
  $('c-solicitacao-banner').textContent = '';
  $('c-plano').value = 'profissional';
  $('c-dia-venc').value = '10';
  $('c-inicio').value = new Date().toISOString().slice(0, 10);
  const umAno = new Date();
  umAno.setFullYear(umAno.getFullYear() + 1);
  $('c-vencimento').value = umAno.toISOString().slice(0, 10);
  aplicarPresetPlanoNoModal('profissional');
}

function novoCliente() {
  limparFormCliente();
  $('modal-title').textContent = 'Novo cliente';
  $('bloco-gestor-inicial').classList.remove('hidden');
  $('bloco-limites-iniciais').classList.remove('hidden');
  $('modal-cliente').classList.remove('hidden');
}

function editarCliente(id) {
  const c = dados.clientes.find(x => Number(x.id) === Number(id));
  if (!c) return;
  limparFormCliente();
  $('c-id').value = c.id;
  $('c-nome').value = c.nome || '';
  $('c-slug').value = c.slug || '';
  $('c-responsavel').value = c.responsavel_nome || '';
  $('c-email').value = c.email_contato || '';
  $('c-telefone').value = c.telefone_contato || '';
  $('c-documento').value = c.documento || '';
  $('c-plano').value = c.plano || 'essencial';
  $('c-valor').value = c.valor_mensal ?? 0;
  $('c-dia-venc').value = c.dia_vencimento || 10;
  $('c-inicio').value = String(c.contrato_inicio || '').slice(0, 10);
  $('c-vencimento').value = String(c.contrato_vencimento || '').slice(0, 10);
  $('c-obs').value = c.observacoes || '';
  $('modal-title').textContent = `Editar cadastro · ${c.nome}`;
  $('bloco-gestor-inicial').classList.add('hidden');
  $('bloco-limites-iniciais').classList.add('hidden');
  $('modal-cliente').classList.remove('hidden');
}

async function salvarCliente(e) {
  e.preventDefault();
  const id = Number($('c-id').value || 0);
  const payload = {
    id,
    nome: $('c-nome').value.trim(),
    slug: $('c-slug').value.trim(),
    responsavel_nome: $('c-responsavel').value.trim(),
    email_contato: $('c-email').value.trim(),
    telefone_contato: $('c-telefone').value.trim(),
    documento: $('c-documento').value.trim(),
    plano: $('c-plano').value,
    valor_mensal: Number($('c-valor').value || 0),
    dia_vencimento: Number($('c-dia-venc').value || 10),
    contrato_inicio: $('c-inicio').value,
    contrato_vencimento: $('c-vencimento').value,
    observacoes: $('c-obs').value.trim(),
  };
  if (id === 0) {
    payload.ativo = 1;
    payload.solicitacao_id = Number($('c-solicitacao-id').value || 0);
    payload.limite_usuarios = Number($('c-lim-usuarios').value || 0);
    payload.limite_produtos = Number($('c-lim-produtos').value || 0);
    payload.recurso_whatsapp = $('c-rec-whatsapp').checked ? 1 : 0;
    payload.recurso_importacao = $('c-rec-importacao').checked ? 1 : 0;
    payload.gestor_nome = $('c-gestor-nome').value.trim();
    payload.gestor_login = $('c-gestor-login').value.trim();
    payload.gestor_senha = $('c-gestor-senha').value;
  }
  try {
    const r = await apiPost('/api/plataforma/clientes.php', payload);
    fecharModais();
    await carregar();
    aviso(id === 0 ? `Cliente "${r.cliente.nome}" criado com código "${r.cliente.slug}"!` : 'Cadastro do cliente atualizado.');
  } catch (x) {
    aviso(x.message);
  }
}

/* =============================================
   SUSPENSÃO COM MOTIVO, REATIVAÇÃO E MODO SUPORTE
   ============================================= */
function abrirModalSuspender(id) {
  const c = dados.clientes.find(x => Number(x.id) === Number(id)) || dados.detalhe?.cliente;
  if (!c) return;
  $('susp-cliente-id').value = c.id;
  $('susp-cliente-nome').textContent = c.nome;
  $('susp-motivo-preset').value = '';
  $('susp-motivo').value = '';
  $('modal-suspender').classList.remove('hidden');
}

async function confirmarSuspensao(e) {
  e.preventDefault();
  const empresaId = Number($('susp-cliente-id').value);
  const motivo = $('susp-motivo').value.trim();
  try {
    await apiPost('/api/plataforma/cliente.php', { acao: 'suspender', empresa_id: empresaId, motivo });
    fecharModais();
    await carregar();
    aviso('Cliente suspenso e todas as sessões encerradas.');
  } catch (err) {
    aviso(err.message);
  }
}

async function reativarCliente(id) {
  const c = dados.clientes.find(x => Number(x.id) === Number(id)) || dados.detalhe?.cliente;
  if (!c) return;
  if (!confirm(`Reativar imediatamente o acesso de "${c.nome}"?`)) return;
  try {
    await apiPost('/api/plataforma/cliente.php', { acao: 'reativar', empresa_id: Number(id) });
    await carregar();
    aviso('Cliente reativado com sucesso.');
  } catch (err) {
    aviso(err.message);
  }
}

async function acessarModoSuporte(empresaId, usuarioId = 0) {
  try {
    const r = await apiPost('/api/plataforma/cliente.php', {
      acao: 'acessar_suporte',
      empresa_id: Number(empresaId),
      usuario_id: Number(usuarioId || 0),
    });
    location.href = r.redirect || '/';
  } catch (err) {
    aviso(err.message);
  }
}

/* =============================================
   DRAWER 360° DE CONTROLE DO CLIENTE
   ============================================= */
async function abrirControleCliente(id, aba = 'visao') {
  dados.abaDetalhe = aba;
  $('drawer-cliente').classList.remove('hidden');
  $('dc-conteudo').innerHTML = '<div class="card-lite" style="text-align:center;padding:34px;color:var(--muted)">Carregando central do cliente...</div>';
  try {
    dados.detalhe = await api(`/api/plataforma/cliente.php?id=${encodeURIComponent(id)}`);
    renderDrawerCliente();
  } catch (err) {
    aviso(err.message);
    fecharDrawerCliente();
  }
}

async function recarregarDetalheAtual() {
  if (!dados.detalhe?.cliente?.id) return;
  dados.detalhe = await api(`/api/plataforma/cliente.php?id=${encodeURIComponent(dados.detalhe.cliente.id)}`);
  renderDrawerCliente();
}

function fecharDrawerCliente() {
  $('drawer-cliente').classList.add('hidden');
  dados.detalhe = null;
}

function renderDrawerCliente() {
  const d = dados.detalhe;
  if (!d || !d.cliente) return;
  const c = d.cliente;
  $('dc-titulo').textContent = c.nome;
  $('dc-slug').textContent = c.slug || '';
  $('dc-status-badge').innerHTML = c.ativo
    ? '<span class="badge ok">Ativo</span>'
    : '<span class="badge off">Suspenso</span>';
  const partesSub = [
    c.responsavel_nome ? `Resp.: ${c.responsavel_nome}` : '',
    c.email_contato || '',
    c.telefone_contato || '',
    c.documento ? `Doc.: ${c.documento}` : '',
  ].filter(Boolean);
  $('dc-subtitulo').textContent = partesSub.join(' · ') || 'Sem dados de contato cadastrados';

  const linkWa = waUrl(c.telefone_contato, `Olá${c.responsavel_nome ? ' ' + c.responsavel_nome : ''}! Aqui é da equipe StandardBox sobre a conta da empresa ${c.nome}.`);
  $('dc-acoes-topo').innerHTML = `
    ${c.ativo ? `<button type="button" class="btn btn-sm indigo" data-action="acessar-suporte" data-id="${c.id}">🛠️ Acessar BOX</button>` : ''}
    <button type="button" class="btn btn-sm outline" data-action="copiar-link" data-slug="${esc(c.slug || '')}">🔗 Link login</button>
    ${linkWa ? `<a class="btn btn-sm outline" href="${esc(linkWa)}" target="_blank" rel="noopener">📲 WhatsApp</a>` : ''}
    <button type="button" class="btn btn-sm outline" data-action="encerrar-sessoes-cliente" data-id="${c.id}">🚪 Derrubar sessões</button>
    <button type="button" class="btn btn-sm outline" data-action="editar-cliente" data-id="${c.id}">✏️ Editar</button>
    ${c.ativo
      ? `<button type="button" class="btn btn-sm danger" data-action="abrir-suspender" data-id="${c.id}">Suspender</button>`
      : `<button type="button" class="btn btn-sm success" data-action="reativar-cliente" data-id="${c.id}">Reativar</button>`}
    <button type="button" class="btn btn-sm outline" data-action="fechar-drawer">✕</button>
  `;

  document.querySelectorAll('#drawer-cliente .dtab').forEach(b => {
    b.classList.toggle('active', b.dataset.dtab === dados.abaDetalhe);
  });

  const renderers = {
    visao: renderDetalheVisao,
    plano: renderDetalhePlano,
    usuarios: renderDetalheUsuarios,
    financeiro: renderDetalheFinanceiro,
    notas: renderDetalheNotas,
    auditoria: renderDetalheAuditoria,
  };
  $('dc-conteudo').innerHTML = (renderers[dados.abaDetalhe] || renderDetalheVisao)(d);
}

function renderBarraUso(atual, limite) {
  if (!limite || limite <= 0) {
    return `<div style="font-size:12px;color:var(--muted)">${atual} ativo(s) · <strong>Ilimitado</strong></div>`;
  }
  const pct = Math.min(100, Math.round((atual / limite) * 100));
  const cls = atual > limite ? 'over' : pct >= 85 ? 'warn' : '';
  return `<div style="display:flex;justify-content:space-between;font-size:12px"><span>${atual} de ${limite}</span><strong>${pct}%</strong></div>
          <div class="usage-bar"><div class="usage-fill ${cls}" style="width:${pct}%"></div></div>`;
}

function renderDetalheVisao(d) {
  const c = d.cliente;
  const k = d.kpis;
  const maxDia = Math.max(1, ...(d.serie_vendas || []).map(s => s.valor));
  const barras = (d.serie_vendas || []).map(s => {
    const alt = s.valor > 0 ? Math.max(8, Math.round((s.valor / maxDia) * 100)) : 4;
    return `<div class="bar-col ${s.valor > 0 ? '' : 'zero'}" style="height:${alt}%" title="${dataBR(s.dia)}: ${s.qtd} venda(s) · ${moeda(s.valor)}"></div>`;
  }).join('');

  const alertaSusp = !c.ativo
    ? `<div class="alert"><strong>⛔ Cliente suspenso</strong>${c.suspensa_em ? ` em ${dataHoraBR(c.suspensa_em)}` : ''}. Motivo: ${esc(c.motivo_suspensao || 'Não informado')}</div>`
    : '';

  const caixaTxt = d.caixa_aberto
    ? `<span class="badge ok">Aberto</span> desde ${dataHoraBR(d.caixa_aberto.aberto_em)} (${esc(d.caixa_aberto.usuario || 'Operador')})`
    : '<span class="badge soon">Fechado no momento</span>';

  const waTxt = !c.recurso_whatsapp
    ? '<span class="badge off">Bloqueado no plano</span>'
    : d.whatsapp_canal?.ativo
      ? `<span class="badge ok">Conectado (${esc(d.whatsapp_canal.phone_number_id)})</span> · ${k.conversas_abertas} aguardando humano · ${k.reservas_ativas} reserva(s)`
      : '<span class="badge soon">Liberado (canal ainda não configurado pela loja)</span>';

  return `
    ${alertaSusp}
    <div class="subgrid-3" style="margin-bottom:14px">
      <div class="card-lite">
        <span style="color:var(--muted);font-size:12px">Vendas · 7d / 30d / 90d</span>
        <div style="font-size:20px;font-weight:800;margin:4px 0">${moeda(k.vendas_30d.valor)} <small style="font-size:12px;font-weight:500;color:var(--muted)">(30d · ${k.vendas_30d.qtd} vds)</small></div>
        <small style="color:var(--muted)">7d: ${moeda(k.vendas_7d.valor)} · 90d: ${moeda(k.vendas_90d.valor)} · Ticket: ${moeda(k.ticket_medio_30d)}</small>
      </div>
      <div class="card-lite">
        <span style="color:var(--muted);font-size:12px">Usuários &amp; Catálogo</span>
        <div style="margin-top:6px"><strong>👥 Usuários ativos</strong>${renderBarraUso(k.usuarios_ativos, c.limite_usuarios)}</div>
        <div style="margin-top:8px"><strong>📦 Produtos ativos</strong>${renderBarraUso(k.produtos_ativos, c.limite_produtos)}</div>
      </div>
      <div class="card-lite">
        <span style="color:var(--muted);font-size:12px">Saúde operacional</span>
        <div style="font-size:13px;margin-top:6px;display:grid;gap:4px">
          <div>💰 Caixa: ${caixaTxt}</div>
          <div>📦 Estoque a preço de custo: <strong>${moeda(k.valor_estoque)}</strong> (${k.produtos_estoque_baixo} baixo)</div>
          <div>🤝 Clientes da loja: <strong>${k.clientes_loja}</strong> · Estornos 30d: <strong>${k.vendas_canceladas_30d}</strong></div>
          <div>🕒 Última venda: <strong>${dataHoraBR(k.ultima_venda)}</strong></div>
        </div>
      </div>
    </div>

    <div class="subgrid-2" style="margin-bottom:14px">
      <div class="card-lite">
        <h3><span>📈 Faturamento diário da loja (últimos 30 dias)</span><small style="color:var(--muted);font-weight:500">Passe o mouse nas barras</small></h3>
        <div class="bars-30d">${barras}</div>
        <div style="display:flex;justify-content:space-between;font-size:11px;color:var(--muted);margin-top:4px">
          <span>30 dias atrás</span><span>Hoje</span>
        </div>
      </div>
      <div class="card-lite">
        <h3>🏆 Top produtos vendidos (30d)</h3>
        ${(d.top_produtos || []).length ? (d.top_produtos || []).map(p => `
          <div style="display:flex;justify-content:space-between;padding:6px 0;border-bottom:1px solid var(--border);font-size:13px">
            <span>${esc(p.nome)} <small style="color:var(--muted)">(${p.qtd} un)</small></span>
            <strong>${moeda(p.valor)}</strong>
          </div>`).join('') : '<p style="color:var(--muted);font-size:13px;margin:8px 0">Sem vendas registradas nos últimos 30 dias.</p>'}
        <div style="margin-top:10px;font-size:12.5px">💬 WhatsApp: ${waTxt}</div>
      </div>
    </div>

    <div class="subgrid-2">
      <div class="card-lite">
        <h3><span>📅 Vigência do contrato</span><span>${dataBR(c.contrato_inicio)} → <strong>${dataBR(c.contrato_vencimento)}</strong></span></h3>
        <p style="color:var(--muted);font-size:12.5px;margin:0 0 10px"> Estenda rapidamente a vigência contratual deste cliente:</p>
        <div class="actions">
          <button type="button" class="btn btn-sm outline" data-action="renovar-contrato" data-id="${c.id}" data-meses="1">+1 mês</button>
          <button type="button" class="btn btn-sm outline" data-action="renovar-contrato" data-id="${c.id}" data-meses="6">+6 meses</button>
          <button type="button" class="btn btn-sm primary" data-action="renovar-contrato" data-id="${c.id}" data-meses="12">+12 meses</button>
        </div>
      </div>

      <div class="card-lite">
        <h3>📢 Comunicado direto no topo do BOX deste cliente</h3>
        <form id="form-aviso-cliente">
          <input type="hidden" id="av-empresa-id" value="${c.id}">
          <textarea id="av-texto" class="input" style="width:100%" rows="2" maxlength="600" placeholder="Ex.: Fatura em aberto — regularize via PIX para evitar bloqueio automático.">${esc(c.aviso_cliente || '')}</textarea>
          <div class="actions" style="margin-top:8px;justify-content:flex-end">
            ${c.aviso_cliente ? `<button type="button" class="btn btn-sm danger" data-action="limpar-aviso-cliente" data-id="${c.id}">Remover aviso</button>` : ''}
            <button type="submit" class="btn btn-sm primary">Publicar no BOX</button>
          </div>
        </form>
      </div>
    </div>
  `;
}

function renderDetalhePlano(d) {
  const c = d.cliente;
  return `
    <form id="form-plano-cliente" class="card-lite">
      <h3>
        <span>⚙️ Plano comercial, limites operacionais e módulos liberados</span>
        <div class="actions">
          <button type="button" class="btn btn-xs outline" data-action="preset-plano-drawer" data-plano="essencial">Preset Essencial</button>
          <button type="button" class="btn btn-xs outline" data-action="preset-plano-drawer" data-plano="profissional">Preset Profissional</button>
          <button type="button" class="btn btn-xs outline" data-action="preset-plano-drawer" data-plano="premium">Preset Premium (Ilimitado)</button>
        </div>
      </h3>
      <input type="hidden" id="pl-empresa-id" value="${c.id}">
      <div class="form-grid-3">
        <div class="field">
          <label for="pl-plano">Plano contratado</label>
          <select id="pl-plano">
            ${['essencial', 'profissional', 'premium', 'personalizado'].map(p => `<option value="${p}" ${c.plano === p ? 'selected' : ''}>${p.charAt(0).toUpperCase() + p.slice(1)}</option>`).join('')}
          </select>
        </div>
        <div class="field"><label for="pl-valor">Valor mensal (R$)</label><input id="pl-valor" type="number" min="0" step="0.01" value="${Number(c.valor_mensal || 0)}"></div>
        <div class="field"><label for="pl-dia">Dia fixo de vencimento (1–28)</label><input id="pl-dia" type="number" min="1" max="28" value="${Number(c.dia_vencimento || 10)}"></div>
      </div>

      <div class="form-grid">
        <div class="field">
          <label for="pl-lim-usuarios">Limite de usuários ativos (0 = ilimitado · atual: ${d.kpis.usuarios_ativos})</label>
          <input id="pl-lim-usuarios" type="number" min="0" value="${Number(c.limite_usuarios || 0)}">
        </div>
        <div class="field">
          <label for="pl-lim-produtos">Limite de produtos ativos (0 = ilimitado · atual: ${d.kpis.produtos_ativos})</label>
          <input id="pl-lim-produtos" type="number" min="0" value="${Number(c.limite_produtos || 0)}">
        </div>
      </div>

      <div class="section-divider">Módulos e políticas operacionais da loja</div>
      <div class="subgrid-3" style="margin-bottom:14px">
        <label class="check-row"><input id="pl-rec-wa" type="checkbox" ${c.recurso_whatsapp ? 'checked' : ''}> 💬 Atendimento &amp; Bot WhatsApp</label>
        <label class="check-row"><input id="pl-rec-imp" type="checkbox" ${c.recurso_importacao ? 'checked' : ''}> ⬆️ Importação de planilha Excel</label>
        <label class="check-row"><input id="pl-caixa" type="checkbox" ${c.exigir_caixa_aberto ? 'checked' : ''}> 💰 Exigir caixa aberto para vender</label>
      </div>

      <button type="submit" class="btn primary">💾 Salvar configurações do plano</button>
    </form>
  `;
}

function renderDetalheUsuarios(d) {
  const c = d.cliente;
  return `
    <div class="card-lite">
      <div class="panel-head">
        <div>
          <h3 style="margin:0">👥 Equipe cadastrada em ${esc(c.nome)}</h3>
          <small style="color:var(--muted)">Ativos: ${d.kpis.usuarios_ativos}${c.limite_usuarios > 0 ? ` / limite ${c.limite_usuarios}` : ' (sem limite)'}</small>
        </div>
        <div class="actions">
          <button type="button" class="btn btn-sm outline" data-action="encerrar-sessoes-cliente" data-id="${c.id}">🚪 Derrubar todas as sessões</button>
          <button type="button" class="btn btn-sm primary" data-action="novo-usuario-cliente" data-empresa="${c.id}">+ Criar usuário</button>
        </div>
      </div>
      <div class="table-wrap">
        <table style="min-width:680px">
          <thead>
            <tr><th>Nome / Login</th><th>Perfil</th><th>Desc. máx.</th><th>Vendas (30d)</th><th>Último login</th><th>Status</th><th>Ações</th></tr>
          </thead>
          <tbody>
            ${(d.usuarios || []).map(u => `<tr>
              <td><strong>${esc(u.nome)}</strong><br><code>${esc(u.login)}</code></td>
              <td><span class="badge ${u.perfil === 'gestor' ? 'soon' : 'info'}">${esc(u.perfil)}</span></td>
              <td>${Number(u.limite_desconto)}%</td>
              <td>${u.vendas_30d_qtd} · <strong>${moeda(u.vendas_30d_valor)}</strong></td>
              <td>${dataHoraBR(u.ultimo_login)}</td>
              <td>${u.ativo ? '<span class="badge ok">Ativo</span>' : '<span class="badge off">Inativo</span>'}</td>
              <td>
                <div class="actions">
                  ${c.ativo && u.ativo ? `<button type="button" class="btn btn-xs indigo" data-action="acessar-suporte" data-id="${c.id}" data-usuario="${u.id}" title="Entrar como este usuário">🛠️ Entrar</button>` : ''}
                  <button type="button" class="btn btn-xs outline" data-action="editar-usuario" data-id="${u.id}" data-empresa="${c.id}" data-nome="${esc(u.nome)}" data-login="${esc(u.login)}" data-perfil="${esc(u.perfil)}" data-limite="${Number(u.limite_desconto)}">✏️ Editar</button>
                  <button type="button" class="btn btn-xs outline" data-action="abrir-senha" data-id="${u.id}" data-nome="${esc(u.nome)}" data-escopo="usuario">🔑 Senha</button>
                  <button type="button" class="btn btn-xs outline" data-action="derrubar-sessao-usuario" data-id="${u.id}" title="Encerrar sessão deste usuário">🚪</button>
                  <button type="button" class="btn btn-xs ${u.ativo ? 'danger' : 'success'}" data-action="toggle-usuario" data-id="${u.id}">${u.ativo ? 'Desativar' : 'Ativar'}</button>
                </div>
              </td>
            </tr>`).join('') || '<tr><td colspan="7" style="text-align:center;color:var(--muted);padding:24px">Nenhum usuário cadastrado. Crie o primeiro gestor acima.</td></tr>'}
          </tbody>
        </table>
      </div>
    </div>
  `;
}

function renderLinhaFatura(f, empresaNome, empresaTelefone, mostrarCliente = true) {
  const st = f.status_efetivo;
  const badge = st === 'pago' ? 'ok' : st === 'atrasado' ? 'off' : st === 'cancelado' ? 'off' : 'soon';
  const msgCobranca = `Olá! Lembramos da mensalidade StandardBox de ${empresaNome} (competência ${f.competencia}) no valor de ${moeda(f.valor)}, vencimento em ${dataBR(f.vencimento)}. Qualquer dúvida estamos à disposição!`;
  const linkCobrar = st !== 'pago' && st !== 'cancelado' ? waUrl(empresaTelefone, msgCobranca) : '';
  return `<tr>
    ${mostrarCliente ? `<td><strong>${esc(empresaNome)}</strong></td>` : ''}
    <td><strong>${esc(f.competencia)}</strong>${f.observacoes ? `<br><small style="color:var(--muted)">${esc(f.observacoes)}</small>` : ''}</td>
    <td><strong>${moeda(f.valor)}</strong></td>
    <td>${dataBR(f.vencimento)}</td>
    <td><span class="badge ${badge}">${esc(st)}</span></td>
    <td>${f.pago_em ? `${dataBR(f.pago_em)}${f.forma_pagamento ? ` · <small>${esc(f.forma_pagamento)}</small>` : ''}` : '—'}</td>
    <td>
      <div class="actions">
        ${st !== 'pago' && st !== 'cancelado' ? `<button type="button" class="btn btn-xs success" data-action="abrir-pagar-fatura" data-id="${f.id}" data-resumo="${esc(`${empresaNome} · ${f.competencia} (${moeda(f.valor)})`)}">✅ Pagar</button>` : ''}
        ${linkCobrar ? `<a class="btn btn-xs outline" href="${esc(linkCobrar)}" target="_blank" rel="noopener">📲 Cobrar</a>` : ''}
        ${st !== 'pago' ? `<button type="button" class="btn btn-xs outline" data-action="editar-fatura" data-id="${f.id}" data-comp="${esc(f.competencia)}" data-valor="${f.valor}" data-venc="${esc(String(f.vencimento).slice(0, 10))}" data-obs="${esc(f.observacoes || '')}">✏️</button>` : ''}
        ${st === 'pago' || st === 'cancelado' ? `<button type="button" class="btn btn-xs outline" data-action="status-fatura" data-id="${f.id}" data-status="pendente">↩️ Reabrir</button>` : ''}
        ${st !== 'cancelado' && st !== 'pago' ? `<button type="button" class="btn btn-xs outline" data-action="status-fatura" data-id="${f.id}" data-status="cancelado">Cancelar</button>` : ''}
        ${st !== 'pago' ? `<button type="button" class="btn btn-xs danger" data-action="excluir-fatura" data-id="${f.id}">🗑️</button>` : ''}
      </div>
    </td>
  </tr>`;
}

function renderDetalheFinanceiro(d) {
  const c = d.cliente;
  const k = d.kpis;
  return `
    <div class="subgrid-3" style="margin-bottom:14px">
      <div class="card-lite"><span style="color:var(--muted);font-size:12px">Mensalidade atual</span><div style="font-size:20px;font-weight:800;margin-top:4px">${moeda(c.valor_mensal)} <small style="font-size:12px;color:var(--muted)">dia ${c.dia_vencimento || 10}</small></div></div>
      <div class="card-lite"><span style="color:var(--muted);font-size:12px">Em aberto / Atrasadas</span><div style="font-size:20px;font-weight:800;margin-top:4px;color:${k.faturas_atrasadas > 0 ? 'var(--danger)' : 'var(--text)'}">${moeda(k.faturas_abertas_valor)} <small style="font-size:12px">(${k.faturas_atrasadas} atrasada(s))</small></div></div>
      <div class="card-lite"><span style="color:var(--muted);font-size:12px">Total histórico recebido</span><div style="font-size:20px;font-weight:800;margin-top:4px;color:var(--success)">${moeda(k.total_pago)}</div></div>
    </div>
    <div class="card-lite">
      <div class="panel-head">
        <h3 style="margin:0">💳 Faturas deste cliente</h3>
        <button type="button" class="btn btn-sm primary" data-action="nova-fatura-cliente" data-empresa="${c.id}">+ Nova fatura</button>
      </div>
      <div class="table-wrap">
        <table style="min-width:640px">
          <thead><tr><th>Competência</th><th>Valor</th><th>Vencimento</th><th>Status</th><th>Pagamento</th><th>Ações</th></tr></thead>
          <tbody>
            ${(d.faturas || []).map(f => renderLinhaFatura(f, c.nome, c.telefone_contato, false)).join('') || '<tr><td colspan="6" style="text-align:center;color:var(--muted);padding:24px">Nenhuma fatura registrada para este cliente.</td></tr>'}
          </tbody>
        </table>
      </div>
    </div>
  `;
}

function renderDetalheNotas(d) {
  const c = d.cliente;
  return `
    <div class="card-lite" style="margin-bottom:14px">
      <h3>📝 Nova anotação interna da equipe (visível apenas para operadores StandardBox)</h3>
      <form id="form-nota-cliente">
        <input type="hidden" id="nt-empresa-id" value="${c.id}">
        <textarea id="nt-texto" class="input" style="width:100%" rows="3" required placeholder="Registre acordos comerciais, suporte prestado, pendências de implantação..."></textarea>
        <div style="display:flex;justify-content:space-between;align-items:center;margin-top:8px;flex-wrap:wrap;gap:8px">
          <label style="display:flex;gap:6px;align-items:center;font-size:12.5px"><input type="checkbox" id="nt-fixada"> 📌 Fixar no topo da ficha</label>
          <button type="submit" class="btn btn-sm primary">Adicionar nota</button>
        </div>
      </form>
    </div>
    <div>
      ${(d.notas || []).map(n => `
        <div class="note-item ${n.fixada ? 'pinned' : ''}">
          <div class="note-meta">
            <span>${n.fixada ? '📌 <strong>Fixada</strong> · ' : ''}<strong>${esc(n.operador || 'Operador')}</strong> · ${dataHoraBR(n.criado_em)}</span>
            <div class="actions">
              <button type="button" class="btn btn-xs outline" data-action="fixar-nota" data-id="${n.id}">${n.fixada ? 'Desafixar' : '📌 Fixar'}</button>
              <button type="button" class="btn btn-xs danger" data-action="excluir-nota" data-id="${n.id}">Excluir</button>
            </div>
          </div>
          <div style="white-space:pre-wrap;font-size:13.5px">${esc(n.texto)}</div>
        </div>`).join('') || '<div class="card-lite" style="text-align:center;color:var(--muted)">Nenhuma anotação interna registrada ainda.</div>'}
    </div>
  `;
}

function renderDetalheAuditoria(d) {
  const c = d.cliente;
  return `
    <div class="subgrid-2">
      <div class="card-lite">
        <h3>🛡️ Ações da plataforma neste cliente</h3>
        <div style="max-height:320px;overflow-y:auto">
          ${(d.eventos || []).map(e => `
            <div style="padding:7px 0;border-bottom:1px solid var(--border);font-size:12.5px">
              <div><strong>${esc(e.acao)}</strong> · <small style="color:var(--muted)">${esc(e.operador || 'Sistema')} · ${dataHoraBR(e.criado_em)}</small></div>
              ${e.detalhes && e.detalhes !== '[]' && e.detalhes !== '{}' ? `<code style="font-size:11px;color:var(--muted)">${esc(typeof e.detalhes === 'string' ? e.detalhes : JSON.stringify(e.detalhes))}</code>` : ''}
            </div>`).join('') || '<p style="color:var(--muted)">Sem eventos registrados.</p>'}
        </div>
      </div>
      <div class="card-lite">
        <h3>📋 Últimas ações dentro da loja (BOX)</h3>
        <div style="max-height:320px;overflow-y:auto">
          ${(d.auditoria || []).map(a => `
            <div style="padding:7px 0;border-bottom:1px solid var(--border);font-size:12.5px">
              <div><strong>${esc(a.acao)}</strong> · <small style="color:var(--muted)">${esc(a.usuario || 'Usuário')} · ${dataHoraBR(a.criado_em)} · IP ${esc(a.ip || '—')}</small></div>
              ${a.entidade ? `<small style="color:var(--muted)">${esc(a.entidade)} #${esc(a.entidade_id || '')}</small>` : ''}
            </div>`).join('') || '<p style="color:var(--muted)">Sem registros de auditoria na loja.</p>'}
        </div>
      </div>
    </div>

    <div class="danger-zone">
      <h3 style="margin:0 0 6px;color:#991b1b;font-size:14px">⚠️ Zona de risco — Exclusão definitiva do cliente</h3>
      <p style="margin:0 0 10px;font-size:12.5px;color:#7f1d1d">
        Remove permanentemente a empresa, usuários, produtos, vendas e faturas. Por segurança, o cliente precisa estar <strong>suspenso</strong> antes da exclusão.
      </p>
      <button type="button" class="btn btn-sm danger-solid" data-action="excluir-cliente" data-id="${c.id}" data-slug="${esc(c.slug)}" ${c.ativo ? 'disabled title="Suspenda o cliente antes de excluir"' : ''}>
        🗑️ Excluir cliente permanentemente
      </button>
    </div>
  `;
}

/* =============================================
   ABA 2: SOLICITAÇÕES DE PRIMEIRO ACESSO
   ============================================= */
async function carregarSolicitacoes() {
  try {
    const d = await api('/api/plataforma/solicitacoes.php');
    dados.solicitacoes = d.solicitacoes || [];
    renderSolicitacoes();
  } catch (e) {
    aviso(e.message);
  }
}

function renderSolicitacoes() {
  const todas = dados.solicitacoes || [];
  const pendentes = todas.filter(x => x.status === 'pendente').length;
  $('solicitacoes-count').textContent = String(pendentes);
  const filtro = $('filtro-solicitacoes')?.value || 'todas';
  const lista = filtro === 'todas' ? todas : todas.filter(x => x.status === filtro);

  $('solicitacoes').innerHTML = lista.map(x => {
    const linkWa = waUrl(x.telefone, `Olá ${x.nome}! Recebemos sua solicitação de acesso ao StandardBox para a empresa ${x.empresa} (Protocolo #${x.id}). Vamos concluir sua ativação?`);
    return `<tr>
      <td><strong>#${Number(x.id)}</strong><br><small style="color:var(--muted)">${dataHoraBR(x.criado_em)}</small></td>
      <td><strong>${esc(x.nome)}</strong><br><small style="color:var(--muted)">${esc(x.cargo)}</small></td>
      <td>
        ${esc(x.telefone)} ${linkWa ? `<a href="${esc(linkWa)}" target="_blank" rel="noopener" class="badge ok">📲 WhatsApp</a>` : ''}<br>
        <small style="color:var(--muted)">${esc(x.email)}</small>
      </td>
      <td>
        <strong>${esc(x.empresa)}</strong>
        ${x.observacoes ? `<br><small style="color:var(--muted)">${esc(x.observacoes)}</small>` : ''}
      </td>
      <td>${Number(x.confirmou_gestor) ? '<span class="badge ok">Gestor confirmado</span>' : '<span class="badge soon">Pendente</span>'}</td>
      <td><span class="badge ${x.status === 'pendente' ? 'soon' : x.status === 'atendida' ? 'ok' : 'off'}">${esc(x.status)}</span></td>
      <td>
        <div class="actions">
          ${x.status !== 'atendida' ? `<button type="button" class="btn btn-sm primary" data-action="preparar-solicitacao" data-id="${Number(x.id)}">🚀 Credenciar</button>` : ''}
          ${x.status !== 'atendida' ? `<button type="button" class="btn btn-sm outline" data-action="status-solicitacao" data-id="${Number(x.id)}" data-status="atendida">Atendida</button>` : ''}
          ${x.status !== 'arquivada' ? `<button type="button" class="btn btn-sm outline" data-action="status-solicitacao" data-id="${Number(x.id)}" data-status="arquivada">Arquivar</button>` : `<button type="button" class="btn btn-sm outline" data-action="status-solicitacao" data-id="${Number(x.id)}" data-status="pendente">Reabrir</button>`}
        </div>
      </td>
    </tr>`;
  }).join('') || '<tr><td colspan="7" style="text-align:center;color:var(--muted);padding:32px">Nenhuma solicitação encontrada.</td></tr>';
}

function prepararCadastroSolicitante(id) {
  const x = (dados.solicitacoes || []).find(v => Number(v.id) === Number(id));
  if (!x) return;
  ativarAba('clientes');
  novoCliente();
  $('c-solicitacao-id').value = String(x.id);
  $('c-solicitacao-banner').classList.remove('hidden');
  $('c-solicitacao-banner').textContent = `Vinculado à Solicitação #${x.id} (${x.nome}). Ao salvar o cliente, ela será marcada como atendida automaticamente.`;
  $('c-nome').value = x.empresa || '';
  $('c-responsavel').value = x.nome || '';
  $('c-email').value = x.email || '';
  $('c-telefone').value = x.telefone || '';
  $('c-gestor-nome').value = x.nome || '';
  $('c-gestor-login').value = ((x.email || '').split('@')[0] || 'gestor').toLowerCase().replace(/[^a-z0-9._-]/g, '') || 'gestor';
  $('c-gestor-senha').value = gerarSenhaForte();
  $('c-obs').value = `Origem: Solicitação #${x.id}${x.observacoes ? ' | ' + x.observacoes : ''}`;
  aviso('Dados e senha forte inicial preenchidos! Revise e clique em Salvar cliente.');
}

async function atualizarSolicitacao(id, status) {
  try {
    await apiPost('/api/plataforma/solicitacoes.php', { id: Number(id), status });
    await Promise.all([carregarSolicitacoes(), carregar()]);
    aviso('Solicitação atualizada.');
  } catch (e) {
    aviso(e.message);
  }
}

/* =============================================
   ABA 3: USUÁRIOS E SENHAS
   ============================================= */
function preencherEmpresasSelects() {
  const opts = dados.clientes.map(c => `<option value="${Number(c.id)}">${esc(c.nome)} (${esc(c.slug || '')})</option>`).join('');
  [['u-empresa', 'Selecione uma empresa'], ['f-empresa', 'Selecione o cliente'], ['aud-empresa', 'Todos os clientes']].forEach(([id, placeholder]) => {
    const sel = $(id);
    if (!sel) return;
    const atual = sel.value;
    sel.innerHTML = `<option value="">${placeholder}</option>` + opts;
    if (atual) sel.value = atual;
  });
}

async function carregarUsuariosEmpresa() {
  const empresa = $('u-empresa').value;
  $('btn-novo-usuario-empresa').disabled = !empresa;
  if (!empresa) {
    $('usuarios-plataforma').innerHTML = '<tr><td colspan="7" style="text-align:center;color:var(--muted);padding:30px">Selecione uma empresa acima para gerenciar seus usuários.</td></tr>';
    return;
  }
  try {
    const d = await api('/api/plataforma/usuarios.php?empresa_id=' + encodeURIComponent(empresa));
    dados.usuariosEmpresa = d.usuarios || [];
    const empObj = dados.clientes.find(c => Number(c.id) === Number(empresa));
    $('usuarios-plataforma').innerHTML = dados.usuariosEmpresa.map(u => `<tr>
      <td><strong>${esc(u.nome)}</strong></td>
      <td><code>${esc(u.login)}</code></td>
      <td><span class="badge ${u.perfil === 'gestor' ? 'soon' : 'info'}">${esc(u.perfil)}</span></td>
      <td>${Number(u.limite_desconto ?? 0)}%</td>
      <td>${dataHoraBR(u.ultimo_login)}</td>
      <td>${u.ativo ? '<span class="badge ok">Ativo</span>' : '<span class="badge off">Inativo</span>'}</td>
      <td>
        <div class="actions">
          ${empObj?.ativo && u.ativo ? `<button type="button" class="btn btn-sm indigo" data-action="acessar-suporte" data-id="${Number(empresa)}" data-usuario="${Number(u.id)}">🛠️ Entrar</button>` : ''}
          <button type="button" class="btn btn-sm outline" data-action="editar-usuario" data-id="${Number(u.id)}" data-empresa="${Number(empresa)}" data-nome="${esc(u.nome)}" data-login="${esc(u.login)}" data-perfil="${esc(u.perfil)}" data-limite="${Number(u.limite_desconto ?? 0)}">✏️ Editar</button>
          <button type="button" class="btn btn-sm outline" data-action="abrir-senha" data-id="${Number(u.id)}" data-nome="${esc(u.nome)}" data-escopo="usuario">🔑 Trocar senha</button>
          <button type="button" class="btn btn-sm outline" data-action="derrubar-sessao-usuario" data-id="${Number(u.id)}">🚪 Derrubar sessão</button>
          <button type="button" class="btn btn-sm ${u.ativo ? 'danger' : 'success'}" data-action="toggle-usuario" data-id="${Number(u.id)}">${u.ativo ? 'Desativar' : 'Ativar'}</button>
        </div>
      </td>
    </tr>`).join('') || '<tr><td colspan="7" style="text-align:center;color:var(--muted);padding:30px">Nenhum usuário nesta empresa. Clique em "+ Novo usuário".</td></tr>';
  } catch (e) {
    aviso(e.message);
  }
}

function abrirModalSenha(id, nome, escopo = 'usuario') {
  $('s-user-id').value = id;
  $('s-escopo').value = escopo;
  $('s-titulo').textContent = escopo === 'operador' ? 'Redefinir senha do operador' : 'Redefinir senha do usuário';
  $('s-user-nome').textContent = nome;
  $('s-nova').value = '';
  $('s-confirma').value = '';
  $('modal-senha').classList.remove('hidden');
}

async function salvarNovaSenha(e) {
  e.preventDefault();
  const id = Number($('s-user-id').value || 0);
  const escopo = $('s-escopo').value;
  const senha = $('s-nova').value;
  const confirma = $('s-confirma').value;
  if (senha !== confirma) return aviso('As senhas não conferem.');
  const endpoint = escopo === 'operador' ? '/api/plataforma/operadores.php' : '/api/plataforma/usuarios.php';
  try {
    await apiPost(endpoint, { acao: 'redefinir_senha', id, senha });
    fecharModais();
    aviso('Senha redefinida e sessões anteriores encerradas.');
  } catch (err) {
    aviso(err.message);
  }
}

function abrirModalUsuario(empresaId, usuario = null) {
  if (!empresaId) return aviso('Selecione uma empresa primeiro.');
  $('nu-id').value = usuario ? String(usuario.id) : '';
  $('nu-empresa-id').value = String(empresaId);
  $('nu-titulo').textContent = usuario ? `Editar usuário · ${usuario.nome}` : 'Novo usuário do cliente';
  $('nu-nome').value = usuario ? usuario.nome : '';
  $('nu-login').value = usuario ? usuario.login : '';
  $('nu-perfil').value = usuario ? usuario.perfil : 'gestor';
  $('nu-limite').value = usuario ? String(usuario.limite) : '100';
  $('nu-senha').value = usuario ? '' : gerarSenhaForte();
  $('nu-senha').required = !usuario;
  $('nu-bloco-senha').classList.toggle('hidden', Boolean(usuario));
  $('modal-novo-usuario').classList.remove('hidden');
}

async function salvarUsuarioEmpresa(e) {
  e.preventDefault();
  const id = Number($('nu-id').value || 0);
  const payload = {
    acao: id > 0 ? 'editar' : 'criar',
    id,
    empresa_id: Number($('nu-empresa-id').value),
    nome: $('nu-nome').value.trim(),
    login: $('nu-login').value.trim(),
    perfil: $('nu-perfil').value,
    limite_desconto: Number($('nu-limite').value || 0),
  };
  if (id === 0) payload.senha = $('nu-senha').value;
  try {
    await apiPost('/api/plataforma/usuarios.php', payload);
    fecharModais();
    await carregar();
    aviso(id > 0 ? 'Usuário atualizado.' : 'Usuário criado com sucesso.');
  } catch (err) {
    aviso(err.message);
  }
}

async function toggleUsuarioEmpresa(id) {
  try {
    await apiPost('/api/plataforma/usuarios.php', { acao: 'toggle', id: Number(id) });
    await carregar();
    aviso('Status do usuário atualizado.');
  } catch (err) {
    aviso(err.message);
  }
}

async function derrubarSessaoUsuario(id) {
  try {
    await apiPost('/api/plataforma/usuarios.php', { acao: 'encerrar_sessao', id: Number(id) });
    aviso('Sessão do usuário encerrada.');
  } catch (err) {
    aviso(err.message);
  }
}

/* =============================================
   ABA 4: FATURAS E COBRANÇA
   ============================================= */
async function carregarFaturas() {
  try {
    const d = await api('/api/plataforma/faturas.php');
    dados.faturas = d.faturas || [];
    renderFaturas();
  } catch (e) {
    aviso(e.message);
  }
}

function renderFaturas() {
  const todas = dados.faturas || [];
  const atrasadas = todas.filter(f => f.status_efetivo === 'atrasado').length;
  $('faturas-count').textContent = String(atrasadas);

  const q = ($('filtro-faturas-busca')?.value || '').trim().toLowerCase();
  const st = $('filtro-faturas-status')?.value || 'todos';
  const lista = todas.filter(f => {
    if (st !== 'todos' && f.status_efetivo !== st) return false;
    if (q && !`${f.empresa_nome || ''} ${f.competencia || ''}`.toLowerCase().includes(q)) return false;
    return true;
  });

  $('faturas-lista').innerHTML = lista.map(f =>
    renderLinhaFatura(f, f.empresa_nome, f.empresa_telefone, true)
  ).join('') || '<tr><td colspan="7" style="text-align:center;color:var(--muted);padding:32px">Nenhuma fatura encontrada.</td></tr>';
}

async function gerarFaturasMes() {
  const mesPadrao = new Date().toISOString().slice(0, 7);
  const comp = prompt('Gerar faturas mensais para qual competência (AAAA-MM)?\n(O vencimento respeitará o dia configurado em cada cliente ativo)', mesPadrao);
  if (!comp) return;
  try {
    const d = await apiPost('/api/plataforma/faturas.php', { acao: 'gerar_mes', competencia: comp.trim() });
    await carregar();
    aviso(`${d.criadas} fatura(s) gerada(s) para ${comp}.`);
  } catch (e) {
    aviso(e.message);
  }
}

function abrirModalFatura(empresaId = 0, fatura = null) {
  preencherEmpresasSelects();
  $('f-id').value = fatura ? String(fatura.id) : '';
  $('f-titulo').textContent = fatura ? `Editar fatura #${fatura.id}` : 'Nova fatura';
  $('f-bloco-empresa').classList.toggle('hidden', Boolean(fatura));
  $('f-empresa').required = !fatura;
  if (empresaId) $('f-empresa').value = String(empresaId);
  const c = dados.clientes.find(x => Number(x.id) === Number($('f-empresa').value));
  $('f-competencia').value = fatura ? fatura.comp : new Date().toISOString().slice(0, 7);
  $('f-valor').value = fatura ? fatura.valor : (c && c.valor_mensal > 0 ? c.valor_mensal : '');
  $('f-vencimento').value = fatura ? fatura.venc : new Date().toISOString().slice(0, 10);
  $('f-obs').value = fatura ? fatura.obs : '';
  $('modal-fatura').classList.remove('hidden');
}

async function salvarFatura(e) {
  e.preventDefault();
  const id = Number($('f-id').value || 0);
  const payload = {
    acao: id > 0 ? 'editar' : 'criar',
    id,
    empresa_id: Number($('f-empresa').value),
    competencia: $('f-competencia').value.trim(),
    valor: Number($('f-valor').value || 0),
    vencimento: $('f-vencimento').value,
    observacoes: $('f-obs').value.trim(),
  };
  try {
    await apiPost('/api/plataforma/faturas.php', payload);
    fecharModais();
    await carregar();
    aviso(id > 0 ? 'Fatura atualizada.' : 'Fatura registrada.');
  } catch (err) {
    aviso(err.message);
  }
}

function abrirModalPagarFatura(id, resumo) {
  $('pf-id').value = String(id);
  $('pf-resumo').textContent = resumo;
  $('pf-forma').value = 'PIX';
  $('modal-pagar-fatura').classList.remove('hidden');
}

async function confirmarPagamentoFatura(e) {
  e.preventDefault();
  try {
    await apiPost('/api/plataforma/faturas.php', {
      acao: 'status',
      id: Number($('pf-id').value),
      status: 'pago',
      forma_pagamento: $('pf-forma').value,
    });
    fecharModais();
    await carregar();
    aviso('Pagamento registrado com sucesso!');
  } catch (err) {
    aviso(err.message);
  }
}

async function atualizarStatusFatura(id, status) {
  try {
    await apiPost('/api/plataforma/faturas.php', { acao: 'status', id: Number(id), status });
    await carregar();
    aviso('Status da fatura atualizado.');
  } catch (err) {
    aviso(err.message);
  }
}

async function excluirFatura(id) {
  if (!confirm('Excluir permanentemente esta fatura não paga?')) return;
  try {
    await apiPost('/api/plataforma/faturas.php', { acao: 'excluir', id: Number(id) });
    await carregar();
    aviso('Fatura excluída.');
  } catch (err) {
    aviso(err.message);
  }
}

/* =============================================
   ABA 5: EQUIPE DA PLATAFORMA (OPERADORES)
   ============================================= */
async function carregarOperadores() {
  try {
    const d = await api('/api/plataforma/operadores.php');
    dados.operadores = d.operadores || [];
    dados.euOperadorId = Number(d.eu || 0);
    $('operadores-lista').innerHTML = dados.operadores.map(o => `<tr>
      <td><strong>${esc(o.nome)}</strong> ${o.id === dados.euOperadorId ? '<span class="badge info">Você</span>' : ''}</td>
      <td><code>${esc(o.login)}</code></td>
      <td>${o.ativo ? '<span class="badge ok">Ativo</span>' : '<span class="badge off">Inativo</span>'}</td>
      <td>${dataHoraBR(o.ultimo_login)}</td>
      <td>${dataBR(o.criado_em)}</td>
      <td>
        <div class="actions">
          <button type="button" class="btn btn-sm outline" data-action="abrir-senha" data-id="${o.id}" data-nome="${esc(o.nome)}" data-escopo="operador">🔑 Redefinir senha</button>
          ${o.id !== dados.euOperadorId ? `<button type="button" class="btn btn-sm ${o.ativo ? 'danger' : 'success'}" data-action="toggle-operador" data-id="${o.id}">${o.ativo ? 'Desativar' : 'Ativar'}</button>` : ''}
        </div>
      </td>
    </tr>`).join('');
  } catch (err) {
    aviso(err.message);
  }
}

async function salvarNovoOperador(e) {
  e.preventDefault();
  try {
    await apiPost('/api/plataforma/operadores.php', {
      acao: 'criar',
      nome: $('op-nome').value.trim(),
      login: $('op-login').value.trim(),
      senha: $('op-senha').value,
    });
    fecharModais();
    await carregarOperadores();
    aviso('Operador criado com sucesso.');
  } catch (err) {
    aviso(err.message);
  }
}

async function salvarMinhaSenha(e) {
  e.preventDefault();
  try {
    const d = await apiPost('/api/plataforma/operadores.php', {
      acao: 'minha_senha',
      senha_atual: $('ms-atual').value,
      nova_senha: $('ms-nova').value,
    });
    fecharModais();
    aviso(d.mensagem || 'Senha atualizada.');
  } catch (err) {
    aviso(err.message);
  }
}

/* =============================================
   ABA 6: AUDITORIA DA PLATAFORMA
   ============================================= */
async function carregarAuditoria() {
  const emp = $('aud-empresa')?.value || '';
  const acao = ($('aud-acao')?.value || '').trim();
  const qs = new URLSearchParams();
  if (emp) qs.set('empresa_id', emp);
  if (acao) qs.set('acao', acao);
  try {
    const d = await api('/api/plataforma/eventos.php?' + qs.toString());
    dados.eventos = d.eventos || [];
    $('auditoria-lista').innerHTML = dados.eventos.map(e => `<tr>
      <td>${dataHoraBR(e.criado_em)}</td>
      <td><strong>${esc(e.operador_nome || 'Sistema')}</strong></td>
      <td><span class="badge info">${esc(e.acao)}</span></td>
      <td>${e.empresa_nome ? `<button type="button" class="client-link" data-action="controlar-cliente" data-id="${Number(e.empresa_id)}">${esc(e.empresa_nome)}</button>` : '<span style="color:var(--muted)">Plataforma</span>'}</td>
      <td><code style="font-size:11.5px;color:var(--muted)">${esc(typeof e.detalhes === 'string' ? e.detalhes : JSON.stringify(e.detalhes || {}))}</code></td>
    </tr>`).join('') || '<tr><td colspan="5" style="text-align:center;color:var(--muted);padding:30px">Nenhum evento encontrado.</td></tr>';
  } catch (err) {
    aviso(err.message);
  }
}

/* =============================================
   NAVEGAÇÃO, MODAIS E DELEGAÇÃO DE EVENTOS
   ============================================= */
function ativarAba(nome) {
  dados.abaAtual = nome;
  ['clientes', 'solicitacoes', 'usuarios', 'faturas', 'equipe', 'auditoria'].forEach(x => {
    $('aba-' + x)?.classList.toggle('hidden', x !== nome);
    $('tab-btn-' + x)?.classList.toggle('active', x === nome);
  });
  if (nome === 'solicitacoes') carregarSolicitacoes();
  if (nome === 'usuarios') { preencherEmpresasSelects(); if ($('u-empresa').value) carregarUsuariosEmpresa(); }
  if (nome === 'faturas') carregarFaturas();
  if (nome === 'equipe') carregarOperadores();
  if (nome === 'auditoria') { preencherEmpresasSelects(); carregarAuditoria(); }
}

function fecharModais() {
  ['modal-cliente', 'modal-suspender', 'modal-senha', 'modal-novo-usuario', 'modal-fatura', 'modal-pagar-fatura', 'modal-operador', 'modal-minha-senha'].forEach(id => {
    $(id)?.classList.add('hidden');
  });
}

async function sair() {
  try { await apiPost('/api/plataforma/logout.php', {}); } catch (e) {}
  location.href = '/';
}

document.addEventListener('click', async ev => {
  const tabBtn = ev.target.closest('[data-tab]');
  if (tabBtn) {
    ativarAba(tabBtn.dataset.tab);
    return;
  }
  const dtabBtn = ev.target.closest('[data-dtab]');
  if (dtabBtn && dados.detalhe) {
    dados.abaDetalhe = dtabBtn.dataset.dtab;
    renderDrawerCliente();
    return;
  }
  if (ev.target.id === 'drawer-cliente') {
    fecharDrawerCliente();
    return;
  }

  const btn = ev.target.closest('[data-action]');
  if (!btn) return;
  const action = btn.dataset.action;

  if (action === 'filtrar-kpi') {
    ativarAba('clientes');
    $('filtro-status').value = btn.dataset.filtro || 'todos';
    renderTabela();
  } else if (action === 'ir-solicitacoes') {
    $('filtro-solicitacoes').value = 'pendente';
    ativarAba('solicitacoes');
  } else if (action === 'copiar-link') {
    const slug = btn.dataset.slug || '';
    copiarTexto(`${location.origin}/?empresa=${encodeURIComponent(slug)}`, 'Link de login copiado');
  } else if (action === 'gerar-senha') {
    const pwd = gerarSenhaForte();
    const target = $(btn.dataset.target);
    if (target) target.value = pwd;
    if (btn.dataset.mirror && $(btn.dataset.mirror)) $(btn.dataset.mirror).value = pwd;
    copiarTexto(pwd, 'Senha forte gerada e copiada');
  } else if (action === 'controlar-cliente') {
    abrirControleCliente(btn.dataset.id, 'visao');
  } else if (action === 'fechar-drawer') {
    fecharDrawerCliente();
  } else if (action === 'editar-cliente') {
    editarCliente(btn.dataset.id);
  } else if (action === 'abrir-suspender') {
    abrirModalSuspender(btn.dataset.id);
  } else if (action === 'reativar-cliente') {
    await reativarCliente(btn.dataset.id);
  } else if (action === 'acessar-suporte') {
    await acessarModoSuporte(btn.dataset.id, btn.dataset.usuario || 0);
  } else if (action === 'encerrar-sessoes-cliente') {
    if (!confirm('Encerrar imediatamente todas as sessões abertas dos usuários deste cliente?')) return;
    try {
      const r = await apiPost('/api/plataforma/cliente.php', { acao: 'encerrar_sessoes', empresa_id: Number(btn.dataset.id) });
      await recarregarDetalheAtual();
      aviso(r.mensagem || 'Sessões encerradas.');
    } catch (e) { aviso(e.message); }
  } else if (action === 'renovar-contrato') {
    const meses = Number(btn.dataset.meses || 12);
    try {
      const r = await apiPost('/api/plataforma/cliente.php', { acao: 'renovar_contrato', empresa_id: Number(btn.dataset.id), meses });
      await carregar();
      aviso(`Contrato renovado (+${meses}m). Novo vencimento: ${dataBR(r.contrato_vencimento)}`);
    } catch (e) { aviso(e.message); }
  } else if (action === 'limpar-aviso-cliente') {
    try {
      await apiPost('/api/plataforma/cliente.php', { acao: 'aviso', empresa_id: Number(btn.dataset.id), aviso_cliente: '' });
      await carregar();
      aviso('Comunicado removido do BOX do cliente.');
    } catch (e) { aviso(e.message); }
  } else if (action === 'preset-plano-drawer') {
    const p = PLANO_PRESETS[btn.dataset.plano];
    if (!p) return;
    $('pl-plano').value = btn.dataset.plano;
    $('pl-valor').value = p.valor.toFixed(2);
    $('pl-lim-usuarios').value = String(p.usuarios);
    $('pl-lim-produtos').value = String(p.produtos);
    $('pl-rec-wa').checked = Boolean(p.whatsapp);
    $('pl-rec-imp').checked = Boolean(p.importacao);
    aviso(`Preset ${btn.dataset.plano} carregado — clique em Salvar configurações do plano.`);
  } else if (action === 'novo-usuario-cliente') {
    abrirModalUsuario(Number(btn.dataset.empresa), null);
  } else if (action === 'editar-usuario') {
    abrirModalUsuario(Number(btn.dataset.empresa), {
      id: Number(btn.dataset.id),
      nome: btn.dataset.nome || '',
      login: btn.dataset.login || '',
      perfil: btn.dataset.perfil || 'funcionario',
      limite: Number(btn.dataset.limite || 0),
    });
  } else if (action === 'abrir-senha') {
    abrirModalSenha(btn.dataset.id, btn.dataset.nome || 'Conta', btn.dataset.escopo || 'usuario');
  } else if (action === 'toggle-usuario') {
    await toggleUsuarioEmpresa(btn.dataset.id);
  } else if (action === 'derrubar-sessao-usuario') {
    await derrubarSessaoUsuario(btn.dataset.id);
  } else if (action === 'nova-fatura-cliente') {
    abrirModalFatura(Number(btn.dataset.empresa), null);
  } else if (action === 'editar-fatura') {
    abrirModalFatura(0, {
      id: Number(btn.dataset.id),
      comp: btn.dataset.comp || '',
      valor: btn.dataset.valor || '',
      venc: btn.dataset.venc || '',
      obs: btn.dataset.obs || '',
    });
  } else if (action === 'abrir-pagar-fatura') {
    abrirModalPagarFatura(btn.dataset.id, btn.dataset.resumo || '');
  } else if (action === 'status-fatura') {
    await atualizarStatusFatura(btn.dataset.id, btn.dataset.status);
  } else if (action === 'excluir-fatura') {
    await excluirFatura(btn.dataset.id);
  } else if (action === 'fixar-nota') {
    try {
      await apiPost('/api/plataforma/cliente.php', { acao: 'fixar_nota', id: Number(btn.dataset.id) });
      await recarregarDetalheAtual();
    } catch (e) { aviso(e.message); }
  } else if (action === 'excluir-nota') {
    if (!confirm('Excluir esta anotação interna?')) return;
    try {
      await apiPost('/api/plataforma/cliente.php', { acao: 'excluir_nota', id: Number(btn.dataset.id) });
      await carregar();
      aviso('Nota excluída.');
    } catch (e) { aviso(e.message); }
  } else if (action === 'excluir-cliente') {
    const slug = btn.dataset.slug || '';
    const digitado = prompt(`ATENÇÃO: Esta ação é irreversível.\nDigite exatamente o código do cliente (${slug}) para excluir permanentemente:`);
    if (digitado === null) return;
    try {
      await apiPost('/api/plataforma/cliente.php', { acao: 'excluir', empresa_id: Number(btn.dataset.id), confirmacao: digitado.trim() });
      fecharDrawerCliente();
      await carregar();
      aviso('Cliente excluído permanentemente.');
    } catch (e) { aviso(e.message); }
  } else if (action === 'preparar-solicitacao') {
    prepararCadastroSolicitante(btn.dataset.id);
  } else if (action === 'status-solicitacao') {
    await atualizarSolicitacao(btn.dataset.id, btn.dataset.status);
  } else if (action === 'toggle-operador') {
    try {
      await apiPost('/api/plataforma/operadores.php', { acao: 'toggle', id: Number(btn.dataset.id) });
      await carregarOperadores();
      aviso('Status do operador atualizado.');
    } catch (e) { aviso(e.message); }
  }
});

// Submissões de formulários renderizados dinamicamente dentro do Drawer 360°
document.addEventListener('submit', async ev => {
  if (ev.target.id === 'form-aviso-cliente') {
    ev.preventDefault();
    try {
      await apiPost('/api/plataforma/cliente.php', {
        acao: 'aviso',
        empresa_id: Number($('av-empresa-id').value),
        aviso_cliente: $('av-texto').value.trim(),
      });
      await carregar();
      aviso('Comunicado atualizado no BOX do cliente.');
    } catch (e) { aviso(e.message); }
  } else if (ev.target.id === 'form-plano-cliente') {
    ev.preventDefault();
    try {
      await apiPost('/api/plataforma/cliente.php', {
        acao: 'plano',
        empresa_id: Number($('pl-empresa-id').value),
        plano: $('pl-plano').value,
        valor_mensal: Number($('pl-valor').value || 0),
        dia_vencimento: Number($('pl-dia').value || 10),
        limite_usuarios: Number($('pl-lim-usuarios').value || 0),
        limite_produtos: Number($('pl-lim-produtos').value || 0),
        recurso_whatsapp: $('pl-rec-wa').checked ? 1 : 0,
        recurso_importacao: $('pl-rec-imp').checked ? 1 : 0,
        exigir_caixa_aberto: $('pl-caixa').checked ? 1 : 0,
      });
      await carregar();
      aviso('Plano, limites e módulos do cliente atualizados!');
    } catch (e) { aviso(e.message); }
  } else if (ev.target.id === 'form-nota-cliente') {
    ev.preventDefault();
    try {
      await apiPost('/api/plataforma/cliente.php', {
        acao: 'nota',
        empresa_id: Number($('nt-empresa-id').value),
        texto: $('nt-texto').value.trim(),
        fixada: $('nt-fixada').checked ? 1 : 0,
      });
      await carregar();
      aviso('Anotação registrada.');
    } catch (e) { aviso(e.message); }
  }
});

document.addEventListener('DOMContentLoaded', () => {
  $('form-login-plataforma').addEventListener('submit', entrar);
  $('btn-sair').addEventListener('click', sair);
  $('btn-atualizar-tudo').addEventListener('click', async () => { await carregar(); aviso('Dados atualizados.'); });
  $('btn-minha-senha').addEventListener('click', () => {
    $('ms-atual').value = '';
    $('ms-nova').value = '';
    $('modal-minha-senha').classList.remove('hidden');
  });
  $('btn-novo-cliente').addEventListener('click', novoCliente);
  $('btn-exportar-clientes').addEventListener('click', exportarClientesCSV);
  $('btn-suspender-inadimplentes').addEventListener('click', suspenderInadimplentesLote);

  $('filtro').addEventListener('input', renderTabela);
  $('filtro-status').addEventListener('change', renderTabela);
  $('filtro-plano').addEventListener('change', renderTabela);
  $('btn-limpar-filtros').addEventListener('click', () => {
    $('filtro').value = '';
    $('filtro-status').value = 'todos';
    $('filtro-plano').value = 'todos';
    renderTabela();
  });

  $('c-plano').addEventListener('change', ev => {
    if (!Number($('c-id').value || 0)) aplicarPresetPlanoNoModal(ev.target.value);
  });
  $('susp-motivo-preset').addEventListener('change', ev => {
    if (ev.target.value) $('susp-motivo').value = ev.target.value;
  });
  $('f-empresa').addEventListener('change', ev => {
    if (!$('f-id').value) {
      const c = dados.clientes.find(x => Number(x.id) === Number(ev.target.value));
      if (c && c.valor_mensal > 0) $('f-valor').value = c.valor_mensal;
    }
  });

  $('form-cliente').addEventListener('submit', salvarCliente);
  $('form-suspender').addEventListener('submit', confirmarSuspensao);
  $('form-senha').addEventListener('submit', salvarNovaSenha);
  $('form-novo-usuario').addEventListener('submit', salvarUsuarioEmpresa);
  $('form-fatura').addEventListener('submit', salvarFatura);
  $('form-pagar-fatura').addEventListener('submit', confirmarPagamentoFatura);
  $('form-operador').addEventListener('submit', salvarNovoOperador);
  $('form-minha-senha').addEventListener('submit', salvarMinhaSenha);

  $('u-empresa').addEventListener('change', carregarUsuariosEmpresa);
  $('btn-novo-usuario-empresa').addEventListener('click', () => abrirModalUsuario(Number($('u-empresa').value), null));
  $('filtro-solicitacoes').addEventListener('change', renderSolicitacoes);
  $('btn-atualizar-solicitacoes').addEventListener('click', carregarSolicitacoes);
  $('btn-gerar-faturas').addEventListener('click', gerarFaturasMes);
  $('btn-nova-fatura').addEventListener('click', () => abrirModalFatura(0, null));
  $('filtro-faturas-busca').addEventListener('input', renderFaturas);
  $('filtro-faturas-status').addEventListener('change', renderFaturas);
  $('btn-novo-operador').addEventListener('click', () => {
    $('op-nome').value = '';
    $('op-login').value = '';
    $('op-senha').value = gerarSenhaForte();
    $('modal-operador').classList.remove('hidden');
  });
  $('btn-filtrar-auditoria').addEventListener('click', carregarAuditoria);

  document.querySelectorAll('[data-close-modal]').forEach(b => b.addEventListener('click', fecharModais));
  document.querySelectorAll('.modal-backdrop').forEach(el => {
    el.addEventListener('click', ev => { if (ev.target === el) fecharModais(); });
  });
  document.addEventListener('keydown', e => {
    if (e.key === 'Escape') {
      const temModalAberto = Array.from(document.querySelectorAll('.modal-backdrop')).some(el => !el.classList.contains('hidden'));
      if (temModalAberto) fecharModais();
      else fecharDrawerCliente();
    }
  });

  iniciar();
});
