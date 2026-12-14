<script lang="ts">
  import * as Dialog from '@/components/ui/dialog';
  import {
    resumirPrecondiciones,
    type ActaEstudianteFila,
    type ActaPrecondiciones,
    type ActaPrecondicionesErrores,
  } from '@/lib/actaDocente';
  import { csrfFetch } from '@/lib/csrf';
  import { aviso, avisoTono, btnPrimario, btnSecundario, chico, chip, tono } from '@/lib/inst';
  import { AlertTriangle, Info, Loader2, Send } from 'lucide-svelte';

  interface Props {
    open: boolean;
    idCurso: number;
    rutaBase?: string;
    esRepresentacion?: boolean;
    versionActual: number;
    precondiciones: ActaPrecondiciones;
    estudiantes: ActaEstudianteFila[];
    puedeRellenarMinimas: boolean;
    onAbrirRelleno: () => void;
    onCompletado: (mensaje: string) => void | Promise<void>;
    onCerrado: (mensaje: string) => void | Promise<void>;
    onRefrescar: () => void | Promise<void>;
  }

  let {
    open = $bindable(),
    idCurso,
    rutaBase,
    esRepresentacion = false,
    versionActual,
    precondiciones,
    estudiantes,
    puedeRellenarMinimas,
    onAbrirRelleno,
    onCompletado,
    onCerrado,
    onRefrescar,
  }: Props = $props();

  const urlBase = $derived(rutaBase ?? `/docente/cursos/${idCurso}/acta`);
  const titularesFirmantes = $derived(precondiciones.titulares_firmantes ?? []);
  const titularPrincipal = $derived(
    titularesFirmantes.find((t) => t.es_principal) ?? titularesFirmantes[0] ?? null,
  );
  const coTitulares = $derived(
    titularesFirmantes.filter((t) => !titularPrincipal || t.id_usuario !== titularPrincipal.id_usuario),
  );

  let enviando = $state(false);
  let errorMsg = $state<string | null>(null);
  let errorDetalles = $state<string[]>([]);
  let sugiereRellenoEnError = $state(false);
  let errorEs503 = $state(false);

  const esReenvio = $derived(versionActual > 0);
  const proximaVersion = $derived(versionActual + 1);
  const mensajesLocales = $derived(resumirPrecondiciones(precondiciones.errores));

  const resumenSituaciones = $derived.by(() => {
    const conteo = {
      total: estudiantes.length,
      eximidos: 0,
      aprobadosExamen: 0,
      aExamen: 0,
      reprobados: 0,
      incompletos: 0,
    };

    for (const est of estudiantes) {
      switch (est.situacion_acta) {
        case 'EXIMIDO':
          conteo.eximidos++;
          break;
        case 'APROBADO_EXAMEN':
          conteo.aprobadosExamen++;
          break;
        case 'A_EXAMEN':
          conteo.aExamen++;
          break;
        case 'REPROBADO_EXAMEN':
        case 'REPROBADO_NOTA':
        case 'REPROBADO_INASISTENCIA':
          conteo.reprobados++;
          break;
        default:
          conteo.incompletos++;
          break;
      }
    }

    return conteo;
  });

  $effect(() => {
    if (open) {
      errorMsg = null;
      errorDetalles = [];
      sugiereRellenoEnError = false;
      errorEs503 = false;
    }
  });

  function pasarARelleno() {
    open = false;
    onAbrirRelleno();
  }

  async function confirmarEnvio() {
    if (enviando || !precondiciones.enviable) return;
    enviando = true;
    errorMsg = null;
    errorDetalles = [];
    sugiereRellenoEnError = false;
    errorEs503 = false;

    try {
      const res = await csrfFetch(`${urlBase}/enviar`, {
        method: 'POST',
        headers: {
          Accept: 'application/json',
        },
      });

      const data = await res.json().catch(() => null);

      if (res.status === 423) {
        open = false;
        await onCerrado(
          data?.message ?? 'El acta ya fue firmada oficialmente en Intranet y el curso quedó cerrado.',
        );
        return;
      }

      if (res.status === 422) {
        errorMsg = data?.message ?? 'El acta no cumple todas las condiciones para ser enviada.';
        errorDetalles = data?.errores
          ? resumirPrecondiciones(data.errores as ActaPrecondicionesErrores)
          : [];
        sugiereRellenoEnError = Boolean(data?.sugiere_relleno_minimas);
        await onRefrescar();
        return;
      }

      if (res.status === 503) {
        errorEs503 = true;
        errorMsg =
          data?.message ??
          'Intranet/Oracle no respondió a tiempo. No se cerró el curso ni se perdió información local.';
        await onRefrescar();
        return;
      }

      if (!res.ok) {
        errorMsg =
          data?.message ??
          'No fue posible completar el envío hacia Oracle/Intranet. El intento quedó registrado en la bitácora.';
        await onRefrescar();
        return;
      }

      open = false;
      await onCompletado(data?.message ?? `Acta enviada correctamente (v${proximaVersion}).`);
    } catch {
      errorMsg = 'Error de comunicación con el servidor al intentar enviar el acta.';
    } finally {
      enviando = false;
    }
  }
</script>

<Dialog.Root bind:open>
  <Dialog.Content class="max-w-lg border-inst-linea bg-inst-tarjeta text-inst-ink">
    <Dialog.Header>
      <Dialog.Title class="font-inst-titulo text-lg font-bold text-inst-ink">
        {esReenvio ? `¿Reenviar Acta a Intranet (v${proximaVersion})?` : '¿Enviar Acta a Intranet (v1)?'}
      </Dialog.Title>
      <Dialog.Description class="text-sm text-inst-ink-2">
        {#if esReenvio}
          Se actualizará el acta abierta en Intranet sin duplicar cabeceras y se guardará una nueva versión en el historial.
        {:else}
          Se emitirá la primera versión del acta del curso hacia Intranet para su posterior firma oficial.
        {/if}
      </Dialog.Description>
    </Dialog.Header>

    <div class="space-y-3 py-1 text-sm">
      <div class="grid grid-cols-2 gap-2 rounded-md border border-inst-linea bg-inst-sutil p-3 sm:grid-cols-3">
        <div>
          <div class="text-xs text-inst-ink-3">Inscritos</div>
          <div class="text-base font-bold text-inst-ink">{resumenSituaciones.total}</div>
        </div>
        <div>
          <div class="text-xs text-inst-ink-3">Eximidos</div>
          <div class="text-base font-bold text-inst-ok">{resumenSituaciones.eximidos}</div>
        </div>
        <div>
          <div class="text-xs text-inst-ink-3">Aprob. examen</div>
          <div class="text-base font-bold text-inst-ok">{resumenSituaciones.aprobadosExamen}</div>
        </div>
        <div>
          <div class="text-xs text-inst-ink-3">Reprobados</div>
          <div class="text-base font-bold text-inst-error">{resumenSituaciones.reprobados}</div>
        </div>
        <div>
          <div class="text-xs text-inst-ink-3">A examen</div>
          <div class="text-base font-bold text-inst-warn">{resumenSituaciones.aExamen}</div>
        </div>
        <div>
          <div class="text-xs text-inst-ink-3">Incompletos</div>
          <div class="text-base font-bold text-inst-ink-2">{resumenSituaciones.incompletos}</div>
        </div>
      </div>

      <div class="space-y-2 rounded-md border border-inst-linea px-3 py-2.5 text-xs">
        <div class="flex flex-wrap items-center justify-between gap-2">
          <span class="font-medium text-inst-ink-2">Titular firmante principal en Oracle:</span>
          <span class="{chip} {precondiciones.rut_titular_principal ? tono.info : tono.error}">
            {#if titularPrincipal}
              {titularPrincipal.nombre_completo} · {precondiciones.rut_titular_principal ?? titularPrincipal.rut ?? 'Sin RUT'}
            {:else}
              {precondiciones.rut_titular_principal ?? 'No disponible'}
            {/if}
          </span>
        </div>

        {#if coTitulares.length > 0}
          <div class="border-t border-inst-linea pt-2 text-inst-ink-2">
            <span class="font-medium">Co-titulares firmantes ({coTitulares.length}):</span>
            <ul class="mt-1 mb-0 list-disc space-y-0.5 pl-4">
              {#each coTitulares as co (co.id_usuario)}
                <li>
                  {co.nombre_completo}
                  {#if co.rut}
                    <span class="text-inst-ink-3">({co.rut})</span>
                  {/if}
                </li>
              {/each}
            </ul>
          </div>
        {/if}

        {#if esRepresentacion}
          <div class="border-t border-inst-linea pt-2 font-medium text-inst-info">
            Envío por Administrador en representación del titular firmante (en Oracle figura el RUT del titular y en la bitácora UTAMED queda registrada tu actuación como Admin).
          </div>
        {/if}
      </div>

      {#if !precondiciones.enviable}
        <div class="{aviso} {avisoTono.warn}">
          <AlertTriangle size={18} class="mt-0.5 shrink-0 text-inst-warn" />
          <div class="min-w-0 flex-1 space-y-2">
            <p class="m-0 font-bold text-inst-ink">Aún no se cumplen todas las precondiciones para emitir:</p>
            <ul class="m-0 list-disc space-y-0.5 pl-4 text-inst-ink-2">
              {#each mensajesLocales as msg (msg)}
                <li>{msg}</li>
              {/each}
            </ul>
            {#if precondiciones.sugiere_relleno_minimas && puedeRellenarMinimas}
              <button type="button" class="{btnSecundario} {chico}" onclick={pasarARelleno}>
                Ir a rellenar faltantes con 1.0
              </button>
            {/if}
          </div>
        </div>
      {:else}
        <div class="{aviso} {avisoTono.info}">
          <Info size={18} class="mt-0.5 shrink-0 text-inst-info" />
          <p class="m-0 text-inst-ink-2">
            Mientras el acta no sea firmada oficialmente en Intranet, podrás seguir corrigiendo notas y reenviando una nueva versión.
          </p>
        </div>
      {/if}

      {#if errorMsg}
        <div class="{aviso} {errorEs503 ? avisoTono.warn : avisoTono.error}">
          <AlertTriangle size={18} class="mt-0.5 shrink-0 {errorEs503 ? 'text-inst-warn' : 'text-inst-error'}" />
          <div class="min-w-0 flex-1 space-y-1.5">
            <p class="m-0 font-bold {errorEs503 ? 'text-inst-warn' : 'text-inst-error'}">{errorMsg}</p>
            {#if errorDetalles.length > 0}
              <ul class="m-0 list-disc space-y-0.5 pl-4 text-inst-ink-2">
                {#each errorDetalles as det (det)}
                  <li>{det}</li>
                {/each}
              </ul>
            {/if}
            {#if sugiereRellenoEnError && puedeRellenarMinimas}
              <button type="button" class="{btnSecundario} {chico}" onclick={pasarARelleno}>
                Ir a rellenar faltantes con 1.0
              </button>
            {/if}
          </div>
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
        disabled={enviando || !precondiciones.enviable}
        onclick={confirmarEnvio}
      >
        {#if enviando}
          <Loader2 size={16} class="animate-spin" />
          Enviando acta...
        {:else}
          <Send size={16} />
          {esReenvio ? `Confirmar reenvío (v${proximaVersion})` : 'Confirmar envío (v1)'}
        {/if}
      </button>
    </Dialog.Footer>
  </Dialog.Content>
</Dialog.Root>
