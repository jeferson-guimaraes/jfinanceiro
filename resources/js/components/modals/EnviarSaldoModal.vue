<script setup lang="ts">
import { Button } from '@/components/ui/button';
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from '@/components/ui/dialog';
import movimentacoes from '@/routes/movimentacoes';
import { type EnvioDeSaldo } from '@/types';
import { formatDate } from '@/utils/formatDate';
import { formataDinheiroBRL } from '@/utils/formataDinheiro';
import { useForm } from '@inertiajs/vue3';
import { ArrowDown, ArrowUp, CalendarArrowUp } from 'lucide-vue-next';

const props = defineProps<{
  open: boolean;
  envio: EnvioDeSaldo | null;
}>();

const emit = defineEmits<{
  (e: 'update:open', value: boolean): void;
}>();

const form = useForm({ mes: 0, ano: 0 });

const fechar = () => emit('update:open', false);

/**
 * Envia só o mês e o ano: o valor é recalculado no backend. O modal fecha tanto no sucesso
 * quanto na recusa, porque a mensagem chega pelo toast e a listagem já volta atualizada.
 */
const submit = () => {
  if (!props.envio) return;

  form
    .transform(() => ({ mes: props.envio!.mes, ano: props.envio!.ano }))
    .post(movimentacoes.enviarSaldo().url, {
      preserveState: true,
      preserveScroll: true,
      onFinish: fechar,
    });
};
</script>

<template>
  <Dialog :open="open" @update:open="(value) => emit('update:open', value)">
    <DialogContent class="sm:max-w-[480px] flex flex-col gap-0 p-0 overflow-hidden border-none shadow-2xl">
      <div class="shrink-0 bg-blue-600 p-6 text-white relative">
        <div class="absolute top-4 right-4 opacity-10">
          <CalendarArrowUp class="h-24 w-24" />
        </div>
        <DialogHeader>
          <DialogTitle class="text-xl font-bold text-white sm:text-2xl">
            Enviar saldo para {{ envio?.destino }}
          </DialogTitle>
          <DialogDescription class="text-blue-100 opacity-90">
            O saldo de {{ envio?.origem }} passa a fazer parte de {{ envio?.destino }}.
          </DialogDescription>
        </DialogHeader>
      </div>

      <form v-if="envio" @submit.prevent="submit" class="min-h-0 overflow-y-auto p-6 space-y-5 bg-white dark:bg-sidebar">
        <div class="rounded-xl border border-gray-100 bg-gray-50 p-4 text-center dark:border-gray-700/50 dark:bg-gray-800/50">
          <p class="text-[10px] font-bold uppercase tracking-wider text-gray-500 dark:text-gray-400">Valor a enviar</p>
          <p class="text-2xl font-bold text-green-600">{{ formataDinheiroBRL(envio.valor) }}</p>
        </div>

        <div class="space-y-2">
          <p class="text-xs font-medium text-gray-500 dark:text-gray-400">Serão criados dois lançamentos:</p>
          <ul class="flex flex-col gap-2">
            <li class="flex items-start gap-3 rounded-lg border border-gray-100 p-3 dark:border-gray-700/50">
              <ArrowDown class="mt-0.5 h-4 w-4 shrink-0 text-red-600" />
              <div class="min-w-0 text-sm">
                <p class="font-semibold text-gray-900 dark:text-gray-100">Gasto em {{ formatDate(envio.data_saida) }}</p>
                <p class="text-xs text-gray-500 dark:text-gray-400">Saldo enviado para {{ envio.destino }}</p>
              </div>
            </li>
            <li class="flex items-start gap-3 rounded-lg border border-gray-100 p-3 dark:border-gray-700/50">
              <ArrowUp class="mt-0.5 h-4 w-4 shrink-0 text-green-600" />
              <div class="min-w-0 text-sm">
                <p class="font-semibold text-gray-900 dark:text-gray-100">Ganho em {{ formatDate(envio.data_entrada) }}</p>
                <p class="text-xs text-gray-500 dark:text-gray-400">Saldo recebido de {{ envio.origem }}</p>
              </div>
            </li>
          </ul>
        </div>

        <p class="text-xs text-gray-500 dark:text-gray-400">
          O saldo de {{ envio.origem }} ficará zerado. Para desfazer, exclua esses dois lançamentos.
        </p>

        <DialogFooter class="gap-2">
          <Button type="button" variant="outline" :disabled="form.processing" @click="fechar">
            Cancelar
          </Button>
          <Button type="submit" class="bg-blue-600 text-white hover:bg-blue-700" :disabled="form.processing">
            {{ form.processing ? 'Enviando...' : 'Enviar saldo' }}
          </Button>
        </DialogFooter>
      </form>
    </DialogContent>
  </Dialog>
</template>
