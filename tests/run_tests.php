<?php
declare(strict_types=1);

/**
 * Suíte automatizada de testes de segurança, integridade, PDV, SaaS e WhatsApp do StandardBox.
 * Executa contra um servidor PHP embutido real com banco SQLite isolado.
 */

$tmpDir = sys_get_temp_dir() . '/standardbox_test_' . bin2hex(random_bytes(4));
mkdir($tmpDir, 0777, true);
$dbPath = $tmpDir . '/test.sqlite';
$port = random_int(18100, 18999);
$baseUrl = "http://127.0.0.1:{$port}";
$rootDir = realpath(__DIR__ . '/..');

$env = [
    'BOX_DB_DRIVER' => 'sqlite',
    'BOX_DB_PATH' => $dbPath,
    'BOX_PUBLIC_URL' => $baseUrl,
    'BOX_SEED_EMPRESA' => 'Standard',
    'BOX_SEED_LOGIN' => 'admin',
    'BOX_SEED_NOME' => 'Bruno Gestor',
    'BOX_SEED_PASSWORD' => 'BoxAdmin2026!',
    'BOX_PLATFORM_LOGIN' => 'bruno',
    'BOX_PLATFORM_PASSWORD' => 'Plataforma2026!',
    'BOX_PLATFORM_NAME' => 'Bruno Duarte',
    'BOX_PLATFORM_LOGIN_2' => 'talles',
    'BOX_PLATFORM_PASSWORD_2' => 'TallesPlat2026!',
    'BOX_PLATFORM_NAME_2' => 'Talles',
    'BOX_ASSISTENTE_API_KEY' => 'chave-secreta-teste-123',
    'BOX_ASSISTENTE_EMPRESA_ID' => '1',
    'WHATSAPP_VERIFY_TOKEN' => 'verify-teste-wa',
    'WHATSAPP_APP_SECRET' => 'app-secret-teste-wa',
];

function run_cli(string $cmd, array $env): array
{
    $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, array_merge($_ENV, $env));
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($proc);
    return [$code, (string) $stdout, (string) $stderr];
}

function assert_true(bool $cond, string $msg): void
{
    if (!$cond) {
        fwrite(STDERR, "FALHA: {$msg}\n");
        exit(1);
    }
    echo "  [OK] {$msg}\n";
}

class HttpClient
{
    public array $cookies = [];
    public string $csrf = '';

    public function req(string $method, string $url, ?array $json = null, array $extraHeaders = [], bool $sendCsrf = true, ?string $rawBody = null): array
    {
        $headers = $extraHeaders;
        if ($this->cookies) {
            $pairs = [];
            foreach ($this->cookies as $k => $v) {
                $pairs[] = "{$k}={$v}";
            }
            $headers[] = 'Cookie: ' . implode('; ', $pairs);
        }
        if ($sendCsrf && $this->csrf !== '' && !in_array(strtoupper($method), ['GET', 'HEAD'], true)) {
            $headers[] = 'X-CSRF-Token: ' . $this->csrf;
        }
        $content = null;
        if ($rawBody !== null) {
            $content = $rawBody;
            $headers[] = 'Content-Type: application/json';
        } elseif ($json !== null) {
            $content = json_encode($json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $headers[] = 'Content-Type: application/json';
        }
        $ctx = stream_context_create(['http' => [
            'method' => $method,
            'header' => implode("\r\n", $headers),
            'content' => $content ?? '',
            'ignore_errors' => true,
            'timeout' => 10,
        ]]);
        $body = (string) file_get_contents($url, false, $ctx);
        $respHeaders = $http_response_header ?? [];
        $status = 0;
        if (isset($respHeaders[0]) && preg_match('/^HTTP\/\S+\s+(\d+)/', $respHeaders[0], $m)) {
            $status = (int) $m[1];
        }
        foreach ($respHeaders as $h) {
            if (stripos($h, 'Set-Cookie:') === 0) {
                $cookiePart = trim(substr($h, 11));
                $first = explode(';', $cookiePart)[0];
                if (str_contains($first, '=')) {
                    [$ck, $cv] = explode('=', $first, 2);
                    if ($cv === '' || stripos($cookiePart, 'max-age=0') !== false) {
                        unset($this->cookies[trim($ck)]);
                    } else {
                        $this->cookies[trim($ck)] = trim($cv);
                    }
                }
            }
        }
        $decoded = json_decode($body, true);
        if (is_array($decoded) && !empty($decoded['csrf_token'])) {
            $this->csrf = (string) $decoded['csrf_token'];
        }
        return ['status' => $status, 'body' => $body, 'json' => is_array($decoded) ? $decoded : null, 'headers' => $respHeaders];
    }
}

echo "1. Inicializando banco e seed CLI...\n";
[$c1, $o1, $e1] = run_cli("php " . escapeshellarg($rootDir . '/database/init.php'), $env);
assert_true($c1 === 0, "database/init.php executado com sucesso ({$e1})");
[$c2, $o2, $e2] = run_cli("php " . escapeshellarg($rootDir . '/database/seed.php'), $env);
assert_true($c2 === 0 && str_contains($o2, 'bruno') && str_contains($o2, 'talles'), "database/seed.php criou empresa e 2 operadores da plataforma");

// Inicia servidor PHP local
$serverCmd = sprintf('php -S 127.0.0.1:%d -t %s', $port, escapeshellarg($rootDir));
$serverProc = proc_open($serverCmd, [1 => ['file', $tmpDir . '/server.out', 'w'], 2 => ['file', $tmpDir . '/server.err', 'w']], $spipes, $rootDir, array_merge($_ENV, $env));

$ready = false;
for ($i = 0; $i < 40; $i++) {
    usleep(100000);
    $probe = @file_get_contents("{$baseUrl}/api/health.php");
    if ($probe && str_contains($probe, '"banco":"ok"')) {
        $ready = true;
        break;
    }
}
assert_true($ready, 'Servidor HTTP local e /api/health.php respondendo 200 OK');

try {
    echo "2. Testes de Segurança...\n";
    $anon = new HttpClient();
    $rInitHttp = $anon->req('GET', "{$baseUrl}/database/init.php");
    assert_true($rInitHttp['status'] === 403, 'database/init.php bloqueia execução via HTTP (403)');
    $rSeedHttp = $anon->req('GET', "{$baseUrl}/database/seed.php");
    assert_true($rSeedHttp['status'] === 403, 'database/seed.php bloqueia execução via HTTP (403)');

    $rEmpList = $anon->req('GET', "{$baseUrl}/api/empresas.php");
    assert_true($rEmpList['status'] === 403, 'api/empresas.php não expõe lista pública de clientes SaaS (403)');
    $rEmpSlug = $anon->req('GET', "{$baseUrl}/api/empresas.php?slug=standard");
    assert_true($rEmpSlug['status'] === 200 && ($rEmpSlug['json']['empresa']['slug'] ?? '') === 'standard', 'api/empresas.php?slug=standard resolve empresa específica');

    // Rate limit sem cookie (força bruta stateless)
    for ($i = 0; $i < 5; $i++) {
        $fresh = new HttpClient();
        $fresh->req('POST', "{$baseUrl}/api/login.php", ['empresa_slug' => 'standard', 'login' => 'bruteuser', 'senha' => 'Errada1234!']);
    }
    $fresh6 = new HttpClient();
    $rLock = $fresh6->req('POST', "{$baseUrl}/api/login.php", ['empresa_slug' => 'standard', 'login' => 'bruteuser', 'senha' => 'Errada1234!']);
    assert_true($rLock['status'] === 429, 'Rate limit DB-backed bloqueia força bruta mesmo sem cookies (429)');

    // Login gestor por slug
    $gestor = new HttpClient();
    $rLogin = $gestor->req('POST', "{$baseUrl}/api/login.php", ['empresa_slug' => 'standard', 'login' => 'admin', 'senha' => 'BoxAdmin2026!']);
    assert_true($rLogin['status'] === 200 && !empty($rLogin['json']['csrf_token']), 'Login gestor por slug + retorno de csrf_token');

    // Rejeição de CSRF ausente
    $rNoCsrf = $gestor->req('POST', "{$baseUrl}/api/produtos.php", ['codigo' => 'CSRF1', 'nome' => 'Bloqueado'], [], false);
    assert_true($rNoCsrf['status'] === 403, 'POST autenticado sem X-CSRF-Token é bloqueado (403)');

    // Rejeição de Origin malicioso
    $rBadOrigin = $gestor->req('POST', "{$baseUrl}/api/produtos.php", ['codigo' => 'ORIG1', 'nome' => 'Bloqueado'], ['Origin: https://evil.example.com']);
    assert_true($rBadOrigin['status'] === 403, 'POST com Origin externo é bloqueado (403)');

    echo "3. Testes de Produtos, Estoque, Caixa, Vendas, Estorno e CRM...\n";
    $rProd = $gestor->req('POST', "{$baseUrl}/api/produtos.php", [
        'codigo' => 'SH01', 'nome' => 'Shampoo Anticaspa 500ml', 'marca' => 'BarberPro', 'categoria' => 'Cabelo',
        'preco_custo' => 15.0, 'preco_venda' => 35.0, 'estoque_atual' => 10, 'estoque_minimo' => 2,
        'lote' => 'LT-2026', 'data_vencimento' => '25/12/2027',
    ]);
    assert_true($rProd['status'] === 201 && (int) $rProd['json']['id'] > 0, 'Criação de produto com data DD/MM/AAAA e estoque inicial');
    $prodId = (int) $rProd['json']['id'];

    $rDup = $gestor->req('POST', "{$baseUrl}/api/produtos.php", ['codigo' => 'SH01', 'nome' => 'Duplicado']);
    assert_true($rDup['status'] === 409, 'Código duplicado retorna 409 (não 500)');

    // Edição sem alterar estoque preserva saldo atual
    $rEdit = $gestor->req('POST', "{$baseUrl}/api/produtos.php", [
        'id' => $prodId, 'codigo' => 'SH01', 'nome' => 'Shampoo Anticaspa 500ml Premium', 'marca' => 'BarberPro',
        'categoria' => 'Cabelo', 'preco_custo' => 15.0, 'preco_venda' => 40.0, 'estoque_atual' => 999,
    ]);
    assert_true($rEdit['status'] === 200 && (float) $rEdit['json']['estoque_atual'] === 10.0, 'Edição de produto sem flag ajustar_estoque não sobrescreve estoque');

    // Criar funcionário e verificar que ele NÃO pode ajustar estoque manualmente
    $rFunc = $gestor->req('POST', "{$baseUrl}/api/usuarios.php", [
        'nome' => 'Vendedor Teste', 'login' => 'vendedor', 'perfil' => 'funcionario', 'limite_desconto' => 10, 'senha' => 'Vendedor2026!',
    ]);
    assert_true($rFunc['status'] === 201, 'Criação de funcionário com senha forte');
    $funcId = (int) $rFunc['json']['usuario']['id'];

    $func = new HttpClient();
    $rFuncLogin = $func->req('POST', "{$baseUrl}/api/login.php", ['empresa_slug' => 'standard', 'login' => 'vendedor', 'senha' => 'Vendedor2026!']);
    assert_true($rFuncLogin['status'] === 200, 'Login de funcionário');
    $rFuncMov = $func->req('POST', "{$baseUrl}/api/movimentacoes.php", ['produto_id' => $prodId, 'tipo' => 'ajuste', 'quantidade' => 0, 'motivo' => 'Tentativa']);
    assert_true($rFuncMov['status'] === 403, 'Funcionário não pode fazer movimentação manual de estoque (403)');

    // Gestor consegue ajustar estoque para 0 e depois repor
    $rZera = $gestor->req('POST', "{$baseUrl}/api/movimentacoes.php", ['produto_id' => $prodId, 'tipo' => 'ajuste', 'quantidade' => 0, 'motivo' => 'Zerando inventário']);
    assert_true($rZera['status'] === 201 && (float) $rZera['json']['estoque_atual'] === 0.0, 'Gestor consegue ajustar estoque para zero');
    $gestor->req('POST', "{$baseUrl}/api/movimentacoes.php", ['produto_id' => $prodId, 'tipo' => 'entrada', 'quantidade' => 10, 'motivo' => 'Reposição']);

    // Caixa + Exigência de caixa aberto + Sangria/Suprimento + Cliente CRM + Venda + Estorno
    $gestor->req('POST', "{$baseUrl}/api/caixa.php", ['acao' => 'configurar', 'exigir_caixa_aberto' => 1]);
    $rVendaFechado = $gestor->req('POST', "{$baseUrl}/api/vendas.php", ['forma_pagamento' => 'Dinheiro', 'itens' => [['produto_id' => $prodId, 'quantidade' => 1]]]);
    assert_true($rVendaFechado['status'] === 409, 'Venda bloqueada quando exigir_caixa_aberto=1 e caixa está fechado (409)');

    $rAbreCx = $gestor->req('POST', "{$baseUrl}/api/caixa.php", ['acao' => 'abrir', 'saldo_inicial' => 100.0]);
    assert_true($rAbreCx['status'] === 201, 'Abertura de caixa com saldo inicial R$ 100');
    $caixaId = (int) $rAbreCx['json']['id'];
    $rSup = $gestor->req('POST', "{$baseUrl}/api/caixa.php", ['acao' => 'suprimento', 'valor' => 50.0, 'motivo' => 'Troco']);
    $rSan = $gestor->req('POST', "{$baseUrl}/api/caixa.php", ['acao' => 'sangria', 'valor' => 20.0, 'motivo' => 'Café']);
    assert_true($rSup['status'] === 201 && $rSan['status'] === 201, 'Suprimento e sangria registrados no caixa');

    $rCli = $gestor->req('POST', "{$baseUrl}/api/clientes.php", ['nome' => 'Carlos Cliente', 'telefone' => '5511988887777']);
    assert_true($rCli['status'] === 201, 'Cadastro de cliente no CRM da loja');
    $cliId = (int) $rCli['json']['id'];

    // Carrinho com item duplicado que estoura estoque deve ser bloqueado (6 + 6 > 10)
    $rVendaEstoura = $gestor->req('POST', "{$baseUrl}/api/vendas.php", [
        'forma_pagamento' => 'Dinheiro',
        'itens' => [['produto_id' => $prodId, 'quantidade' => 6], ['produto_id' => $prodId, 'quantidade' => 6]],
    ]);
    assert_true($rVendaEstoura['status'] === 422, 'Itens duplicados no carrinho somam quantidade corretamente na checagem de estoque');

    $rVenda = $gestor->req('POST', "{$baseUrl}/api/vendas.php", [
        'forma_pagamento' => 'Dinheiro', 'cliente_id' => $cliId, 'desconto' => 0,
        'itens' => [['produto_id' => $prodId, 'quantidade' => 2]],
    ]);
    assert_true($rVenda['status'] === 201 && (float) $rVenda['json']['total_final'] === 80.0 && (int) $rVenda['json']['caixa_id'] === $caixaId, 'Venda registrada e vinculada ao caixa aberto e cliente');
    $vendaId = (int) $rVenda['json']['id'];

    // Conferência de saldo esperado do caixa: 100 + 80 + 50 - 20 = 210
    $rCxInfo = $gestor->req('GET', "{$baseUrl}/api/caixa.php");
    assert_true((float) $rCxInfo['json']['caixa']['saldo_esperado_dinheiro'] === 210.0, 'Saldo esperado na gaveta calculado corretamente (R$ 210,00)');

    // Estorno devolve estoque (8 -> 10) e atualiza status para cancelada
    $rEstorno = $gestor->req('POST', "{$baseUrl}/api/vendas.php", ['acao' => 'estornar', 'id' => $vendaId, 'motivo' => 'Desistência']);
    assert_true($rEstorno['status'] === 200 && ($rEstorno['json']['status'] ?? '') === 'cancelada', 'Estorno de venda executado com sucesso');
    $rProdPosEstorno = $gestor->req('GET', "{$baseUrl}/api/produtos.php?id={$prodId}");
    assert_true((float) $rProdPosEstorno['json']['produtos'][0]['estoque_atual'] === 10.0, 'Estoque restaurado para 10 após estorno');

    $rFechaCx = $gestor->req('POST', "{$baseUrl}/api/caixa.php", ['acao' => 'fechar', 'id' => $caixaId, 'valor_fechamento' => 130.0]);
    assert_true($rFechaCx['status'] === 200 && (float) $rFechaCx['json']['resumo']['diferenca_fechamento'] === 0.0, 'Fechamento de caixa com conferência exata (diferença R$ 0,00)');

    // Importação com data brasileira e número decimal
    $rImp = $gestor->req('POST', "{$baseUrl}/api/importar.php", [
        'produtos' => [
            ['codigo' => 'IMP1', 'nome' => 'Pomada Modeladora P', 'preco_custo' => '12,50', 'preco_venda' => '29.90', 'estoque_atual' => 15, 'data_vencimento' => '31/12/2027'],
            ['codigo' => 'IMP2', 'nome' => 'Data Inválida', 'data_vencimento' => '99/99/2027'],
        ],
    ]);
    assert_true($rImp['status'] === 200 && (int) $rImp['json']['processados'] === 1 && count($rImp['json']['erros']) === 1, 'Importação valida datas BR e reporta linha inválida sem derrubar válidas');

    echo "4. Testes de Plataforma (Onboarding, Suspensão, Reset de Senha e Faturas)...\n";
    $plat = new HttpClient();
    $rPlatLogin = $plat->req('POST', "{$baseUrl}/api/plataforma/login.php", ['login' => 'bruno', 'senha' => 'Plataforma2026!']);
    assert_true($rPlatLogin['status'] === 200, 'Login do operador Bruno na plataforma');

    // Criar novo cliente JÁ com gestor inicial
    $rNovoCli = $plat->req('POST', "{$baseUrl}/api/plataforma/clientes.php", [
        'nome' => 'Barbearia Alpha', 'slug' => 'alpha', 'plano' => 'profissional', 'valor_mensal' => 199.90,
        'ativo' => 1, 'gestor_nome' => 'Alpha Admin', 'gestor_login' => 'alpha_adm', 'gestor_senha' => 'AlphaGestor2026!',
    ]);
    assert_true($rNovoCli['status'] === 201, 'Onboarding completo cria empresa e gestor inicial em transação atômica');
    $alphaId = (int) $rNovoCli['json']['cliente']['id'];

    $alphaClient = new HttpClient();
    $rAlphaLogin = $alphaClient->req('POST', "{$baseUrl}/api/login.php", ['empresa_slug' => 'alpha', 'login' => 'alpha_adm', 'senha' => 'AlphaGestor2026!']);
    assert_true($rAlphaLogin['status'] === 200, 'Novo gestor consegue logar imediatamente pelo slug alpha');

    // Redefinir senha do funcionário pelo painel invalida sessão ativa imediatamente!
    $rReset = $plat->req('POST', "{$baseUrl}/api/plataforma/usuarios.php", ['acao' => 'redefinir_senha', 'id' => $funcId, 'senha' => 'NovaSenha2026!']);
    assert_true($rReset['status'] === 200, 'Plataforma redefiniu senha de usuário');
    $rFuncPosReset = $func->req('GET', "{$baseUrl}/api/sessao.php");
    assert_true($rFuncPosReset['status'] === 401, 'Sessão antiga do usuário foi imediatamente invalidada após troca de senha (401)');

    // Suspender empresa derruba sessão ativa do gestor da empresa imediatamente!
    $rSusp = $plat->req('POST', "{$baseUrl}/api/plataforma/clientes.php", ['id' => $alphaId, 'nome' => 'Barbearia Alpha', 'slug' => 'alpha', 'ativo' => 0]);
    assert_true($rSusp['status'] === 200, 'Empresa Alpha suspensa pelo painel');
    $rAlphaPosSusp = $alphaClient->req('GET', "{$baseUrl}/api/produtos.php");
    assert_true($rAlphaPosSusp['status'] === 401, 'Sessão ativa de empresa suspensa é bloqueada imediatamente (401)');

    // Faturas e dashboard por vendedor
    $rFat = $plat->req('POST', "{$baseUrl}/api/plataforma/faturas.php", ['acao' => 'gerar_mes', 'competencia' => '2026-12']);
    assert_true($rFat['status'] === 200, 'Geração de faturas mensais da plataforma');
    $rVend = $plat->req('GET', "{$baseUrl}/api/plataforma/dashboard.php?empresa_id=1");
    assert_true($rVend['status'] === 200 && is_array($rVend['json']['vendedores']), 'Breakdown de desempenho por vendedor no painel da plataforma');

    echo "5. Testes do Atendente Virtual & Webhook WhatsApp Multi-Tenant...\n";
    // Teste de erro de digitação ("xampu" -> Shampoo), foto e troca de contexto sem travar no produto antigo!
    $rSim1 = $gestor->req('POST', "{$baseUrl}/api/whatsapp/atendimentos.php", ['acao' => 'simular', 'mensagem' => 'voces tem xampu?', 'telefone' => '5511900001111']);
    assert_true($rSim1['status'] === 200 && ($rSim1['json']['tipo'] ?? '') === 'produto_encontrado', 'Busca tolerante a erro de digitação ("xampu" encontrou Shampoo)');

    // Troca de produto no meio da conversa (corrige bug do contexto preso!)
    $rSim2 = $gestor->req('POST', "{$baseUrl}/api/whatsapp/atendimentos.php", ['acao' => 'simular', 'mensagem' => 'e pomada p?', 'telefone' => '5511900001111']);
    assert_true($rSim2['status'] === 200 && str_contains(strtolower((string) ($rSim2['json']['resposta'] ?? '')), 'pomada'), 'Contexto atualiza corretamente quando cliente muda de produto + token curto "P"');

    // Reserva temporária de estoque + handoff
    $rSim3 = $gestor->req('POST', "{$baseUrl}/api/whatsapp/atendimentos.php", ['acao' => 'simular', 'mensagem' => 'quero reservar 2', 'telefone' => '5511900001111']);
    assert_true($rSim3['status'] === 200 && ($rSim3['json']['tipo'] ?? '') === 'reserva_criada' && !empty($rSim3['json']['transferir_humano']), 'Reserva de estoque criada e conversa transferida para vendedor');

    // Webhook HMAC inválido vs válido + pausa em modo aguardando_humano
    $waPayload = json_encode([
        'object' => 'whatsapp_business_account',
        'entry' => [[
            'changes' => [[
                'value' => [
                    'metadata' => ['phone_number_id' => '999888777'],
                    'contacts' => [['wa_id' => '5511900002222', 'profile' => ['name' => 'Cliente WA']]],
                    'messages' => [['id' => 'wamid.test1', 'from' => '5511900002222', 'type' => 'text', 'text' => ['body' => 'tem shampoo?']]],
                ],
            ]],
        ]],
    ]);
    $rBadSig = $anon->req('POST', "{$baseUrl}/api/whatsapp/webhook.php", null, ['X-Hub-Signature-256: sha256=deadbeef'], false, $waPayload);
    assert_true($rBadSig['status'] === 403, 'Webhook WhatsApp rejeita assinatura HMAC inválida (403)');

    $sig = 'sha256=' . hash_hmac('sha256', $waPayload, $env['WHATSAPP_APP_SECRET']);
    $rGoodSig = $anon->req('POST', "{$baseUrl}/api/whatsapp/webhook.php", null, ["X-Hub-Signature-256: {$sig}"], false, $waPayload);
    assert_true($rGoodSig['status'] === 200 && (int) ($rGoodSig['json']['processadas'] ?? 0) === 1, 'Webhook WhatsApp processa mensagem válida com memória persistida (sem loopback)');

    // Idempotência: reenviar mesmo wamid.test1 deve processar 0
    $rReplay = $anon->req('POST', "{$baseUrl}/api/whatsapp/webhook.php", null, ["X-Hub-Signature-256: {$sig}"], false, $waPayload);
    assert_true($rReplay['status'] === 200 && (int) ($rReplay['json']['processadas'] ?? -1) === 0, 'Webhook WhatsApp garante idempotência contra mensagens duplicadas');

    echo "6. Testes da Central 360° de Controle de Clientes, Primeiro Acesso e Modo Suporte...\n";
    // 6.1 Solicitação de primeiro acesso ("Contate o administrador")
    $rSolInvalid = $anon->req('POST', "{$baseUrl}/api/primeiro-acesso.php", [
        'nome' => 'Maria', 'cargo' => 'vendedor', 'telefone' => '11988887777', 'email' => 'maria@beta.com', 'empresa' => 'Loja Beta', 'confirmou_gestor' => true,
    ]);
    assert_true($rSolInvalid['status'] === 422, 'Primeiro acesso rejeita solicitante que não seja gestor (422)');

    $rSolOk = $anon->req('POST', "{$baseUrl}/api/primeiro-acesso.php", [
        'nome' => 'Maria Gestora', 'cargo' => 'gestor', 'telefone' => '(11) 98888-7777',
        'email' => 'maria@beta.com.br', 'empresa' => 'Loja Beta', 'observacoes' => 'Cosméticos, 2 lojas',
        'confirmou_gestor' => true,
    ]);
    assert_true($rSolOk['status'] === 201 && (int) ($rSolOk['json']['protocolo'] ?? 0) > 0, 'Primeiro acesso registra solicitação com protocolo e observações');
    $solId = (int) $rSolOk['json']['protocolo'];

    // Credenciar cliente vinculado à solicitação marca automaticamente como atendida
    $rBeta = $plat->req('POST', "{$baseUrl}/api/plataforma/clientes.php", [
        'nome' => 'Loja Beta', 'slug' => 'beta', 'responsavel_nome' => 'Maria Gestora',
        'email_contato' => 'maria@beta.com.br', 'telefone_contato' => '(11) 98888-7777',
        'plano' => 'essencial', 'valor_mensal' => 149.90, 'dia_vencimento' => 15,
        'limite_usuarios' => 1, 'limite_produtos' => 1, 'recurso_whatsapp' => 0, 'recurso_importacao' => 0,
        'solicitacao_id' => $solId, 'ativo' => 1,
        'gestor_nome' => 'Maria Gestora', 'gestor_login' => 'maria', 'gestor_senha' => 'BetaGestor2026!',
    ]);
    assert_true($rBeta['status'] === 201, 'Credenciamento a partir da solicitação cria cliente com limites e módulos');
    $betaId = (int) $rBeta['json']['cliente']['id'];

    $rSolList = $plat->req('GET', "{$baseUrl}/api/plataforma/solicitacoes.php");
    $solBeta = array_values(array_filter($rSolList['json']['solicitacoes'] ?? [], static fn ($s) => (int) $s['id'] === $solId))[0] ?? null;
    assert_true($solBeta && $solBeta['status'] === 'atendida', 'Solicitação vinculada é marcada como atendida automaticamente');

    // 6.2 Aplicação real de limites do plano e bloqueio de módulos no BOX do cliente
    $betaCli = new HttpClient();
    $rBetaLogin = $betaCli->req('POST', "{$baseUrl}/api/login.php", ['empresa_slug' => 'beta', 'login' => 'maria', 'senha' => 'BetaGestor2026!']);
    assert_true($rBetaLogin['status'] === 200 && (int) ($rBetaLogin['json']['usuario']['recurso_whatsapp'] ?? 1) === 0, 'Login do cliente retorna flags reais do plano');

    $rBetaUser2 = $betaCli->req('POST', "{$baseUrl}/api/usuarios.php", [
        'nome' => 'Extra User', 'login' => 'extra', 'perfil' => 'funcionario', 'limite_desconto' => 5, 'senha' => 'ExtraUser2026!',
    ]);
    assert_true($rBetaUser2['status'] === 403, 'Limite de usuários do plano bloqueia criação acima do contratado (403)');

    $rBetaProd1 = $betaCli->req('POST', "{$baseUrl}/api/produtos.php", ['codigo' => 'B001', 'nome' => 'Produto 1', 'preco_venda' => 25, 'estoque_atual' => 5]);
    assert_true($rBetaProd1['status'] === 200 || $rBetaProd1['status'] === 201, 'Primeiro produto dentro do limite é permitido');
    $rBetaProd2 = $betaCli->req('POST', "{$baseUrl}/api/produtos.php", ['codigo' => 'B002', 'nome' => 'Produto 2', 'preco_venda' => 30, 'estoque_atual' => 5]);
    assert_true($rBetaProd2['status'] === 403, 'Limite de produtos do plano bloqueia segundo produto (403)');

    $rBetaImp = $betaCli->req('POST', "{$baseUrl}/api/importar.php", ['produtos' => [['codigo' => 'BX1', 'nome' => 'Planilha X', 'preco_venda' => 10]]]);
    assert_true($rBetaImp['status'] === 403, 'Módulo de importação desativado no plano retorna 403');

    $rBetaWa = $betaCli->req('POST', "{$baseUrl}/api/whatsapp/atendimentos.php", ['acao' => 'simular', 'mensagem' => 'oi']);
    assert_true($rBetaWa['status'] === 403, 'Módulo WhatsApp desativado no plano retorna 403');

    // Upgrade de plano pela Central 360° libera recursos imediatamente
    $rUpPlano = $plat->req('POST', "{$baseUrl}/api/plataforma/cliente.php", [
        'acao' => 'plano', 'empresa_id' => $betaId, 'plano' => 'premium', 'valor_mensal' => 399.90,
        'dia_vencimento' => 20, 'limite_usuarios' => 0, 'limite_produtos' => 0,
        'recurso_whatsapp' => 1, 'recurso_importacao' => 1, 'exigir_caixa_aberto' => 1,
    ]);
    assert_true($rUpPlano['status'] === 200, 'Upgrade de plano para Premium ilimitado pela Central 360°');
    $rBetaProd2Ok = $betaCli->req('POST', "{$baseUrl}/api/produtos.php", ['codigo' => 'B002', 'nome' => 'Produto 2 Liberado', 'preco_venda' => 30, 'estoque_atual' => 5]);
    assert_true($rBetaProd2Ok['status'] === 200 || $rBetaProd2Ok['status'] === 201, 'Após upgrade no painel, criação de produto é liberada na hora');

    // 6.3 Comunicado no BOX, renovação contratual, notas internas e ficha 360°
    $rAviso = $plat->req('POST', "{$baseUrl}/api/plataforma/cliente.php", ['acao' => 'aviso', 'empresa_id' => $betaId, 'aviso_cliente' => 'Manutenção hoje às 23h']);
    assert_true($rAviso['status'] === 200, 'Publicação de comunicado para o BOX do cliente');
    $rBetaSess = $betaCli->req('GET', "{$baseUrl}/api/sessao.php");
    assert_true(($rBetaSess['json']['usuario']['aviso_cliente'] ?? '') === 'Manutenção hoje às 23h', 'Sessão do cliente recebe comunicado publicado pela plataforma');

    $rRenov = $plat->req('POST', "{$baseUrl}/api/plataforma/cliente.php", ['acao' => 'renovar_contrato', 'empresa_id' => $betaId, 'meses' => 12]);
    assert_true($rRenov['status'] === 200 && !empty($rRenov['json']['contrato_vencimento']), 'Renovação de contrato +12 meses');

    $rNota = $plat->req('POST', "{$baseUrl}/api/plataforma/cliente.php", ['acao' => 'nota', 'empresa_id' => $betaId, 'texto' => 'Cliente pediu treinamento na sexta', 'fixada' => 1]);
    assert_true($rNota['status'] === 201, 'Criação de nota interna fixada no cliente');

    $rFicha = $plat->req('GET', "{$baseUrl}/api/plataforma/cliente.php?id={$betaId}");
    assert_true($rFicha['status'] === 200 && count($rFicha['json']['notas'] ?? []) === 1 && count($rFicha['json']['serie_vendas'] ?? []) === 30, 'Ficha 360° retorna KPIs, série de 30 dias e notas internas');

    // 6.4 Modo Suporte ("Acessar BOX do cliente") auditado + saída sem perder sessão da plataforma
    $supClient = clone $plat;
    $rSup = $supClient->req('POST', "{$baseUrl}/api/plataforma/cliente.php", ['acao' => 'acessar_suporte', 'empresa_id' => $betaId]);
    assert_true($rSup['status'] === 200, 'Operador inicia Modo Suporte no cliente');
    $rSupSess = $supClient->req('GET', "{$baseUrl}/api/sessao.php");
    assert_true($rSupSess['status'] === 200 && ($rSupSess['json']['usuario']['suporte']['operador_nome'] ?? '') === 'Bruno Duarte', 'Sessão no BOX identifica Modo Suporte e nome do operador');
    $rSupSair = $supClient->req('POST', "{$baseUrl}/api/suporte-sair.php", []);
    assert_true($rSupSair['status'] === 200, 'Saída do Modo Suporte executada');
    $rSupPlat = $supClient->req('GET', "{$baseUrl}/api/plataforma/sessao.php");
    assert_true($rSupPlat['status'] === 200 && ($rSupPlat['json']['operador']['login'] ?? '') === 'bruno', 'Operador permanece autenticado no painel após sair do Modo Suporte');

    // 6.5 Faturas (criação, edição, pagamento com forma, bloqueio de exclusão paga, estorno e exclusão)
    $rFatCriar = $plat->req('POST', "{$baseUrl}/api/plataforma/faturas.php", [
        'acao' => 'criar', 'empresa_id' => $betaId, 'competencia' => '2027-01', 'valor' => 399.90, 'vencimento' => '2027-01-20',
    ]);
    assert_true($rFatCriar['status'] === 201, 'Criação de fatura avulsa');
    $faturaId = (int) $rFatCriar['json']['id'];
    $rFatEdit = $plat->req('POST', "{$baseUrl}/api/plataforma/faturas.php", [
        'acao' => 'editar', 'id' => $faturaId, 'competencia' => '2027-01', 'valor' => 359.90, 'vencimento' => '2027-01-22', 'observacoes' => 'Desconto pontualidade',
    ]);
    assert_true($rFatEdit['status'] === 200, 'Edição de fatura');
    $rFatPagar = $plat->req('POST', "{$baseUrl}/api/plataforma/faturas.php", ['acao' => 'status', 'id' => $faturaId, 'status' => 'pago', 'forma_pagamento' => 'PIX']);
    assert_true($rFatPagar['status'] === 200, 'Baixa de fatura com forma de pagamento PIX');
    $rFatDelPago = $plat->req('POST', "{$baseUrl}/api/plataforma/faturas.php", ['acao' => 'excluir', 'id' => $faturaId]);
    assert_true($rFatDelPago['status'] === 409, 'Fatura paga não pode ser excluída diretamente (409)');

    // 6.6 Equipe de operadores & Auditoria da plataforma
    $rOps = $plat->req('GET', "{$baseUrl}/api/plataforma/operadores.php");
    assert_true($rOps['status'] === 200 && count($rOps['json']['operadores'] ?? []) >= 2, 'Listagem de operadores da plataforma');
    $rSelfToggle = $plat->req('POST', "{$baseUrl}/api/plataforma/operadores.php", ['acao' => 'toggle', 'id' => (int) $rOps['json']['eu']]);
    assert_true($rSelfToggle['status'] === 409, 'Operador não pode desativar a própria conta (409)');
    $rEventos = $plat->req('GET', "{$baseUrl}/api/plataforma/eventos.php?empresa_id={$betaId}&acao=SUPORTE");
    assert_true($rEventos['status'] === 200 && count($rEventos['json']['eventos'] ?? []) >= 1, 'Auditoria da plataforma filtra eventos por cliente e ação');

    // 6.7 Suspensão com motivo e exclusão segura exigindo cliente suspenso + confirmação por slug
    $rDelAtivo = $plat->req('POST', "{$baseUrl}/api/plataforma/cliente.php", ['acao' => 'excluir', 'empresa_id' => $betaId, 'confirmacao' => 'beta']);
    assert_true($rDelAtivo['status'] === 409, 'Exclusão bloqueada enquanto cliente está ativo (409)');

    $rSuspMotivo = $plat->req('POST', "{$baseUrl}/api/plataforma/cliente.php", ['acao' => 'suspender', 'empresa_id' => $betaId, 'motivo' => 'Encerramento contratual de teste']);
    assert_true($rSuspMotivo['status'] === 200, 'Suspensão com motivo obrigatório');
    $rBetaLoginSusp = $anon->req('POST', "{$baseUrl}/api/login.php", ['empresa_slug' => 'beta', 'login' => 'maria', 'senha' => 'BetaGestor2026!']);
    assert_true($rBetaLoginSusp['status'] === 403 && str_contains((string) ($rBetaLoginSusp['json']['mensagem'] ?? ''), 'Encerramento contratual'), 'Login de empresa suspensa exibe 403 com o motivo registrado');

    $rDelSlugErrado = $plat->req('POST', "{$baseUrl}/api/plataforma/cliente.php", ['acao' => 'excluir', 'empresa_id' => $betaId, 'confirmacao' => 'errado']);
    assert_true($rDelSlugErrado['status'] === 422, 'Exclusão rejeita slug de confirmação incorreto (422)');
    $rDelOk = $plat->req('POST', "{$baseUrl}/api/plataforma/cliente.php", ['acao' => 'excluir', 'empresa_id' => $betaId, 'confirmacao' => 'beta']);
    assert_true($rDelOk['status'] === 200, 'Exclusão definitiva concluída após suspensão e confirmação por slug');

    echo "\n✅ TODOS OS TESTES PASSARAM COM SUCESSO!\n";
} finally {
    proc_terminate($serverProc);
    proc_close($serverProc);
    @unlink($dbPath);
    @unlink($tmpDir . '/server.out');
    @unlink($tmpDir . '/server.err');
    @rmdir($tmpDir);
}
