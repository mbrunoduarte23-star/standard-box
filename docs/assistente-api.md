# API do assistente virtual

A primeira integração do assistente será somente de consulta. A API não expõe custo, usuários, vendas ou funções administrativas.

## Endpoint

```text
GET /api/assistente/produtos.php?q=nome-do-produto
GET /api/assistente/produtos.php?codigo=COD-001
```

A autenticação usa uma chave privada no cabeçalho:

```text
X-Box-Assistant-Key: <BOX_ASSISTENTE_API_KEY>
```

A chave deve existir somente no servidor do assistente e no Render, nunca no navegador ou no GitHub.

## Exemplo de resposta

```json
{
  "ok": true,
  "consulta": "produto",
  "quantidade": 1,
  "produtos": [
    {
      "id": 1,
      "codigo": "PROD-001",
      "nome": "Produto de exemplo",
      "marca": "Marca",
      "categoria": "Categoria",
      "preco": 19.9,
      "estoque": 5,
      "unidade": "un",
      "disponivel": true,
      "descricao": "Descrição pública",
      "beneficios": "Benefícios públicos",
      "imagens": [
        {
          "url": "https://...",
          "ordem": 0,
          "principal": true
        }
      ]
    }
  ]
}
```

## Configuração no Render

```text
BOX_PUBLIC_URL=https://standard-box-test.onrender.com
BOX_ASSISTENTE_EMPRESA_ID=1
BOX_ASSISTENTE_API_KEY=<segredo gerado pelo responsável pela integração>
```

A API fica protegida e retorna erro 401 enquanto a chave não for configurada. O próximo endpoint, em etapa posterior, será o webhook do WhatsApp para receber mensagens; esta API de consulta não envia mensagens e não altera estoque.

## Camada de conversa de teste

Para simular o atendimento sem conectar o WhatsApp, envie uma mensagem para:

```text
POST /api/assistente/conversa.php
```

Cabeçalho:

```text
X-Box-Assistant-Key: <BOX_ASSISTENTE_API_KEY>
Content-Type: application/json
```

Corpo:

```json
{
  "mensagem": "Tem creatina? Quero ver fotos",
  "contexto": {}
}
```

A resposta informa se o produto foi encontrado, se há estoque, o preço, as imagens disponíveis e se o atendimento deve ser transferido para uma pessoa. O contexto retornado pode ser enviado na próxima mensagem para manter o produto selecionado. A camada não envia mensagens e não altera vendas ou estoque.
