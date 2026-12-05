# Domínio — JFinanceiro

## Movimentação

Uma movimentação representa uma transação financeira.

Tipos:
- GANHO
- GASTO
- GASTO_FUTURO

Regras:
- Sempre pertence a um usuário
- Sempre possui pelo menos 1 parcela
- Apenas GASTO_FUTURO pode ter múltiplas parcelas

---

## Parcela

Uma parcela representa uma fração de uma movimentação.

Regras:
- Pertence a uma movimentação
- Possui valor fixo
- Soma das parcelas = valor total da movimentação
- Não existem parcelas variáveis
- A data de vencimento da primeira parcela não pode ser anterior a data da compra

Campo importante:
- `pago` (boolean)

---

## Relação entre entidades

Movimentação (1) -> (N) Parcelas

---

## Regras importantes

- GANHO e GASTO:
  - Sempre possuem 1 parcela
  - Sempre são considerados pagos automaticamente

- GASTO_FUTURO:
  - Possui múltiplas parcelas
  - Controle de pagamento é feito por parcela

---

## Datas

- Movimentação → `data`
- Parcela → `data_vencimento`

---

## Cálculos financeiros

### Resta pagar

Resta pagar =

(soma de parcelas de GASTO_FUTURO)
-
(soma de parcelas pagas)

### Saldo do mês

Saldo do mês =

(soma de GANHO do mês)
-
(soma de GASTO do mês)

GASTO_FUTURO e parcelas não entram.

### Envio de saldo para o próximo mês

- Só saldo positivo pode ser enviado
- O envio é um par de movimentações comuns de mesmo valor:
  - GASTO no último dia do mês de origem
  - GANHO no dia 1 do mês seguinte
- Ambas usam a categoria "Outros" do tipo
- O saldo do mês de origem zera; o saldo acumulado não muda
- O par não tem vínculo no banco: os dois lançamentos aparecem nos totais de ganhos e gastos
- O valor é sempre calculado no backend

---

## Regra de exibição

- Movimentações:
  - Filtradas por data (range)
  - Default: mês atual

- Gastos futuros:
  - Filtrados por mês/ano

  ## Categoria

Toda movimentação deve possuir uma categoria.

Regras:
- Categoria é obrigatória
- Categoria padrão: "Outros"
- Usuário pode criar, editar e remover categorias

Uso:
- Organização de movimentações
- Base para filtros futuros