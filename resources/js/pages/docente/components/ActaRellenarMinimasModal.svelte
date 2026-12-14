<script lang="ts">
  import * as Dialog from '@/components/ui/dialog';
  import type { ActaPrecondiciones } from '@/lib/actaDocente';
  import { csrfFetch } from '@/lib/csrf';
  import { aviso, avisoTono, btnPrimario, btnSecundario, campo, chico, etiqueta } from '@/lib/inst';
  import { AlertTriangle, Check, Info, Loader2 } from 'lucide-svelte';

  interface Props {
    open: boolean;
    idCurso: number;
    rutaBase?: string;
    esRepresentacion?: boolean;
    precondiciones: ActaPrecondiciones;
    onCompletado: (mensaje: string) => void | Promise<void>;
    onCerrado: (mensaje: string) => void | Promise<void>;
  }

  let {
    open = $bindable(),
    idCurso,
    rutaBase,
    esRepresentacion = false,
    precondiciones,
    onCompletado,
    onCerrado,
  }: Props = $props();

  const urlBase = $derived(rutaBase ?? `/docente/cursos/${idCurso}/acta`);
  const titularesFirmantes = $derived(precondiciones.titulares_firmantes ?? []);

  let motivo = $state('');
  let enviando = $state(false);
  let errorMsg = $state<string | null>(null);

  const sumativasFaltantes = $derived(precondiciones.errores.notas_sumativas_faltantes ?? []);
  const examenesPendientes = $derived(precondiciones.errores.examenes_pendientes ?? []);
  const totalNotasSumativasFaltantes = $derived(
    sumativasFaltantes.reduce((acc, item) => acc + (item.notas_pendientes_count || 0), 0),
  );
  const hayFaltantes = $derived(sumativasFaltantes.length > 0 || examenesPendientes.length > 0);

  $effect(() => {
    if (open) {
      errorMsg = null;
    }
  });

  async function confirmar() {
    if (enviando) return;
    enviando = true;
    errorMsg = null;

    try {
      const res = await csrfFetch(`${urlBase}/rellenar-minimas`, {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          Accept: 'application/json',
        },
        body: JSON.stringify({
          motivo: motivo.trim() !== '' ? motivo.trim() : null,
        }),
      });

      const data = await res.json().catch(() => null);

      if (res.status === 423) {
        open = false;
        await onCerrado(
          data?.message ?? 'El curso se encuentra cerrado oficialmente en Intranet y no admite modificaciones.',
        );
        return;
      }

      if (!res.ok) {
        errorMsg = data?.message ?? 'No fue posible rellenar las notas faltantes.';
        return;
      }

      const resumen = data?.resumen;
      const detalle =
        resumen && typeof resumen.total_rellenadas === 'number'
          ? ` Se asignó 1.0 a ${resumen.total_rellenadas} calificación(es) (${resumen.sumativas_rellenadas ?? 0} sumativa(s) y ${resumen.examenes_rellenados ?? 0} examen(es)).`
          : '';

      motivo = '';
      open = false;
      await onCompletado(`${data?.message ?? 'Proceso completado.'}${detalle}`);
    } catch {
      errorMsg = 'Error de conexión al intentar rellenar las notas faltantes.';
    } finally {
      enviando = false;
    }
  }
</script>

<Dialog.Root bind:open>
  <Dialog.Content class="max-w-lg border-inst-linea bg-inst-tarjeta text-inst-ink">
    <Dialog.Header>
      <Dialog.Title class="font-inst-titulo text-lg font-bold text-inst-ink">
        ¿Estás seguro de rellenar faltantes con 1.0?
      </Dialog.Title>
      <Dialog.Description class="text-sm text-inst-ink-2">
        Esta acción asigna la nota mínima <strong>1.0</strong> a las calificaciones pendientes para habilitar la emisión del acta.
      </Dialog.Description>
    </Dialog.Header>

    <div class="space-y-3 py-1 text-sm">
      {#if hayFaltantes}
        <div class="{aviso} {avisoTono.warn}">
          <AlertTriangle size={18} class="mt-0.5 shrink-0 text-inst-warn" />
          <div class="min-w-0 flex-1 space-y-1">
            <p class="font-bold text-inst-ink">Calificaciones que recibirán nota 1.0:</p>
            <ul class="m-0 list-disc space-y-0.5 pl-4 text-inst-ink-2">
              {#if sumativasFaltantes.length > 0}
                <li>
                  <strong>{totalNotasSumativasFaltantes || sumativasFaltantes.length}</strong> calificación(es) sumativa(s) visible(s) sin nota en
                  <strong>{sumativasFaltantes.length}</strong> estudiante(s).
                </li>
              {/if}
              {#if examenesPendientes.length > 0}
                <li>
                  <strong>{examenesPendientes.length}</strong> estudiante(s) en situación <strong>A examen</strong> sin nota en la actividad Examen.
                </li>
              {/if}
            </ul>
          </div>
        </div>
      {:else}
        <div class="{aviso} {avisoTono.info}">
          <Info size={18} class="mt-0.5 shrink-0 text-inst-info" />
          <p class="m-0 text-inst-ink-2">
            Actualmente no se detectan calificaciones sumativas ni exámenes pendientes por rellenar en la pre-acta.
          </p>
        </div>
      {/if}

      <div class="{aviso} {avisoTono.info}">
        <Info size={18} class="mt-0.5 shrink-0 text-inst-info" />
        <div class="min-w-0 flex-1 space-y-1 text-inst-ink-2">
          {#if esRepresentacion}
            <p class="m-0 font-bold text-inst-ink">
              Ejecución por Admin en representación{#if titularesFirmantes.length > 0} de:{:else}.{/if}
            </p>
            {#if titularesFirmantes.length > 0}
              <ul class="m-0 list-disc space-y-0.5 pl-4 text-xs">
                {#each titularesFirmantes as tit (tit.id_usuario)}
                  <li>
                    {tit.nombre_completo}
                    {#if tit.rut}({tit.rut}){/if}
                    {#if tit.es_principal}· Titular principal{/if}
                  </li>
                {/each}
              </ul>
            {/if}
          {/if}
          <p class="m-0">
            Cada nota asignada quedará auditada en el historial de notas y en la bitácora del acta.
          </p>
          <p class="m-0">
            Podrás editar manualmente cualquier nota rellenada si el estudiante rinde o entrega después, mientras el acta no esté firmada en Intranet.
          </p>
        </div>
      </div>

      <div class="space-y-1.5">
        <label for="acta-relleno-motivo" class={etiqueta}>Motivo o respaldo (opcional)</label>
        <textarea
          id="acta-relleno-motivo"
          bind:value={motivo}
          maxlength={500}
          rows={2}
          disabled={enviando}
          placeholder="Ej. Cierre de semestre por inasistencia a evaluaciones rezagadas"
          class="{campo} min-h-[72px] py-2"
        ></textarea>
      </div>

      {#if errorMsg}
        <div class="{aviso} {avisoTono.error}">
          <AlertTriangle size={18} class="mt-0.5 shrink-0 text-inst-error" />
          <p class="m-0 text-inst-error">{errorMsg}</p>
        </div>
      {/if}
    </div>

    <Dialog.Footer class="flex flex-wrap justify-end gap-2 pt-2">
      <button
        type="button"
        class="{btnSecundario} {chico}"
        disabled={enviando}
        onclick={() => (open = false)}
      >
        Cancelar
      </button>
      <button
        type="button"
        class="{btnPrimario} {chico}"
        disabled={enviando}
        onclick={confirmar}
      >
        {#if enviando}
          <Loader2 size={16} class="animate-spin" />
          Rellenando notas...
        {:else}
          <Check size={16} />
          Confirmar relleno con 1.0
        {/if}
      </button>
    </Dialog.Footer>
  </Dialog.Content>
</Dialog.Root>
