# Fluxos do Sistema

## Criar movimentação

1. Usuário preenche:
   - tipo
   - data
   - categoria
   - descrição
   - valor

2. Se GASTO_FUTURO:
   - informa número de parcelas
   - frontend calcula parcelas

3. Backend:
   - valida via FormRequest
   - cria movimentação
   - cria parcelas (se necessário)

---

## Pagamento de parcelas

### Individual

1. Usuário seleciona movimentação
2. Escolhe quantidade de parcelas a pagar
3. Backend:
   - marca parcelas como pagas
   - cria movimentação do tipo GASTO

---

### Múltiplas movimentações

1. Usuário seleciona várias movimentações
2. Escolhe quantidade de parcelas
   - limitado pela menor quantidade disponível

3. Backend:
   - paga parcelas
   - cria movimentações de gasto

---

## Enviar saldo para o próximo mês

1. Na aba Todos, com um mês inteiro exibido (sem busca e sem "todo o histórico"), a tela oferece:
   - enviar o saldo positivo do mês exibido para o mês seguinte
   - no mês atual, trazer o saldo positivo do mês anterior

2. Usuário confirma no modal

3. Backend (numa transação, com a linha do usuário travada):
   - recalcula o saldo do mês
   - cria um GASTO no último dia do mês de origem ("Saldo enviado para ...")
   - cria um GANHO de mesmo valor no dia 1 do mês seguinte ("Saldo recebido de ...")

Recusas: mês futuro, saldo zerado ou negativo, saldo acima do valor máximo, falta da categoria "Outros".

Para desfazer, o usuário exclui os dois lançamentos.

---

## Listagem

Abas:
- Todos
- Gastos
- Ganhos
- Futuros

Filtros:
- Movimentações → data range
- Futuros → mês/ano