# Plano — Enviar saldo para o próximo mês

Branch: `feature/enviar-valor-para-proximo-mes` (já criada via git flow).

## 1. Objetivo

No fim do mês, o usuário leva o saldo que sobrou para o mês seguinte com um clique, em vez de
cadastrar a movimentação à mão.

Exemplo: novembro/2026 fechou com R$ 100,00 de saldo. O usuário clica em
**"Enviar R$ 100,00 para dezembro"**, confirma, e dezembro passa a começar com R$ 100,00.

## 2. Regra de domínio

**Saldo do mês** = soma dos `GANHO` − soma dos `GASTO` com `data` dentro do mês calendário.
É o mesmo número do card "Saldo" da aba Todos e do "Saldo do Período" do dashboard.
`GASTO_FUTURO` e parcelas não entram (já é assim hoje).

**Enviar o saldo do mês M** cria, numa única transação, duas movimentações comuns:

| # | Tipo | Data | Valor | Descrição | Categoria |
|---|------|------|-------|-----------|-----------|
| 1 | `GASTO` | último dia de M | saldo de M | `Saldo enviado para dezembro de 2026` | "Outros" de gasto |
| 2 | `GANHO` | dia 1 de M+1 | saldo de M | `Saldo recebido de novembro de 2026` | "Outros" de ganho |

Consequências:

- O saldo de M zera e o de M+1 sobe no mesmo valor.
- O "Saldo Acumulado" do dashboard não muda (o par se anula). Só lançar o ganho contaria o
  mesmo dinheiro duas vezes no acumulado; por isso o par.
- Enviar duas vezes seguidas não duplica: depois do primeiro envio o saldo é zero e o segundo é
  recusado. Não precisa de coluna nova nem de migration (decisão D1, seção 8).
- Desfazer = excluir as duas movimentações pela listagem (são movimentações normais).
- Os dois lançamentos não têm vínculo no banco. As descrições ficam em constantes do service
  (`Saldo enviado para ` / `Saldo recebido de `), para que um ajuste futuro consiga localizá-los.

Regras de recusa (`MovimentacaoInvalidaException`, que no web já vira `back()->with('error', ...)`
em `bootstrap/app.php`):

- Saldo do mês menor ou igual a zero: `Não há saldo disponível em novembro de 2026 para enviar.`
  A comparação é feita **depois** de arredondar para 2 casas (0,10 + 0,20 − 0,30 em float sobra
  um resíduo positivo que não pode virar um envio de R$ 0,00).
- Mês futuro: `Só é possível enviar o saldo do mês atual ou de meses anteriores.`
- Saldo acima de `MovimentacaoService::VALOR_MAXIMO` (não cabe na coluna `DECIMAL(10, 2)`).
- Usuário sem categoria "Outros" de ganho ou de gasto (em produção o `CategoriaSeeder` garante
  as globais): `Cadastre a categoria "Outros" de ganho e de gasto para enviar o saldo.`

Outras decisões:

- O valor é sempre recalculado no backend dentro da transação. O payload só leva `mes` e `ano`.
- Concorrência (duplo clique, duas abas): a transação trava a linha do usuário
  (`User::whereKey($id)->lockForUpdate()`). **O lock é a primeira instrução da transação**;
  categorias e saldo são lidos depois. No MySQL/InnoDB (REPEATABLE READ), um `SELECT` comum antes
  do lock fixaria o snapshot e o segundo envio recalcularia o saldo antigo. O segundo envio
  espera, recalcula zero e é recusado.
  **Não coberto pela suíte:** os testes rodam em SQLite em memória, onde `lockForUpdate` não gera
  SQL. Verificação manual em MySQL na parte 2.
- Mês futuro não pode ser enviado. Mês atual (em qualquer dia) e meses passados podem
  (decisão D2, seção 8). Todas as recusas saem do service como
  `MovimentacaoInvalidaException`, um único canal, que chega ao usuário pelo toast de erro.
- Nomes de mês com locale fixo, independente do `APP_LOCALE`:
  `$data->locale('pt_BR')->isoFormat('MMMM [de] YYYY')`.
- As movimentações criadas seguem o padrão de `pagarParcelas`: `'parcelas' => 1`, sem linha em
  `parcelas`.

### Fora do escopo

- Levar saldo negativo (dívida) para o próximo mês.
- Envio automático na virada do mês.
- Marcar as transferências para excluí-las dos totais brutos. **Efeito conhecido:** cada envio
  aumenta "Ganhos", "Despesas"/"Gastos" e a fatia "Outros" no mesmo valor, na listagem, no
  dashboard e no `resumo` da API do assistente (`DashboardService::getTotaisDoMes`); o saldo
  continua correto. Resolver exige uma coluna de marcação (decisão D1).
- Excluir o par junto quando o usuário exclui um dos dois lançamentos (exige o vínculo, D1).
- Fusos à frente do UTC: o frontend monta as datas com `toISOString()`, que nesses fusos não
  forma um mês inteiro, e o botão não apareceria. O produto é usado no Brasil (UTC−3).

## 3. Critérios de aceite

1. Quando a aba Todos mostra um mês calendário inteiro, sem busca e sem "todo o histórico", e o
   saldo desse mês é positivo, o sistema exibe o botão de envio com o valor e o mês de destino.
2. Quando qualquer uma dessas condições falha (outra aba, período parcial ou de vários meses,
   busca ativa, histórico, saldo ≤ 0, mês futuro), o botão não aparece.
3. Quando o usuário confirma, o sistema cria o gasto no último dia do mês e o ganho no dia 1 do
   mês seguinte, com o valor do saldo, e mostra mensagem de sucesso.
4. Quando o mês é dezembro, o ganho cai em janeiro do ano seguinte.
5. Quando não há saldo positivo no momento do envio, nada é criado e o usuário vê a mensagem de
   erro.
6. O envio só considera e só cria movimentações do usuário autenticado.
7. O botão e o modal funcionam de 360 px até desktop, em tema claro e escuro, sem rolagem
   horizontal. (O grid de totais tem `min-w-[320px]` dentro de um container `px-4`, então em
   320 px ele já estoura hoje; ver parte 3.)
8. Quando a aba Todos mostra o mês atual inteiro (sem busca e sem histórico) e o mês anterior
   tem saldo positivo, o sistema exibe também o botão para trazer esse saldo
   (`Trazer R$ 100,00 de novembro`). Depois de trazido, ou fora do mês atual, ele não aparece.
9. Quando o servidor (UTC) já virou o mês e o usuário ainda está no último dia (21h–0h de
   Brasília), o envio do mês que está terminando continua disponível.

## 4. Backend

### 4.1 Arquivos

| Arquivo | Mudança |
|---------|---------|
| `routes/web.php` | `Route::post('enviar-saldo', [MovimentacaoController::class, 'enviarSaldo'])->name('enviarSaldo')` no grupo `movimentacoes` |
| `app/Http/Requests/Movimentacoes/EnviarSaldoRequest.php` (novo, `make:request`) | regras e mensagens |
| `app/Http/Controllers/MovimentacaoController.php` | método `enviarSaldo` (fino) |
| `app/Services/MovimentacaoService.php` | `enviarSaldoParaProximoMes`, `saldoDoMes`, `envioDeSaldoDisponivel`; prop `envioDeSaldo` em `getMovimentacoes` |
| `tests/Feature/Movimentacoes/EnvioDeSaldoTest.php` (novo, `make:test --phpunit`) | testes abaixo |

### 4.2 `EnviarSaldoRequest`

- `mes`: `required|integer|between:1,12`
- `ano`: `required|integer|min:2000`
- Mensagens em português para todas as regras, como em `PagarParcelaRequest`.

Só valida formato. A interface nunca envia `mes`/`ano` inválidos (vêm da prop), então esses erros
só ocorrem em requisição manual. A regra de mês futuro é de domínio e fica no service.

Observação: o servidor roda em UTC. Entre 21h e 0h (horário de Brasília) do último dia do mês o
servidor já está no mês seguinte; como a regra só bloqueia mês **futuro**, o envio do mês que
acabou de terminar continua permitido. Nenhum ajuste de fuso é necessário.

### 4.3 `MovimentacaoService`

```php
/**
 * Saldo (ganhos menos gastos) do usuário no mês calendário de $mes.
 */
private function saldoDoMes(int $userId, Carbon $mes): float

/**
 * Leva o saldo positivo do mês para o mês seguinte: lança um GASTO no último dia do mês e um
 * GANHO de mesmo valor no dia 1 do mês seguinte.
 *
 * @return array{gasto: Movimentacao, ganho: Movimentacao}
 *
 * @throws MovimentacaoInvalidaException Sem saldo positivo, saldo acima do limite ou sem categoria "Outros".
 */
public function enviarSaldoParaProximoMes(int $userId, int $mes, int $ano): array

/**
 * Dados do botão "enviar saldo" para a listagem atual, ou null quando o envio não se aplica.
 *
 * @return array{mes: int, ano: int, valor: float, origem: string, destino: string, data_saida: string, data_entrada: string}|null
 */
private function envioDeSaldoDisponivel(string $tipo, float $saldoDaListagem): ?array
```

- `saldoDoMes` usa os scopes existentes (`doUsuario`, `doMes`, `ganhos`, `gastos`); arredonda
  para 2 casas. É usado **só no POST**. A listagem não consulta de novo: quando as condições do
  botão valem, `totais['total']` da aba Todos já é o saldo do mês, e `envioDeSaldoDisponivel`
  recebe esse valor (arredondado). O teste 21 garante que os dois caminhos dão o mesmo número.
- Ordem dentro da transação de `enviarSaldoParaProximoMes`: lock do usuário → mês futuro? →
  categorias → saldo → recusas → cria o gasto → cria o ganho.
- Categoria: reaproveitar `categoriaPadraoId` (hoje privado, recebe a coleção de categorias
  disponíveis ao usuário). Extrair a consulta das categorias disponíveis de
  `getCreateMovimentacaoData` para um método privado e usá-la nos dois lugares.
- `envioDeSaldoDisponivel` devolve `null` quando: `tipo !== 'todos'`, `buscaEmTodoHistorico()`,
  há palavras de busca, o período não é um mês inteiro, o mês é futuro, o saldo é ≤ 0 ou passa
  de `VALOR_MAXIMO`.
- Formato da prop: `data_saida` e `data_entrada` em ISO (`2026-11-30`), formatadas no frontend
  com `formataData.ts`; `origem` e `destino` já prontos (`novembro de 2026`), porque não há teste
  de JS e o texto do mês fica coberto pelo PHPUnit.
  Mês da listagem:
  - com `data_inicio` **e** `data_fim`: vale se `data_inicio` é dia 1 e `data_fim` é o último
    dia do mesmo mês;
  - com só uma das datas: `null`;
  - sem datas: `mes`/`ano` da requisição ou mês atual (mesmo padrão de
    `filtraGanhosGastosPorPeriodo`). Na prática a aba Todos sempre envia as duas datas
    (`currentFilters` em `Index.vue`); este ramo cobre o primeiro GET sem query e URL manual.
- `getMovimentacoes` passa a devolver `'envioDeSaldo' => $this->envioDeSaldoDisponivel(...)`.
  Atualizar o array shape do PHPDoc.
- **Saldo do mês anterior (decisão D3):** `getMovimentacoes` devolve também
  `'envioDoMesAnterior'`, com o mesmo formato de `envioDeSaldo`, mas com `mes`/`ano`/`origem` do
  mês anterior e `destino` igual ao mês exibido. Vale quando as mesmas condições de listagem
  passam (aba Todos, mês inteiro, sem busca, sem histórico), o mês exibido é o **mês atual do
  servidor** e o mês anterior tem saldo positivo (até `VALOR_MAXIMO`); senão `null`. O saldo do
  mês anterior vem de `saldoDoMes` (duas somas a mais, só nessa situação). O envio usa o mesmo
  endpoint, com `mes`/`ano` do mês anterior; nenhuma regra nova no POST.
  Um método privado decide o mês exibido (ou `null`) e é usado pelas duas props.

### 4.4 Controller

```php
public function enviarSaldo(EnviarSaldoRequest $request, MovimentacaoService $movimentacaoService): RedirectResponse
{
    $envio = $movimentacaoService->enviarSaldoParaProximoMes(Auth::id(), $request->integer('mes'), $request->integer('ano'));

    return redirect()->back()->with('success', '...');
}
```

Mensagem de sucesso montada a partir do retorno do service
(`Saldo de R$ 100,00 enviado para dezembro de 2026.`). A formatação do valor fica no service ou
em um método do retorno, não no controller.

## 5. Frontend

Não há infraestrutura de teste JS no projeto (sem Vitest) e adicionar dependência exige
aprovação. Por isso toda decisão fica no backend (prop `envioDeSaldo`) e é coberta por PHPUnit;
o frontend só renderiza. Verificação do frontend: `vue-tsc`, `eslint`, build e conferência manual.

### 5.1 Arquivos

| Arquivo | Mudança |
|---------|---------|
| `resources/js/components/modals/EnviarSaldoModal.vue` (novo) | modal de confirmação; dono do `useForm` e do POST |
| `resources/js/pages/movimentacoes/Index.vue` | props `envioDeSaldo` e `envioDoMesAnterior`, dois botões, um `ref` com o envio escolhido e a tag do modal (~25 linhas) |
| `resources/js/types` | tipo `EnvioDeSaldo` |

`ConfirmarExclusaoModal` não é reaproveitado: o botão dele é `destructive` e o texto é de
exclusão. O modal novo segue a estrutura de `PagamentoParcelaModal` (Dialog + `useForm`).

A rota vem do Wayfinder (`movimentacoesRoutes.enviarSaldo()`); `resources/js/routes` é gerado
pelo plugin do Vite e não é versionado.

### 5.2 Botão

Dentro do `<template v-else-if="abaAtiva === 'todos'">` do grid de totais, logo depois dos três
cards, ocupando a linha inteira:

```vue
<Button
  v-if="envioDeSaldo"
  variant="outline"
  size="sm"
  class="col-span-3 h-9 w-full text-xs"
  :aria-label="`Enviar o saldo de ${formataDinheiroBRL(envioDeSaldo.valor)} de ${envioDeSaldo.origem} para ${envioDeSaldo.destino}`"
  @click="isModalEnvioSaldoAberto = true"
>
  <CalendarArrowUp class="mr-2 h-4 w-4" />
  Enviar {{ formataDinheiroBRL(envioDeSaldo.valor) }} para {{ mesDestino }}
</Button>
```

- Texto visível: `Enviar R$ 100,00 para dezembro` (só o nome do mês; o ano aparece no modal).
- Fica colado ao card "Saldo", que é de onde o valor vem. Como é `col-span-3` do grid já
  responsivo, ocupa a largura dos cards em qualquer tela: largura total no mobile, 1/3 da linha
  no desktop. Cabe em 320 px (texto `text-xs`, uma linha).
- Ícone `CalendarArrowUp` (existe no `lucide-vue-next` instalado).
- Cores neutras do `variant="outline"`, que já tem dark mode.

**Segundo botão (saldo do mês anterior).** Mesmo lugar e mesmo estilo, renderizado antes do
botão de envio, com `v-if="envioDoMesAnterior"`, ícone `CalendarArrowDown` e texto
`Trazer R$ 100,00 de novembro`. Os dois podem aparecer juntos no mês atual (um traz de novembro,
o outro envia para janeiro); cada um ocupa uma linha. Depois de trazer o saldo, o valor do botão
de envio já volta atualizado do servidor.

Os dois botões abrem o mesmo modal: o `ref` guarda o envio escolhido (`EnvioDeSaldo | null`) e o
modal recebe esse objeto.

### 5.3 Modal

- Título: `Enviar saldo para dezembro de 2026`
- Texto: `O saldo de R$ 100,00 de novembro de 2026 será levado para dezembro de 2026.`
- Lista do que será lançado:
  - `30/11/2026 — Gasto: Saldo enviado para dezembro de 2026`
  - `01/12/2026 — Ganho: Saldo recebido de novembro de 2026`
- Aviso: `O saldo de novembro de 2026 ficará zerado.` (relevante quando o envio é feito antes do
  fim do mês: o gasto de saída é datado do último dia).
- Rodapé pequeno: `Para desfazer, exclua esses dois lançamentos.`
- Botões: `Cancelar` (outline) e `Enviar saldo` (azul, como "Nova Movimentação"), desabilitado
  enquanto `form.processing`.
- `form.post(..., { preserveScroll: true, onFinish: fechar })`. Sucesso e recusa de domínio
  aparecem pelo toast de flash (`success` / `error`) que o `AppSidebarLayout` já trata. O modal
  fecha nos dois casos, porque depois de uma recusa a prop já veio atualizada do servidor.

## 6. Partes da entrega

A entrega tem três partes, nesta ordem. **Cada parte termina parando para conferência**: só
depois da validação é feito o commit daquela parte e iniciada a seguinte.

| Parte | Conteúdo | Estado dos testes ao final |
|-------|----------|----------------------------|
| 1. Testes | `EnvioDeSaldoTest.php` completo (grupos A a D abaixo) | todos vermelhos: a rota e as props ainda não existem |
| 2. Backend | rota, request, controller, service, docs | todos verdes |
| 3. Frontend | tipo, modal, botões | verdes + `vue-tsc`, lint, build e conferência manual |

### Parte 1 — Testes

Arquivo `tests/Feature/Movimentacoes/EnvioDeSaldoTest.php` (`make:test --phpunit`). A classe usa
`Carbon::setTestNow('2026-11-30 10:00:00')` no `setUp` (e limpa no `tearDown`), como
`FiltrosPadraoTest`, e cria as categorias globais "Outros" de ganho e de gasto.

Ao final, rodar o arquivo e registrar a saída: tudo falha, porque a rota
`movimentacoes.enviarSaldo` e as props ainda não existem. Os testes marcados como caracterização
passam a valer como proteção contra regressão assim que o backend existir.

#### Grupo A — Envio (caminho feliz)

1. `test_envia_o_saldo_do_mes_para_o_mes_seguinte` — ganho 500 e gasto 400 em 11/2026;
   `POST movimentacoes.enviarSaldo {mes: 11, ano: 2026}` redireciona com `success`; existe o
   gasto de 100 em `2026-11-30` e o ganho de 100 em `2026-12-01`, com as descrições, as
   categorias "Outros" de cada tipo, `parcelas = 1` e o `user_id` do usuário.
2. `test_saldo_do_mes_de_origem_zera_e_o_do_destino_recebe_o_valor` — pela listagem
   (`totais.total` de 11/2026 = 0 e de 12/2026 = 100).
3. `test_envio_de_dezembro_cai_em_janeiro_do_ano_seguinte`.
4. `test_gasto_de_saida_em_fevereiro_bissexto_fica_no_dia_29` — um caso só (2028); os demais
   testariam o Carbon.
5. `test_valor_enviado_e_arredondado_em_centavos` — ganhos 0,10 + 0,20 e gasto 0,05 → 0,25.
6. `test_falha_no_segundo_lancamento_nao_deixa_o_primeiro_gravado` — força erro na criação do
   ganho (listener `Movimentacao::creating` que lança na segunda chamada) e confirma que o gasto
   não ficou no banco.

#### Grupo B — Regras de recusa

7. `test_nao_envia_quando_o_saldo_e_zero` — `error` na sessão, nenhuma movimentação criada.
8. `test_nao_envia_quando_o_saldo_e_negativo`.
9. `test_residuo_de_ponto_flutuante_nao_vira_envio_de_zero` — ganhos 0,10 + 0,20 e gasto 0,30:
   recusado, nada criado.
10. `test_segundo_envio_seguido_nao_duplica` — dois POSTs; só 2 movimentações novas e o segundo
    responde com `error`.
11. `test_nao_envia_saldo_de_mes_futuro` — `error` na sessão, nada criado.
12. `test_envia_o_mes_que_terminou_quando_o_servidor_ja_virou_o_mes` —
    `setTestNow('2026-12-01 01:00:00')` (22h de 30/11 em Brasília), POST de 11/2026 funciona.
13. `test_nao_envia_saldo_acima_do_valor_maximo`.
14. `test_nao_envia_sem_categoria_outros` — sem as categorias, `error` e nada criado.
15. `test_valida_mes_e_ano` — data provider: ausentes, `mes` 0 e 13, texto, `ano` 1999
    (`assertSessionHasErrors`).

Caracterização (passam assim que o envio básico existir; protegem contra regressão):

16. `test_calculo_ignora_gastos_futuros_outros_meses_e_outros_usuarios`.
17. `test_categoria_outros_global_tem_preferencia_e_a_do_usuario_e_o_fallback` — dois cenários.
18. `test_visitante_e_redirecionado_para_o_login`.
19. `test_reenvio_apos_novo_ganho_cria_um_segundo_par` — documenta o comportamento.
20. `test_excluir_so_o_gasto_de_saida_libera_um_novo_envio` — documenta o risco do par sem
    vínculo (seção 7); se a decisão D1 mudar, este teste muda junto.

#### Grupo C — Prop `envioDeSaldo` na listagem

21. `test_listagem_informa_o_envio_disponivel_para_o_mes_exibido` — datas explícitas de 11/2026;
    confere `mes`, `ano`, `valor`, `origem`, `destino`, `data_saida`, `data_entrada`, e que
    `valor` é igual a `totais.total` e ao valor efetivamente lançado pelo POST.
22. `test_listagem_sem_datas_usa_o_mes_atual` e `test_listagem_com_mes_e_ano_sem_datas`.
23. `test_envio_indisponivel` — data provider, cada caso espera `envioDeSaldo` nulo: aba `ganho`,
    aba `gasto`, aba `gasto futuro`, `historico=1`, `busca` preenchida, período parcial
    (`01` a `15`), período de dois meses, só `data_inicio`, saldo zero, saldo negativo, mês
    futuro, saldo acima do máximo.
24. `test_listagem_oferece_o_mes_que_terminou_quando_o_servidor_ja_virou_o_mes` —
    `setTestNow('2026-12-01 01:00:00')` com datas explícitas de novembro.
25. `test_envio_some_da_listagem_depois_de_enviado`.

#### Grupo D — Prop `envioDoMesAnterior` (saldo do mês anterior)

26. `test_mes_atual_oferece_trazer_o_saldo_do_mes_anterior` — `setTestNow('2026-12-05')`, saldo
    de 100 em 11/2026, listagem de 12/2026: confere `mes: 11`, `ano: 2026`, `valor`, `origem`
    (novembro), `destino` (dezembro), `data_saida: 2026-11-30`, `data_entrada: 2026-12-01`.
27. `test_janeiro_oferece_trazer_o_saldo_de_dezembro_do_ano_anterior`.
28. `test_saldo_do_mes_anterior_indisponivel` — data provider, cada caso espera
    `envioDoMesAnterior` nulo: mês anterior com saldo zero, negativo ou acima do máximo; mês
    exibido diferente do atual; aba `ganho`; `historico=1`; `busca` preenchida; período parcial.
29. `test_trazer_o_saldo_do_mes_anterior_atualiza_as_duas_props` — depois do POST de 11/2026,
    `envioDoMesAnterior` fica nulo e `envioDeSaldo.valor` de dezembro inclui o valor trazido.
30. `test_mes_atual_pode_oferecer_trazer_e_enviar_ao_mesmo_tempo`.

### Parte 2 — Backend

Ordem sugerida, rodando o arquivo de teste a cada passo:

1. Rota, `EnviarSaldoRequest`, controller, `enviarSaldoParaProximoMes` (transação com o lock como
   primeira instrução) e `saldoDoMes` → grupo A verde.
2. Recusas de domínio → grupo B verde.
3. `envioDeSaldoDisponivel` e a chave `envioDeSaldo` em `getMovimentacoes` → grupo C verde.
4. Chave `envioDoMesAnterior` → grupo D verde.
5. `vendor/bin/pint --dirty --format agent`.
6. Rodar os testes vizinhos que leem a mesma listagem (`FiltrosPadraoTest`,
   `BuscaNoHistoricoTest`, `MovimentacaoTest`) e perguntar se roda a suíte inteira.
7. Atualizar `docs/flow.md` (novo fluxo "Enviar saldo para o próximo mês") e `docs/domain.md`
   (definição de saldo do mês e do par de lançamentos).
8. Concorrência em MySQL (não coberta pela suíte; produção roda MySQL/InnoDB): com duas sessões,
   segurar a primeira transação depois do lock e disparar o segundo envio; ele deve esperar e
   ser recusado.

### Parte 3 — Frontend

1. Tipo `EnvioDeSaldo` e props em `Index.vue`.
2. `EnviarSaldoModal.vue`.
3. Os dois botões no grid de totais.
4. `npx vue-tsc --noEmit`, `npm run lint`, `npm run build`.
5. Conferência manual em 360 px, 768 px e desktop, claro e escuro: botões aparecem e somem
   conforme os critérios 1, 2 e 8; envio cria os dois lançamentos; toast de sucesso; segundo
   clique não duplica. Conferir também em 320 px: se o grid de totais estourar a largura, trocar
   `min-w-[320px]` por `lg:min-w-[320px]` (o estouro já existe hoje, sem o botão).

## 7. Riscos e pontos de atenção

- **Totais brutos inflados** pelos pares de transferência, na listagem, no dashboard e na API do
  assistente (ver "Fora do escopo").
- **Excluir ou editar só um dos dois lançamentos** desbalanceia os meses. Se for o gasto de
  saída, o saldo do mês volta a ser positivo, o botão reaparece e um novo envio lança outro ganho
  no mês seguinte. O modal avisa; não há vínculo entre os dois no banco (teste 20 documenta).
- **Envio no meio do mês:** o card "Saldo" vai a zero e cada gasto seguinte deixa o mês negativo;
  um novo ganho faz o botão reaparecer. O modal avisa que o saldo zera.
- **Virada do mês em UTC:** das 21h às 0h de Brasília do último dia, o primeiro GET sem query
  responde com o mês seguinte até o `onMounted` pedir o mês local. O botão pode aparecer por um
  instante com o mês errado se o mês seguinte já tiver saldo positivo. Aceito; o POST leva
  `mes`/`ano` da prop exibida no momento do clique.
- **Lock sem teste automatizado** (SQLite). Produção roda MySQL/InnoDB, onde o
  `SELECT ... FOR UPDATE` funciona; a verificação é manual (parte 2, passo 8).
- **Usuários com histórico:** quem já tem saldo positivo no mês anterior verá o botão "Trazer"
  assim que a funcionalidade entrar. É o comportamento esperado.
- **`Index.vue` já tem 769 linhas.** A lógica nova fica no modal e no backend para não piorar.
- **Estado restaurado da sessão** (`carregandoEstadoSalvo`): enquanto os skeletons aparecem, o
  botão não deve piscar com dados da requisição anterior. O botão está dentro do
  `v-else-if="abaAtiva === 'todos'"`, que já fica oculto durante o carregamento.

## 8. Decisões tomadas (2026-12-05)

- **D1 — Vínculo entre os dois lançamentos:** sem migration. Excluir só um dos lançamentos é
  mau uso, não falha do sistema; o modal avisa e as descrições ficam em constantes.
- **D2 — Mês atual:** pode ser enviado em qualquer dia, com o aviso no modal de que o saldo zera.
- **D3 — Depois que o mês virou:** além de filtrar o mês anterior, a tela do mês atual oferece
  "Trazer R$ 100,00 de novembro" quando o mês anterior tem saldo positivo (prop
  `envioDoMesAnterior`).
- **Banco de produção:** MySQL/InnoDB.
- **Entrega em partes:** testes → backend → frontend, com validação antes de cada commit e do
  início da parte seguinte.
