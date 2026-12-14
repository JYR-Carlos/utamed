<script lang="ts">
  /**
   * Monitor de Cola de Actas y Trabajos en Segundo Plano —
   * /admin/actas/cola (FEAT-05.5).
   */
  import PageHeader from '@/components/admin/PageHeader.svelte';
  import * as Dialog from '@/components/ui/dialog';
  import AdminLayout from '@/layouts/AdminLayout.svelte';
  import {
    formatearFechaHora,
    type ActaColaGlobalFallido,
    type ActaColaGlobalPayload,
  } from '@/lib/actaDocente';
  import { csrfFetch } from '@/lib/csrf';
  import {
    aviso,
    avisoTono,
    btnPrimario,
    btnSecundario,
    chico,
    chip,
    etiqueta,
    tarjeta,
    tarjetaCabecera,
    titulo,
    tono,
  } from '@/lib/inst';
  import { sondear } from '@/lib/sondeo';
  import type { BreadcrumbItem } from '@/types';
  import { Link } from '@inertiajs/svelte';
  import {
    AlertTriangle,
    ArrowLeft,
    ExternalLink,
    Loader2,
    RefreshCw,
    RotateCcw,
    Trash2,
  } from 'lucide-svelte';
  import { Toaster, toast } from 'svelte-sonner';

  let props: ActaColaGlobalPayload = $props();

  let datosActualizados = $state<ActaColaGlobalPayload | null>(null);
  const datos = $derived(datosActualizados ?? props);

  $effect(() => {
    props;
    datosActualizados = null;
  });

  let soloActas = $state(true);
  $effect(() => {
    soloActas = datos.solo_actas;
  });

  let cargando = $state(false);
  let procesandoAccion = $state(false);
  let dialogoAbierto = $state(false);
  let accionPendiente = $state<{
    tipo: 'reintentar' | 'descartar';
    item: ActaColaGlobalFallido;
  } | null>(null);
  let errorDialogo = $state<string | null>(null);

  const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Inicio', href: '/admin/dashboard' },
    { title: 'Cursos Ofertados', href: '/admin/cursos' },
    { title: 'Cola de Actas', href: '/admin/actas/cola' },
  ];

  async function cargarCola(filtroSoloActas = soloActas) {
    cargando = true;
    try {
      const res = await csrfFetch(`/admin/actas/cola?solo_actas=${filtroSoloActas ? 1 : 0}`, {
        headers: { Accept: 'application/json' },
      });
      if (!res.ok) {
        toast.error('No se pudo actualizar el estado de la cola.');
        return;
      }
      datosActualizados = (await res.json()) as ActaColaGlobalPayload;
    } catch {
      toast.error('Error de conexión al consultar la cola.');
    } finally {
      cargando = false;
    }
  }

  $effect(() => {
    if (datos.resumen.pendientes === 0) return;
    const detener = sondear(() => cargarCola(soloActas), { intervalo: 5_000, alEmpezar: false });
    return () => detener();
  });

  function cambiarFiltro(valor: boolean) {
    soloActas = valor;
    cargarCola(valor);
  }

  function abrirConfirmacion(tipo: 'reintentar' | 'descartar', item: ActaColaGlobalFallido) {
    accionPendiente = { tipo, item };
    errorDialogo = null;
    dialogoAbierto = true;
  }

  async function confirmarAccion() {
    if (!accionPendiente || procesandoAccion) return;
    procesandoAccion = true;
    errorDialogo = null;

    const { tipo, item } = accionPendiente;
    const url =
      tipo === 'reintentar'
        ? `/admin/actas/cola/fallidos/${encodeURIComponent(item.uuid)}/reintentar`
        : `/admin/actas/cola/fallidos/${encodeURIComponent(item.uuid)}`;

    try {
      const res = await csrfFetch(url, {
        method: tipo === 'reintentar' ? 'POST' : 'DELETE',
        headers: { Accept: 'application/json' },
      });
      const body = await res.json().catch(() => null);

      if (!res.ok) {
        errorDialogo =
          body?.message ??
          (tipo === 'reintentar'
            ? 'No fue posible reencolar el trabajo fallido.'
            : 'No fue posible descartar el trabajo fallido.');
        return;
      }

      dialogoAbierto = false;
      accionPendiente = null;
      toast.success(
        body?.message ??
          (tipo === 'reintentar'
            ? 'Trabajo fallido reencolado correctamente.'
            : 'Trabajo fallido descartado correctamente.'),
      );
      await cargarCola(soloActas);
    } catch {
      errorDialogo = 'Error de comunicación con el servidor.';
    } finally {
      procesandoAccion = false;
    }
  }
</script>

<svelte:head>
  <title>Monitor de Cola de Actas | Admin UTAmed</title>
</svelte:head>

<AdminLayout {breadcrumbs} width="wide">
  <div class="space-y-5">
    <PageHeader
      title="Monitor de Cola de Actas"
      subtitle="Trabajos de recálculo de pre-actas y cola de tareas en segundo plano."
    >
      {#snippet secondaryActions()}
        <Link href="/admin/cursos" class="btn btn-neutral">
          <ArrowLeft size={15} />
          Cursos Ofertados
        </Link>
      {/snippet}
      {#snippet primaryAction()}
        <button
          type="button"
          class="btn btn-primary"
          disabled={cargando}
          onclick={() => cargarCola(soloActas)}
        >
          {#if cargando}
            <Loader2 size={15} class="animate-spin" />
            Actualizando...
          {:else}
            <RefreshCw size={15} />
            Actualizar
          {/if}
        </button>
      {/snippet}
    </PageHeader>

    <!-- Barra de filtro y resumen -->
    <div class="flex flex-wrap items-center justify-between gap-3">
      <div class="inline-flex rounded-lg bg-gray-100 p-0.5">
        <button
          type="button"
          onclick={() => cambiarFiltro(true)}
          class="cursor-pointer rounded-md px-3.5 py-1.5 text-sm font-medium transition-all {soloActas
            ? 'bg-white text-gray-900 shadow-sm'
            : 'text-gray-500 hover:text-gray-700'}"
        >
          Solo actas
        </button>
        <button
          type="button"
          onclick={() => cambiarFiltro(false)}
          class="cursor-pointer rounded-md px-3.5 py-1.5 text-sm font-medium transition-all {!soloActas
            ? 'bg-white text-gray-900 shadow-sm'
            : 'text-gray-500 hover:text-gray-700'}"
        >
          Toda la cola
        </button>
      </div>

      <div class="flex flex-wrap gap-2 text-xs">
        <span class="{chip} {tono.info}">Pendientes: {datos.resumen.pendientes}</span>
        <span class="{chip} {tono.ok}">En proceso: {datos.resumen.procesando}</span>
        <span class="{chip} {datos.resumen.fallidos > 0 ? tono.error : tono.off}">
          Fallidos: {datos.resumen.fallidos}
        </span>
      </div>
    </div>

    <!-- Trabajos pendientes / en proceso -->
    <section class={tarjeta}>
      <div class={tarjetaCabecera}>
        <div class="min-w-0 flex-1">
          <h2 class="{titulo} m-0 text-base text-inst-ink">Trabajos en cola (pendientes y en proceso)</h2>
          <p class="mt-0.5 mb-0 text-xs text-inst-ink-2">
            Mostrando {datos.pendientes.length} trabajo(s) en tabla <code>jobs</code>.
          </p>
        </div>
      </div>

      <div class="overflow-x-auto">
        {#if datos.pendientes.length === 0}
          <div class="p-6 text-center text-sm text-inst-ink-2">
            No hay trabajos pendientes {soloActas ? 'de actas ' : ''}en la cola en este momento.
          </div>
        {:else}
          <table class="w-full border-collapse text-left text-sm">
            <thead>
              <tr class="border-b border-inst-linea bg-inst-sutil">
                <th class="px-4 py-2.5 {etiqueta}">Trabajo</th>
                <th class="px-3 py-2.5 {etiqueta}">Curso</th>
                <th class="px-3 py-2.5 {etiqueta}">Cola</th>
                <th class="px-3 py-2.5 {etiqueta}">Estado</th>
                <th class="px-3 py-2.5 text-right {etiqueta}">Intentos</th>
                <th class="px-4 py-2.5 text-right {etiqueta}">Encolado</th>
              </tr>
            </thead>
            <tbody>
              {#each datos.pendientes as job (job.id)}
                <tr class="border-b border-inst-linea last:border-b-0 hover:bg-inst-sutil/60">
                  <td class="px-4 py-3">
                    <div class="font-medium text-inst-ink">{job.job}</div>
                    {#if job.uuid}
                      <div class="font-mono text-[11px] text-inst-ink-3">{job.uuid}</div>
                    {/if}
                  </td>
                  <td class="px-3 py-3">
                    {#if job.curso}
                      <Link
                        href={`/admin/cursos/${job.curso.id_curso}/acta`}
                        class="inline-flex items-center gap-1 font-medium text-blue-700 hover:underline"
                      >
                        {job.curso.etiqueta}
                        <ExternalLink size={12} />
                      </Link>
                    {:else if job.id_curso}
                      <Link
                        href={`/admin/cursos/${job.id_curso}/acta`}
                        class="inline-flex items-center gap-1 text-blue-700 hover:underline"
                      >
                        Curso #{job.id_curso}
                        <ExternalLink size={12} />
                      </Link>
                    {:else}
                      <span class="text-inst-ink-3">—</span>
                    {/if}
                  </td>
                  <td class="px-3 py-3">
                    <span class="{chip} {tono.off}">{job.queue}</span>
                  </td>
                  <td class="px-3 py-3">
                    <span class="{chip} {job.estado === 'procesando' ? tono.ok : tono.info}">
                      {job.estado === 'procesando' ? 'Procesando' : 'Pendiente'}
                    </span>
                  </td>
                  <td class="px-3 py-3 text-right tabular-nums text-inst-ink">{job.attempts}</td>
                  <td class="px-4 py-3 text-right text-xs text-inst-ink-2">
                    {formatearFechaHora(job.created_at)}
                  </td>
                </tr>
              {/each}
            </tbody>
          </table>
        {/if}
      </div>
    </section>

    <!-- Trabajos fallidos -->
    <section class={tarjeta}>
      <div class={tarjetaCabecera}>
        <div class="min-w-0 flex-1">
          <h2 class="{titulo} m-0 text-base text-inst-ink">Trabajos fallidos (<code>failed_jobs</code>)</h2>
          <p class="mt-0.5 mb-0 text-xs text-inst-ink-2">
            Mostrando {datos.fallidos.length} trabajo(s) con error.
          </p>
        </div>
      </div>

      <div class="overflow-x-auto">
        {#if datos.fallidos.length === 0}
          <div class="p-6 text-center text-sm text-inst-ink-2">
            No se registran trabajos fallidos {soloActas ? 'de actas ' : ''}actualmente.
          </div>
        {:else}
          <table class="w-full border-collapse text-left text-sm">
            <thead>
              <tr class="border-b border-inst-linea bg-inst-sutil">
                <th class="px-4 py-2.5 {etiqueta}">Trabajo</th>
                <th class="px-3 py-2.5 {etiqueta}">Curso</th>
                <th class="px-3 py-2.5 {etiqueta}">Error resumido</th>
                <th class="px-3 py-2.5 {etiqueta}">Falló el</th>
                <th class="px-4 py-2.5 text-right {etiqueta}">Acciones</th>
              </tr>
            </thead>
            <tbody>
              {#each datos.fallidos as fallo (fallo.uuid)}
                <tr class="border-b border-inst-linea last:border-b-0 hover:bg-inst-sutil/60">
                  <td class="px-4 py-3">
                    <div class="font-medium text-inst-ink">{fallo.job}</div>
                    <div class="font-mono text-[11px] text-inst-ink-3">{fallo.uuid}</div>
                  </td>
                  <td class="px-3 py-3">
                    {#if fallo.curso}
                      <Link
                        href={`/admin/cursos/${fallo.curso.id_curso}/acta`}
                        class="inline-flex items-center gap-1 font-medium text-blue-700 hover:underline"
                      >
                        {fallo.curso.etiqueta}
                        <ExternalLink size={12} />
                      </Link>
                    {:else if fallo.id_curso}
                      <Link
                        href={`/admin/cursos/${fallo.id_curso}/acta`}
                        class="inline-flex items-center gap-1 text-blue-700 hover:underline"
                      >
                        Curso #{fallo.id_curso}
                        <ExternalLink size={12} />
                      </Link>
                    {:else}
                      <span class="text-inst-ink-3">—</span>
                    {/if}
                  </td>
                  <td class="max-w-md px-3 py-3 text-xs text-inst-error">
                    <p class="m-0 line-clamp-3 break-words">{fallo.error_resumen}</p>
                  </td>
                  <td class="px-3 py-3 text-xs text-inst-ink-2">
                    {formatearFechaHora(fallo.failed_at)}
                  </td>
                  <td class="px-4 py-3 text-right">
                    <div class="inline-flex flex-wrap justify-end gap-1.5">
                      <button
                        type="button"
                        class="{btnSecundario} {chico}"
                        onclick={() => abrirConfirmacion('reintentar', fallo)}
                      >
                        <RotateCcw size={13} />
                        Reintentar
                      </button>
                      <button
                        type="button"
                        class="{btnSecundario} {chico} text-inst-error"
                        onclick={() => abrirConfirmacion('descartar', fallo)}
                      >
                        <Trash2 size={13} />
                        Descartar
                      </button>
                    </div>
                  </td>
                </tr>
              {/each}
            </tbody>
          </table>
        {/if}
      </div>
    </section>
  </div>

  <Dialog.Root bind:open={dialogoAbierto}>
    <Dialog.Content class="max-w-md border-inst-linea bg-inst-tarjeta text-inst-ink">
      <Dialog.Header>
        <Dialog.Title class="font-inst-titulo text-lg font-bold text-inst-ink">
          {accionPendiente?.tipo === 'reintentar'
            ? '¿Reintentar trabajo fallido?'
            : '¿Descartar trabajo fallido?'}
        </Dialog.Title>
        <Dialog.Description class="text-sm text-inst-ink-2">
          {#if accionPendiente?.tipo === 'reintentar'}
            El trabajo volverá a encolarse para su ejecución en segundo plano.
          {:else}
            Esta acción elimina permanentemente el registro de <code>failed_jobs</code> y no se puede deshacer.
          {/if}
        </Dialog.Description>
      </Dialog.Header>

      {#if accionPendiente}
        <div class="space-y-2 py-1 text-xs">
          <div class="rounded-md border border-inst-linea bg-inst-sutil p-3 space-y-1">
            <div><strong>Trabajo:</strong> {accionPendiente.item.job}</div>
            <div><strong>UUID:</strong> <code>{accionPendiente.item.uuid}</code></div>
            {#if accionPendiente.item.curso}
              <div><strong>Curso:</strong> {accionPendiente.item.curso.etiqueta}</div>
            {/if}
            <div class="text-inst-error">
              <strong>Error:</strong> {accionPendiente.item.error_resumen}
            </div>
          </div>

          {#if errorDialogo}
            <div class="{aviso} {avisoTono.error}">
              <AlertTriangle size={16} class="mt-0.5 shrink-0 text-inst-error" />
              <p class="m-0 text-inst-error">{errorDialogo}</p>
            </div>
          {/if}
        </div>
      {/if}

      <Dialog.Footer class="flex flex-wrap justify-end gap-2 pt-2">
        <button
          type="button"
          class="{btnSecundario} {chico}"
          disabled={procesandoAccion}
          onclick={() => (dialogoAbierto = false)}
        >
          Cancelar
        </button>
        <button
          type="button"
          class="{btnPrimario} {chico}"
          disabled={procesandoAccion}
          onclick={confirmarAccion}
        >
          {#if procesandoAccion}
            <Loader2 size={15} class="animate-spin" />
            Procesando...
          {:else if accionPendiente?.tipo === 'reintentar'}
            <RotateCcw size={15} />
            Confirmar reintento
          {:else}
            <Trash2 size={15} />
            Confirmar descarte
          {/if}
        </button>
      </Dialog.Footer>
    </Dialog.Content>
  </Dialog.Root>

  <Toaster richColors position="bottom-right" />
</AdminLayout>
