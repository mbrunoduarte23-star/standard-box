'use strict';

let dados = {
  clientes: [],
  metricas: {},
  solicitacoes: [],
  faturas: [],
  operador: null,
  csrfToken: '',
  abaAtual: 'clientes',
};

const $ = id => document.getElementById(id);

function esc(v) {
  return String(v ?? '').replace(/[&<>"']/g, c => ({
    '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'
  }[c]));
}

function moeda(v) {
  return Number(v || 0).toLocaleString('pt-BR', { style: 'currency', currency: 'BRL' });
}

function dataBR(v) {
  return v ? new Date(`${String(v).slice(0, 10)}T12:00:00`).toLocaleDateString('pt-BR') : '—';
}

let toastTimer = null;
function aviso(msg) {
  const el = $('toast');
  el.textContent = msg;
  el.classList.add('show');
  clearTimeout(toastTimer);
  toastTimer = setTimeout(() => el.classList.remove('show'), 3800);
}

async function api(url, opt = {}) {
  const headers = { ...(opt.headers || {}) };
  const method = (opt.method || 'GET').toUpperCase();
  if (method !== 'GET' && method !== 'HEAD' && dados.csrfToken) {
    headers['X-CSRF-Token'] = dados.csrfToken;
  }
  const r = await fetch(url, { credentials: 'include', ...opt, headers });
  const d = await r.json().catch(() => ({}));
  if (!r.ok || d.ok === false) {
    throw new Error(d.mensagem || 'Falha na comunicação com o servidor.');
  }
  if (d.csrf_token) dados.csrfToken = d.csrf_token;
  return d;
}

async function entrar(e) {
  e.preventDefault();
  $('login-msg').innerHTML = '';
  try {
    const d = await api('/api/plataforma/login.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ login: $('login-user').value.trim(), senha: $('login-pass').value }),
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
  renderMetricas();
  renderTabela();
  preencherEmpresasSelects();
  await Promise.all([carregarSolicitacoes(), carregarFaturas()]);
}

function renderMetricas() {
  const m = dados.metricas;
  $('metrics').innerHTML = [
    ['Clientes cadastrados', m.clientes_total ?? 0],
    ['Clientes ativos', m.clientes_ativos ?? 0],
    ['Contratos vencem em 30d', m.contratos_vencendo ?? 0],
    ['Inadimplentes', m.clientes_inadimplentes ?? 0],
    ['MRR contratado', moeda(m.mrr)],
    ['Vendas clientes · 30d', moeda(m.vendas_30d)],
  ].map(x => `<div class="metric"><span>${esc(x[0])}</span><b>${esc(x[1])}</b></div>`).join('');
}

function renderTabela() {
  const q = ($('filtro').value || '').toLowerCase();
  const lista = dados.clientes.filter(c =>
    String(c.nome || '').toLowerCase().includes(q) || String(c.slug || '').toLowerCase().includes(q)
  );
  $('clientes').innerHTML = lista.map(c => {
    const cs = c.contrato_status;
    const badge = cs === 'vencido'
      ? '<span class="badge off">Vencido</span>'
      : cs === 'vence_em_breve'
        ? '<span class="badge soon">Vence em breve</span>'
        : cs === 'vigente'
          ? '<span class="badge ok">Vigente</span>'
          : '<span class="badge soon">Sem contrato</span>';
    const atrasoBadge = c.faturas_atrasadas > 0
      ? ` <span class="badge off">${c.faturas_atrasadas} fatura(s) atrasada(s)</span>`
      : '';
    return `<tr>
      <td>
        <strong>${esc(c.nome)}</strong><br>
        <code class="slug-pill">${esc(c.slug || '')}</code>
        <small style="color:var(--muted)"> · ${esc(c.email_contato || c.telefone_contato || 'Sem contato')}</small>
      </td>
      <td>${c.ativo ? '<span class="badge ok">Ativo</span>' : '<span class="badge off">Suspenso</span>'}<br>${badge}${atrasoBadge}</td>
      <td>${esc(c.plano || '—')}</td>
      <td>${moeda(c.valor_mensal)}</td>
      <td>${dataBR(c.contrato_vencimento)}</td>
      <td>${Number(c.usuarios_total)} usuários · ${Number(c.produtos_total)} produtos<br><small style="color:var(--muted)">${moeda(c.vendas_30d)} em vendas/30d</small></td>
      <td>${dataBR(c.ultimo_acesso)}</td>
      <td>
        <div class="actions">
          <button type="button" class="btn btn-sm outline" data-action="copiar-link" data-slug="${esc(c.slug || '')}">Link</button>
          <button type="button" class="btn btn-sm outline" data-action="vendedores" data-id="${Number(c.id)}">Vendedores</button>
          <button type="button" class="btn btn-sm outline" data-action="editar-cliente" data-id="${Number(c.id)}">Editar</button>
          <button type="button" class="btn btn-sm ${c.ativo ? 'danger' : 'primary'}" data-action="alternar-cliente" data-id="${Number(c.id)}" data-ativo="${c.ativo ? 0 : 1}">${c.ativo ? 'Suspender' : 'Reativar'}</button>
        </div>
      </td>
    </tr>`;
  }).join('') || '<tr><td colspan="8" style="text-align:center;color:var(--muted);padding:30px">Nenhum cliente encontrado.</td></tr>';
}

function limparFormCliente() {
  ['c-id', 'c-nome', 'c-slug', 'c-email', 'c-telefone', 'c-documento', 'c-valor', 'c-inicio', 'c-vencimento', 'c-obs', 'c-gestor-nome', 'c-gestor-login', 'c-gestor-senha'].forEach(i => {
    const el = $(i);
    if (el) el.value = '';
  });
  $('c-plano').value = 'essencial';
  $('c-ativo').checked = true;
}

function novoCliente() {
  limparFormCliente();
  $('modal-title').textContent = 'Novo cliente';
  $('bloco-gestor-inicial').classList.remove('hidden');
  $('modal-cliente').classList.remove('hidden');
}

function editarCliente(id) {
  const c = dados.clientes.find(x => Number(x.id) === Number(id));
  if (!c) return;
  limparFormCliente();
  $('c-id').value = c.id;
  $('c-nome').value = c.nome || '';
  $('c-slug').value = c.slug || '';
  $('c-email').value = c.email_contato || '';
  $('c-telefone').value = c.telefone_contato || '';
  $('c-documento').value = c.documento || '';
  $('c-plano').value = c.plano || 'essencial';
  $('c-valor').value = c.valor_mensal || 0;
  $('c-inicio').value = String(c.contrato_inicio || '').slice(0, 10);
  $('c-vencimento').value = String(c.contrato_vencimento || '').slice(0, 10);
  $('c-obs').value = c.observacoes || '';
  $('c-ativo').checked = !!c.ativo;
  $('modal-title').textContent = 'Editar cliente';
  $('bloco-gestor-inicial').classList.add('hidden');
  $('modal-cliente').classList.remove('hidden');
}

function fecharModais() {
  ['modal-cliente', 'modal-senha', 'modal-novo-usuario', 'modal-vendedores', 'modal-fatura'].forEach(id => {
    $(id)?.classList.add('hidden');
  });
}

async function salvarCliente(e) {
  e.preventDefault();
  const id = Number($('c-id').value || 0);
  const payload = {
    id,
    nome: $('c-nome').value.trim(),
    slug: $('c-slug').value.trim(),
    email_contato: $('c-email').value.trim(),
    telefone_contato: $('c-telefone').value.trim(),
    documento: $('c-documento').value.trim(),
    plano: $('c-plano').value,
    valor_mensal: Number($('c-valor').value || 0),
    contrato_inicio: $('c-inicio').value,
    contrato_vencimento: $('c-vencimento').value,
    observacoes: $('c-obs').value.trim(),
    ativo: $('c-ativo').checked ? 1 : 0,
  };
  if (id === 0) {
    payload.gestor_nome = $('c-gestor-nome').value.trim();
    payload.gestor_login = $('c-gestor-login').value.trim();
    payload.gestor_senha = $('c-gestor-senha').value;
  }
  try {
    await api('/api/plataforma/clientes.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(payload),
    });
    fecharModais();
    await carregar();
    aviso('Cliente salvo com sucesso.');
  } catch (x) {
    aviso(x.message);
  }
}

async function alternarCliente(id, ativo) {
  const c = dados.clientes.find(x => Number(x.id) === Number(id));
  if (!c) return;
  if (!confirm(`${ativo ? 'Reativar' : 'Suspender'} ${c.nome}?`)) return;
  try {
    await api('/api/plataforma/clientes.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        id: c.id, nome: c.nome, slug: c.slug, ativo,
        email_contato: c.email_contato, telefone_contato: c.telefone_contato,
        documento: c.documento, plano: c.plano, valor_mensal: c.valor_mensal,
        contrato_inicio: c.contrato_inicio, contrato_vencimento: c.contrato_vencimento,
        observacoes: c.observacoes,
      }),
    });
    await carregar();
    aviso(ativo ? 'Cliente reativado.' : 'Cliente suspenso e sessões encerradas.');
  } catch (x) {
    aviso(x.message);
  }
}

async function abrirVendedores(empresaId) {
  try {
    const d = await api(`/api/plataforma/dashboard.php?empresa_id=${encodeURIComponent(empresaId)}`);
    $('vendedores-titulo').textContent = `Desempenho por vendedor · ${d.empresa.nome} (30 dias)`;
    $('vendedores-lista').innerHTML = (d.vendedores || []).map(v => `<tr>
      <td><strong>${esc(v.nome)}</strong><br><small style="color:var(--muted)">${esc(v.login)}</small></td>
      <td><span class="badge ${v.perfil === 'gestor' ? 'soon' : 'ok'}">${esc(v.perfil)}</span></td>
      <td>${v.ativo ? '<span class="badge ok">Ativo</span>' : '<span class="badge off">Inativo</span>'}</td>
      <td>${Number(v.vendas_30d_qtd)}</td>
      <td><strong>${moeda(v.vendas_30d_valor)}</strong></td>
    </tr>`).join('') || '<tr><td colspan="5" style="text-align:center;color:var(--muted);padding:20px">Nenhum usuário cadastrado nesta empresa.</td></tr>';
    $('modal-vendedores').classList.remove('hidden');
  } catch (e) {
    aviso(e.message);
  }
}

function ativarAba(nome) {
  dados.abaAtual = nome;
  ['clientes', 'solicitacoes', 'usuarios', 'faturas'].forEach(x => {
    $('aba-' + x)?.classList.toggle('hidden', x !== nome);
    const btn = $('tab-btn-' + x);
    if (btn) {
      btn.classList.toggle('primary', x === nome);
      btn.classList.toggle('outline', x !== nome);
    }
  });
  if (nome === 'solicitacoes') carregarSolicitacoes();
  if (nome === 'usuarios') preencherEmpresasSelects();
  if (nome === 'faturas') carregarFaturas();
}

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
  const lista = dados.solicitacoes || [];
  const pendentes = lista.filter(x => x.status === 'pendente').length;
  $('solicitacoes-count').textContent = pendentes ? `(${pendentes})` : '';
  $('solicitacoes').innerHTML = lista.map(x => `<tr>
    <td><strong>${esc(x.nome)}</strong><br><small style="color:var(--muted)">${esc(x.email)}</small></td>
    <td>${esc(x.telefone)}</td>
    <td>${esc(x.empresa)}</td>
    <td>${esc(x.cargo)}${Number(x.confirmou_gestor) ? '<br><small style="color:var(--success)">Confirmado</small>' : ''}</td>
    <td>${dataBR(x.criado_em)}</td>
    <td><span class="badge ${x.status === 'pendente' ? 'soon' : x.status === 'atendida' ? 'ok' : 'off'}">${esc(x.status)}</span></td>
    <td>
      <div class="actions">
        <button type="button" class="btn btn-sm primary" data-action="preparar-solicitacao" data-id="${Number(x.id)}">Abrir cadastro</button>
        <button type="button" class="btn btn-sm outline" data-action="status-solicitacao" data-id="${Number(x.id)}" data-status="atendida">Atendida</button>
        <button type="button" class="btn btn-sm outline" data-action="status-solicitacao" data-id="${Number(x.id)}" data-status="arquivada">Arquivar</button>
      </div>
    </td>
  </tr>`).join('') || '<tr><td colspan="7" style="text-align:center;color:var(--muted);padding:30px">Nenhuma solicitação registrada.</td></tr>';
}

function prepararCadastroSolicitante(id) {
  const x = (dados.solicitacoes || []).find(v => Number(v.id) === Number(id));
  if (!x) return;
  ativarAba('clientes');
  novoCliente();
  $('c-nome').value = x.empresa || '';
  $('c-email').value = x.email || '';
  $('c-telefone').value = x.telefone || '';
  $('c-gestor-nome').value = x.nome || '';
  $('c-gestor-login').value = (x.email || '').split('@')[0] || 'admin';
  $('c-obs').value = `Solicitante: ${x.nome} | Cargo: ${x.cargo}`;
  aviso('Dados carregados no cadastro do cliente e do gestor inicial.');
}

async function atualizarSolicitacao(id, status) {
  try {
    await api('/api/plataforma/solicitacoes.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ id: Number(id), status }),
    });
    await carregarSolicitacoes();
    aviso('Solicitação atualizada.');
  } catch (e) {
    aviso(e.message);
  }
}

function preencherEmpresasSelects() {
  const options = '<option value="">Selecione uma empresa</option>' +
    dados.clientes.map(c => `<option value="${Number(c.id)}">${esc(c.nome)} (${esc(c.slug || '')})</option>`).join('');
  ['u-empresa', 'f-empresa'].forEach(selId => {
    const sel = $(selId);
    if (!sel) return;
    const atual = sel.value;
    sel.innerHTML = options;
    if (atual) sel.value = atual;
  });
}

async function carregarUsuariosEmpresa() {
  const empresa = $('u-empresa').value;
  $('btn-novo-usuario-empresa').disabled = !empresa;
  if (!empresa) {
    $('usuarios-plataforma').innerHTML = '<tr><td colspan="6" style="text-align:center;color:var(--muted);padding:30px">Selecione uma empresa.</td></tr>';
    return;
  }
  try {
    const d = await api('/api/plataforma/usuarios.php?empresa_id=' + encodeURIComponent(empresa));
    $('usuarios-plataforma').innerHTML = (d.usuarios || []).map(u => `<tr>
      <td>${esc(u.nome)}</td>
      <td><code>${esc(u.login)}</code></td>
      <td><span class="badge ${u.perfil === 'gestor' ? 'soon' : 'ok'}">${esc(u.perfil)}</span></td>
      <td>${Number(u.limite_desconto ?? 0)}%</td>
      <td>${u.ativo ? '<span class="badge ok">Ativo</span>' : '<span class="badge off">Inativo</span>'}</td>
      <td>
        <div class="actions">
          <button type="button" class="btn btn-sm outline" data-action="abrir-senha" data-id="${Number(u.id)}" data-nome="${esc(u.nome)}">Trocar senha</button>
          <button type="button" class="btn btn-sm ${u.ativo ? 'danger' : 'success'}" data-action="toggle-usuario" data-id="${Number(u.id)}">${u.ativo ? 'Desativar' : 'Ativar'}</button>
        </div>
      </td>
    </tr>`).join('') || '<tr><td colspan="6" style="text-align:center;color:var(--muted);padding:30px">Nenhum usuário nesta empresa. Clique em "+ Novo usuário".</td></tr>';
  } catch (e) {
    aviso(e.message);
  }
}

function abrirModalSenha(id, nome) {
  $('s-user-id').value = id;
  $('s-user-nome').textContent = nome;
  $('s-nova').value = '';
  $('s-confirma').value = '';
  $('modal-senha').classList.remove('hidden');
}

async function salvarNovaSenha(e) {
  e.preventDefault();
  const id = Number($('s-user-id').value || 0);
  const senha = $('s-nova').value;
  const confirma = $('s-confirma').value;
  if (senha !== confirma) {
    aviso('As senhas não conferem.');
    return;
  }
  try {
    await api('/api/plataforma/usuarios.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ acao: 'redefinir_senha', id, senha }),
    });
    fecharModais();
    aviso('Senha redefinida e sessões antigas encerradas.');
  } catch (err) {
    aviso(err.message);
  }
}

function abrirModalNovoUsuario() {
  const empresaId = $('u-empresa').value;
  if (!empresaId) return aviso('Selecione uma empresa primeiro.');
  $('nu-empresa-id').value = empresaId;
  $('nu-nome').value = '';
  $('nu-login').value = '';
  $('nu-perfil').value = 'gestor';
  $('nu-limite').value = '100';
  $('nu-senha').value = '';
  $('modal-novo-usuario').classList.remove('hidden');
}

async function salvarNovoUsuarioEmpresa(e) {
  e.preventDefault();
  try {
    await api('/api/plataforma/usuarios.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        acao: 'criar',
        empresa_id: Number($('nu-empresa-id').value),
        nome: $('nu-nome').value.trim(),
        login: $('nu-login').value.trim(),
        perfil: $('nu-perfil').value,
        limite_desconto: Number($('nu-limite').value || 0),
        senha: $('nu-senha').value,
      }),
    });
    fecharModais();
    await Promise.all([carregarUsuariosEmpresa(), carregar()]);
    aviso('Usuário criado com sucesso.');
  } catch (err) {
    aviso(err.message);
  }
}

async function toggleUsuarioEmpresa(id) {
  try {
    await api('/api/plataforma/usuarios.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ acao: 'toggle', id: Number(id) }),
    });
    await carregarUsuariosEmpresa();
    aviso('Status do usuário atualizado.');
  } catch (err) {
    aviso(err.message);
  }
}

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
  const lista = dados.faturas || [];
  const atrasadas = lista.filter(f => f.status_efetivo === 'atrasado').length;
  $('faturas-count').textContent = atrasadas ? `(${atrasadas})` : '';
  $('faturas-lista').innerHTML = lista.map(f => {
    const st = f.status_efetivo;
    const badge = st === 'pago' ? 'ok' : st === 'atrasado' ? 'off' : st === 'cancelado' ? 'off' : 'soon';
    return `<tr>
      <td><strong>${esc(f.empresa_nome)}</strong><br><small style="color:var(--muted)">${esc(f.plano || '')}</small></td>
      <td>${esc(f.competencia)}</td>
      <td><strong>${moeda(f.valor)}</strong></td>
      <td>${dataBR(f.vencimento)}</td>
      <td><span class="badge ${badge}">${esc(st)}</span></td>
      <td>${f.pago_em ? dataBR(f.pago_em) : '—'}</td>
      <td>
        <div class="actions">
          ${st !== 'pago' ? `<button type="button" class="btn btn-sm success" data-action="status-fatura" data-id="${Number(f.id)}" data-status="pago">Marcar pago</button>` : ''}
          ${st !== 'cancelado' && st !== 'pago' ? `<button type="button" class="btn btn-sm outline" data-action="status-fatura" data-id="${Number(f.id)}" data-status="cancelado">Cancelar</button>` : ''}
        </div>
      </td>
    </tr>`;
  }).join('') || '<tr><td colspan="7" style="text-align:center;color:var(--muted);padding:30px">Nenhuma fatura registrada ainda.</td></tr>';
}

async function gerarFaturasMes() {
  const mesAtual = new Date().toISOString().slice(0, 7);
  if (!confirm(`Gerar mensalidades para clientes ativos na competência ${mesAtual}?`)) return;
  try {
    const d = await api('/api/plataforma/faturas.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ acao: 'gerar_mes', competencia: mesAtual, dia_vencimento: 10 }),
    });
    await carregar();
    aviso(`${d.criadas} fatura(s) gerada(s) para ${mesAtual}.`);
  } catch (e) {
    aviso(e.message);
  }
}

function abrirModalFatura() {
  preencherEmpresasSelects();
  $('f-competencia').value = new Date().toISOString().slice(0, 7);
  $('f-vencimento').value = new Date().toISOString().slice(0, 10);
  $('f-valor').value = '';
  $('f-obs').value = '';
  $('modal-fatura').classList.remove('hidden');
}

async function salvarFatura(e) {
  e.preventDefault();
  try {
    await api('/api/plataforma/faturas.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        acao: 'criar',
        empresa_id: Number($('f-empresa').value),
        competencia: $('f-competencia').value.trim(),
        valor: Number($('f-valor').value || 0),
        vencimento: $('f-vencimento').value,
        observacoes: $('f-obs').value.trim(),
      }),
    });
    fecharModais();
    await carregar();
    aviso('Fatura registrada.');
  } catch (err) {
    aviso(err.message);
  }
}

async function atualizarStatusFatura(id, status) {
  try {
    await api('/api/plataforma/faturas.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ acao: 'status', id: Number(id), status }),
    });
    await carregar();
    aviso('Status da fatura atualizado.');
  } catch (err) {
    aviso(err.message);
  }
}

async function sair() {
  try {
    await api('/api/plataforma/logout.php', { method: 'POST' });
  } catch (e) {}
  location.href = '/';
}

// Delegação segura de eventos (zero inline onclick com strings dinâmicas!)
document.addEventListener('click', ev => {
  const btn = ev.target.closest('[data-action]');
  if (!btn) return;
  const action = btn.dataset.action;
  if (action === 'copiar-link') {
    const slug = btn.dataset.slug || '';
    const link = `${location.origin}/?empresa=${encodeURIComponent(slug)}`;
    navigator.clipboard?.writeText(link).then(() => aviso(`Link copiado: ${link}`)).catch(() => aviso(link));
  } else if (action === 'vendedores') {
    abrirVendedores(btn.dataset.id);
  } else if (action === 'editar-cliente') {
    editarCliente(btn.dataset.id);
  } else if (action === 'alternar-cliente') {
    alternarCliente(btn.dataset.id, Number(btn.dataset.ativo));
  } else if (action === 'preparar-solicitacao') {
    prepararCadastroSolicitante(btn.dataset.id);
  } else if (action === 'status-solicitacao') {
    atualizarSolicitacao(btn.dataset.id, btn.dataset.status);
  } else if (action === 'abrir-senha') {
    abrirModalSenha(btn.dataset.id, btn.dataset.nome || 'Usuário');
  } else if (action === 'toggle-usuario') {
    toggleUsuarioEmpresa(btn.dataset.id);
  } else if (action === 'status-fatura') {
    atualizarStatusFatura(btn.dataset.id, btn.dataset.status);
  }
});

document.addEventListener('DOMContentLoaded', () => {
  $('form-login-plataforma').addEventListener('submit', entrar);
  $('btn-sair').addEventListener('click', sair);
  $('btn-novo-cliente').addEventListener('click', novoCliente);
  $('filtro').addEventListener('input', renderTabela);
  $('form-cliente').addEventListener('submit', salvarCliente);
  $('form-senha').addEventListener('submit', salvarNovaSenha);
  $('form-novo-usuario').addEventListener('submit', salvarNovoUsuarioEmpresa);
  $('form-fatura').addEventListener('submit', salvarFatura);
  $('u-empresa').addEventListener('change', carregarUsuariosEmpresa);
  $('btn-novo-usuario-empresa').addEventListener('click', abrirModalNovoUsuario);
  $('btn-atualizar-solicitacoes').addEventListener('click', carregarSolicitacoes);
  $('btn-gerar-faturas').addEventListener('click', gerarFaturasMes);
  $('btn-nova-fatura').addEventListener('click', abrirModalFatura);

  ['clientes', 'solicitacoes', 'usuarios', 'faturas'].forEach(aba => {
    $('tab-btn-' + aba)?.addEventListener('click', () => ativarAba(aba));
  });
  document.querySelectorAll('[data-close-modal]').forEach(b => b.addEventListener('click', fecharModais));
  document.addEventListener('keydown', e => { if (e.key === 'Escape') fecharModais(); });
  iniciar();
});
