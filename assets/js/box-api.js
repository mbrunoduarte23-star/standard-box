'use strict';

window.BoxAPI = (() => {
  let csrfToken = '';
  let onSessaoExpirada = null;

  function setCsrfToken(token) {
    if (token) csrfToken = String(token);
  }

  function getCsrfToken() {
    return csrfToken;
  }

  function setOnSessaoExpirada(fn) {
    onSessaoExpirada = typeof fn === 'function' ? fn : null;
  }

  async function request(url, opt = {}) {
    const method = (opt.method || 'GET').toUpperCase();
    const headers = { ...(opt.headers || {}) };
    if (method !== 'GET' && method !== 'HEAD' && csrfToken) {
      headers['X-CSRF-Token'] = csrfToken;
    }
    const resp = await fetch(url, { credentials: 'include', ...opt, headers });
    const data = await resp.json().catch(() => ({}));
    if (resp.status === 401 && !opt.ignorar401 && onSessaoExpirada) {
      onSessaoExpirada();
    }
    if (data && data.csrf_token) {
      setCsrfToken(data.csrf_token);
    }
    if (!resp.ok || data.ok === false) {
      const err = new Error(data.mensagem || 'Não foi possível concluir a operação.');
      err.status = resp.status;
      err.data = data;
      throw err;
    }
    return data;
  }

  function jsonPost(url, body, extra = {}) {
    return request(url, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(body),
      ...extra,
    });
  }

  function jsonPatch(url, body, extra = {}) {
    return request(url, {
      method: 'PATCH',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(body),
      ...extra,
    });
  }

  return {
    setCsrfToken,
    getCsrfToken,
    setOnSessaoExpirada,
    request,
    jsonPost,
    jsonPatch,
    resolverEmpresa: slug => request(`/api/empresas.php?slug=${encodeURIComponent(slug)}`, { ignorar401: true }),
    sessaoPlataforma: () => request('/api/plataforma/sessao.php', { ignorar401: true }),
    sessao: () => request('/api/sessao.php', { ignorar401: true }),
    loginEmpresa: (empresaSlug, login, senha) =>
      jsonPost('/api/login.php', { empresa_slug: empresaSlug, login, senha }, { ignorar401: true }),
    loginPlataforma: (login, senha) =>
      jsonPost('/api/plataforma/login.php', { login, senha }, { ignorar401: true }),
    logout: () => jsonPost('/api/logout.php', {}, { ignorar401: true }).catch(() => ({})),
    sairSuporte: () => jsonPost('/api/suporte-sair.php', {}, { ignorar401: true }),
    solicitarPrimeiroAcesso: dados => jsonPost('/api/primeiro-acesso.php', dados, { ignorar401: true }),

    listarProdutos: empresaId => request(`/api/produtos.php?empresa_id=${encodeURIComponent(empresaId)}`),
    salvarProduto: payload => jsonPost('/api/produtos.php', payload),
    renomearClassificacao: (empresaId, campo, antigo, novo) =>
      jsonPost('/api/produtos.php', { empresa_id: empresaId, acao: 'renomear_classificacao', campo, antigo, novo }),
    removerProduto: (id, empresaId) =>
      request(`/api/produtos.php?id=${encodeURIComponent(id)}&empresa_id=${encodeURIComponent(empresaId)}`, { method: 'DELETE' }),

    enviarImagem: (empresaId, produtoId, arquivo, principal = false, ordem = 0) => {
      const form = new FormData();
      form.append('empresa_id', String(empresaId));
      form.append('produto_id', String(produtoId));
      form.append('imagem', arquivo);
      form.append('principal', principal ? '1' : '0');
      form.append('ordem', String(ordem));
      return request('/api/imagens.php', { method: 'POST', body: form });
    },
    definirImagemPrincipal: (empresaId, imagemId) =>
      jsonPatch('/api/imagens.php', { empresa_id: empresaId, acao: 'principal', id: imagemId }),
    reordenarImagens: (empresaId, produtoId, ordemIds) =>
      jsonPatch('/api/imagens.php', { empresa_id: empresaId, acao: 'reordenar', produto_id: produtoId, ordem_ids: ordemIds }),
    excluirImagem: (imagemId, empresaId) =>
      request(`/api/imagens.php?id=${encodeURIComponent(imagemId)}&empresa_id=${encodeURIComponent(empresaId)}`, { method: 'DELETE' }),

    listarVendas: empresaId => request(`/api/vendas.php?empresa_id=${encodeURIComponent(empresaId)}&limite=2000`),
    criarVenda: payload => jsonPost('/api/vendas.php', payload),
    estornarVenda: (empresaId, vendaId, motivo) =>
      jsonPost('/api/vendas.php', { empresa_id: empresaId, acao: 'estornar', id: vendaId, motivo }),

    listarMovimentacoes: empresaId => request(`/api/movimentacoes.php?empresa_id=${encodeURIComponent(empresaId)}&limite=1000`),
    criarMovimentacao: payload => jsonPost('/api/movimentacoes.php', payload),

    consultarCaixa: empresaId => request(`/api/caixa.php?empresa_id=${encodeURIComponent(empresaId)}`),
    acaoCaixa: payload => jsonPost('/api/caixa.php', payload),

    listarUsuarios: empresaId => request(`/api/usuarios.php?empresa_id=${encodeURIComponent(empresaId)}`),
    salvarUsuario: payload => jsonPost('/api/usuarios.php', payload),
    alternarUsuario: (empresaId, id) => jsonPost('/api/usuarios.php', { empresa_id: empresaId, id, acao: 'toggle' }),

    listarClientes: empresaId => request(`/api/clientes.php?empresa_id=${encodeURIComponent(empresaId)}`),
    salvarCliente: payload => jsonPost('/api/clientes.php', payload),
    removerCliente: (id, empresaId) =>
      request(`/api/clientes.php?id=${encodeURIComponent(id)}&empresa_id=${encodeURIComponent(empresaId)}`, { method: 'DELETE' }),

    importarCatalogo: (empresaId, produtos) =>
      jsonPost('/api/importar.php', { empresa_id: empresaId, produtos }),

    listarWhatsApp: empresaId => request(`/api/whatsapp/atendimentos.php?empresa_id=${encodeURIComponent(empresaId)}`),
    acaoWhatsApp: payload => jsonPost('/api/whatsapp/atendimentos.php', payload),
  };
})();
