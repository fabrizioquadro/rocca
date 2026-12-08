# API de relatórios Rocca para ChatGPT

## Configuração no servidor

1. A aplicação precisa estar publicada em uma URL HTTPS acessível pelo ChatGPT.
2. Execute as migrations para criar `personal_access_tokens` (`php artisan migrate`).
3. Gere um token para o usuário autorizado usando `php artisan tinker`:

```php
$user = App\Models\User::where('email', 'EMAIL_DO_USUARIO')->firstOrFail();
$user->createToken('ChatGPT Rocca', ['reports:read'], now()->addDays(90))->plainTextToken;
```

Copie o token exibido nesse momento e entregue-o ao cliente por canal seguro. Ele não pode ser recuperado depois e expira em 90 dias. O token tem apenas a permissão `reports:read`; para revogar, use `$user->tokens()->where('name', 'ChatGPT Rocca')->delete()`.

## Configuração da Action

No GPT personalizado, adicione uma Action e importe a especificação OpenAPI de `https://SEU-DOMINIO/api/openapi.json`. Configure autenticação como **API Key**, localização **Header**, nome `Authorization`, prefixo `Bearer` e informe o token emitido. A URL base dos endpoints é `https://SEU-DOMINIO/api/v1`.

## Endpoints

- `GET /relatorios`: lista os relatórios disponíveis.
- `GET /relatorios/{relatorio}`: consulta um relatório. O Swagger também lista cada slug como uma operação separada para mostrar somente os filtros que aquele relatório aceita: `aplicacoes`, `aplicacoes-por-medicamento`, `vasilhames-abertos`, `baixas-abertos`, `movimentacoes`, `posicao-estoque`, `itens-pendentes`, `contas-receber`, `recebimentos`, `prescricoes`.

Filtros comuns: `inicio`, `fim` (YYYY-MM-DD), `clinica_id`, `medicamento_id`, `medico`. Outros filtros: `semana`, `tipo`, `vencidas`, `forma_pagamento`, `tipo_atendimento`, `paciente_id`. Sem datas, usa o mês atual. Todas as respostas são JSON e os endpoints de dados são somente leitura.

Os filtros variam por relatório; consulte a operação específica em `/api/docs`. Por exemplo, posição de estoque e vasilhames abertos não usam período, enquanto recebimentos aceita forma de pagamento, tipo de atendimento e paciente.

Exemplo: `GET /api/v1/relatorios/recebimentos?inicio=2026-01-01&fim=2026-01-31` com `Authorization: Bearer SEU_TOKEN`.
