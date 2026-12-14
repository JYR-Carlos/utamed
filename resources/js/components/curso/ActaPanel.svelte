<script lang="ts">
  /**
   * Panel compartido de Pre-Acta, Verificación Externa y Emisión del curso
   * (usado en /docente/cursos/{curso}/acta y /admin/cursos/{curso}/acta).
   */
  import { Link } from '@inertiajs/svelte';
  import {
    etiquetaEstadoActa,
    etiquetaMotivoAnulacion,
    etiquetaSituacionActa,
    etiquetaTipoEventoActa,
    formatearFechaHora,
    formatearNota,
    formatearPorcentaje,
    resumirPrecondiciones,
    type ActaShowPayload,
  } from '@/lib/actaDocente';
  import { csrfFetch } from '@/lib/csrf';
  import {
    aviso,
    avisoTono,
    btnPrimario,
    btnSecundario,
    campo,
    chico,
    chip,
    cuerpo,
    etiqueta,
    tarjeta,
    tarjetaCabecera,
    titulo,
    tono,
  } from '@/lib/inst';
  import { sondear } from '@/lib/sondeo';
  import ActaEnviarModal from '@/pages/docente/components/ActaEnviarModal.svelte';
  import ActaRellenarMinimasModal from '@/pages/docente/components/ActaRellenarMinimasModal.svelte';
  import {
    AlertTriangle,
    ArrowLeft,
    CheckCircle2,
    ChevronDown,
    ExternalLink,
    FileCheck2,
    Info,
    Loader2,
    Lock,
    RefreshCw,
    Search,
    Send,
    ShieldCheck,
  } from 'lucide-svelte';
  import { Toaster, toast } from 'svelte-sonner';

  interface Props {
    initialData: ActaShowPayload;
    rutaBase: string;
    rutaVolver: string;
    etiquetaVolver: string;
    modoAdmin?: boolean;
    hrefMonitorCola?: string;
  }

  let {
    initialData,
    rutaBase,
    rutaVolver,
    etiquetaVolver,
    modoAdmin = false,
    hrefMonitorCola,
  }: Props = $props();

  // Permite refrescar datos vía JSON manteniendo compatibilidad con visitas Inertia.
  let datosActualizados = $state<ActaShowPayload | null>(null);
  const datos = $derived(datosActualizados ?? initialData);

  $effect(() => {
    initialData;
    datosActualizados = null;
  });

  let busqueda = $state('');
  let filtroSituacion = $state<string>('TODAS');
  let recalculando = $state(false);
  let verificandoExterno = $state(false);
  let modalRellenoAbierto = $state(false);
  let modalEnviarAbierto = $state(false);

  const idCurso = $derived(datos.curso.id_curso);
  const versionActual = $derived(datos.acta?.version_actual ?? 0);
  const estadoActaBadge = $derived(
    etiquetaEstadoActa(datos.curso.estado_acta, versionActual, datos.curso.esta_cerrado),
  );
  const mensajesPrecondiciones = $derived(resumirPrecondiciones(datos.precondiciones.errores));
  const esRepresentacion = $derived(Boolean(datos.es_admin_representacion));
  const titularesFirmantes = $derived(datos.precondiciones.titulares_firmantes ?? []);
  const esModoConsulta = $derived(
    !modoAdmin &&
      !datos.curso.esta_cerrado &&
      !datos.permisos.puede_enviar &&
      !datos.permisos.puede_rellenar_minimas,
  );

  const resumenConteos = $derived.by(() => {
    const conteo = {
      total: datos.estudiantes.length,
      eximidos: 0,
      aprobadosExamen: 0,
      aExamen: 0,
      reprobados: 0,
      incompletos: 0,
    };
    for (const est of datos.estudiantes) {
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

  const estudiantesFiltrados = $derived.by(() => {
    const q = busqueda.trim().toLowerCase();
    return datos.estudiantes.filter((est) => {
      if (q !== '') {
        const matchNombre = est.nombre_completo.toLowerCase().includes(q);
        const matchRut = (est.rut ?? '').toLowerCase().includes(q);
        if (!matchNombre && !matchRut) return false;
      }

      if (filtroSituacion === 'PENDIENTES') {
        return est.notas_pendientes_count > 0 || est.situacion_acta === 'INCOMPLETO';
      }
      if (filtroSituacion === 'REPROBADOS') {
        return (
          est.situacion_acta === 'REPROBADO_NOTA' ||
          est.situacion_acta === 'REPROBADO_INASISTENCIA' ||
          est.situacion_acta === 'REPROBADO_EXAMEN'
        );
      }
      if (filtroSituacion !== 'TODAS') {
        return est.situacion_acta === filtroSituacion;
      }
      return true;
    });
  });

  async function refrescarDatos() {
    const res = await csrfFetch(rutaBase, {
      headers: { Accept: 'application/json' },
    });
    if (!res.ok) return;
    const payload = (await res.json()) as ActaShowPayload;
    datosActualizados = payload;
  }

  // Sondeo ligero mientras exista al menos un trabajo de pre-acta en cola para este curso.
  $effect(() => {
    if (!datos.cola.tiene_pendientes) return;
    const detener = sondear(refrescarDatos, { intervalo: 4_000, alEmpezar: false });
    return () => detener();
  });

  async function solicitarRecalculo() {
    if (recalculando || !datos.permisos.puede_recalcular) return;
    recalculando = true;
    try {
      const res = await csrfFetch(`${rutaBase}/recalcular`, {
        method: 'POST',
        headers: { Accept: 'application/json' },
      });
      const data = await res.json().catch(() => null);

      if (res.status === 423) {
        toast.error(data?.message ?? 'El curso se encuentra cerrado oficialmente en Intranet.');
        await refrescarDatos();
        return;
      }

      if (!res.ok) {
        toast.error(data?.message ?? 'No se pudo encolar el recálculo de la pre-acta.');
        return;
      }

      toast.success(data?.message ?? 'Recálculo de pre-acta encolado.');
      await refrescarDatos();
    } catch {
      toast.error('Error de conexión al solicitar el recálculo.');
    } finally {
      recalculando = false;
    }
  }

  async function verificarEstadoExterno() {
    if (verificandoExterno || !datos.permisos.puede_verificar_estado) return;
    verificandoExterno = true;
    try {
      const res = await csrfFetch(`${rutaBase}/verificar-estado`, {
        method: 'POST',
        headers: { Accept: 'application/json' },
      });
      const data = await res.json().catch(() => null);

      if (res.status === 503) {
        toast.error(
          data?.message ??
            'Intranet/Oracle no respondió al consultar el estado del acta. Intenta nuevamente más tarde.',
        );
        return;
      }

      if (!res.ok) {
        toast.error(data?.message ?? 'No fue posible verificar el estado externo en Intranet.');
        return;
      }

      if (data?.estado_externo?.cerrada_oficialmente) {
        toast.success(
          data?.message ?? 'Se detectó cierre oficial en Intranet; el curso quedó cerrado.',
        );
      } else {
        toast.info(data?.message ?? 'El acta aún figura abierta en Intranet.');
      }

      await refrescarDatos();
    } catch {
      toast.error('Error de conexión al consultar Intranet.');
    } finally {
      verificandoExterno = false;
    }
  }

  async function onAccionCompletada(mensaje: string) {
    toast.success(mensaje);
    await refrescarDatos();
  }

  async function onCursoCerrado(mensaje: string) {
    toast.error(mensaje);
    await refrescarDatos();
  }
</script>

<div class={cuerpo}>
  <div class="flex flex-wrap items-center justify-between gap-3">
    <Link href={rutaVolver} class="{btnSecundario} {chico}">
      <ArrowLeft size={16} />
      {etiquetaVolver}
    </Link>

    <div class="flex flex-wrap items-center gap-2">
      {#if datos.permisos.puede_recalcular}
        <button
          type="button"
          class="{btnSecundario} {chico}"
          disabled={recalculando || datos.curso.esta_cerrado}
          onclick={solicitarRecalculo}
        >
          {#if recalculando}
            <Loader2 size={15} class="animate-spin" />
            Encolando...
          {:else}
            <RefreshCw size={15} />
            Recalcular pre-acta
          {/if}
        </button>
      {/if}

      {#if datos.permisos.puede_verificar_estado}
        <button
          type="button"
          class="{btnSecundario} {chico}"
          disabled={verificandoExterno}
          onclick={verificarEstadoExterno}
        >
          {#if verificandoExterno}
            <Loader2 size={15} class="animate-spin" />
            Consultando Intranet...
          {:else}
            <ShieldCheck size={15} />
            Verificar firma en Intranet
          {/if}
        </button>
      {/if}

      {#if datos.permisos.puede_rellenar_minimas}
        <button
          type="button"
          class="{btnSecundario} {chico}"
          disabled={datos.curso.esta_cerrado}
          onclick={() => (modalRellenoAbierto = true)}
        >
          <FileCheck2 size={15} />
          Rellenar faltantes con 1.0
        </button>
      {/if}

      {#if datos.permisos.puede_enviar}
        <button
          type="button"
          class="{btnPrimario} {chico}"
          disabled={datos.curso.esta_cerrado}
          onclick={() => (modalEnviarAbierto = true)}
        >
          <Send size={15} />
          {versionActual > 0 ? `Reenviar Acta (v${versionActual + 1})` : 'Enviar Acta'}
        </button>
      {/if}
    </div>
  </div>

  <!-- Cabecera de estado del acta -->
  <section class={tarjeta}>
    <div class={tarjetaCabecera}>
      <div class="min-w-0 flex-1">
        <div class="flex flex-wrap items-center gap-2">
          <h2 class="{titulo} m-0 text-lg text-inst-ink">Estado de Pre-Acta</h2>
          <span class="{chip} {tono[estadoActaBadge.tono]}">{estadoActaBadge.texto}</span>
          {#if datos.curso.esta_cerrado}
            <span class="{chip} {tono.solido}">
              <Lock size={12} />
              Solo lectura
            </span>
          {/if}
          
        </div>
        <p class="mt-1 mb-0 text-xs text-inst-ink-2">
          Último cálculo: {formatearFechaHora(datos.acta?.fecha_ultima_preacta)} · Último envío:
          {formatearFechaHora(datos.acta?.fecha_ultimo_envio)}
          {#if datos.acta?.cba_id_oracle}
            · CBA_ID Oracle: <strong>{datos.acta.cba_id_oracle}</strong>
          {/if}
          {#if datos.acta?.cur_codigo_oracle ?? datos.precondiciones.cur_codigo_oracle}
            · CUR_CODIGO: <strong>
              {datos.acta?.cur_codigo_oracle ?? datos.precondiciones.cur_codigo_oracle}
            </strong>
          {/if}
        </p>
      </div>

      <div class="flex flex-wrap gap-2 text-xs">
        <span class="{chip} {tono.off}">Inscritos: {resumenConteos.total}</span>
        <span class="{chip} {tono.ok}">Eximidos: {resumenConteos.eximidos}</span>
        <span class="{chip} {tono.ok}">Aprob. examen: {resumenConteos.aprobadosExamen}</span>
        <span class="{chip} {tono.warn}">A examen: {resumenConteos.aExamen}</span>
        <span class="{chip} {tono.error}">Reprobados: {resumenConteos.reprobados}</span>
        <span class="{chip} {tono.off}">Incompletos: {resumenConteos.incompletos}</span>
      </div>
    </div>

    <div class="space-y-3 p-4.5">
      {#if titularesFirmantes.length > 0 && esRepresentacion}
        <ul class="m-0 list-disc space-y-0.5 pl-4 text-xs">
          <span class="">Titulares Firmantes</span>
          {#each titularesFirmantes as tit (tit.id_usuario)}
            <li>
              <strong>{tit.nombre_completo}</strong>
              {#if tit.rut}({tit.rut}){/if}
              {#if tit.es_principal}· Titular principal{/if}
            </li>
          {/each}
        </ul>
      {/if}

      {#if datos.curso.esta_cerrado}
        <div class="{aviso} {avisoTono.info}">
          <Lock size={18} class="mt-0.5 shrink-0 text-inst-info" />
          <div class="min-w-0 flex-1">
            <p class="m-0 font-bold text-inst-ink">Curso cerrado por firma oficial en Intranet</p>
            <p class="mt-0.5 mb-0 text-inst-ink-2">
              Cerrado el {formatearFechaHora(
                datos.curso.fecha_cierre ?? datos.acta?.fecha_firma_externa,
              )}. No se admiten nuevos recálculos, rellenos ni reenvíos.
            </p>
          </div>
        </div>
      {/if}

      {#if esRepresentacion && !datos.curso.esta_cerrado}
        <div class="{aviso} {avisoTono.info}">
          <Info size={18} class="mt-0.5 shrink-0 text-inst-info" />
          <div class="min-w-0 flex-1 space-y-1 text-inst-ink-2">
            <p class="m-0 font-bold text-inst-ink">
              Operación administrativa en representación del docente titular
            </p>
            <p class="m-0">
              OJO! Las acciones de relleno con 1.0 y emisión hacia Intranet se ejecutarán en
              representación de los titulares firmantes.
            </p>
          </div>
        </div>
      {/if}

      {#if esModoConsulta}
        <div class="{aviso} {avisoTono.info}">
          <Info size={18} class="mt-0.5 shrink-0 text-inst-info" />
          <p class="m-0 text-inst-ink-2">
            Estás viendo la pre-acta en <strong>modo consulta</strong>. El relleno de notas mínimas
            y la emisión del acta hacia Intranet corresponden exclusivamente a los docentes
            titulares firmantes del curso.
          </p>
        </div>
      {/if}

      {#if datos.cola.tiene_pendientes}
        <div class="{aviso} {avisoTono.info}">
          <Loader2 size={18} class="mt-0.5 shrink-0 animate-spin text-inst-info" />
          <div class="min-w-0 flex-1">
            <p class="m-0 font-bold text-inst-ink">
              Recalculando pre-acta en cola ({datos.cola.en_proceso
                ? 'procesando ahora'
                : 'en espera'})...
            </p>
            <p class="mt-0.5 mb-0 text-xs text-inst-ink-2">
              Hay {datos.cola.pendientes_count} trabajo(s) pendiente(s) para este curso. La tabla se actualizará
              automáticamente al finalizar.
            </p>
          </div>
          {#if hrefMonitorCola}
            <Link href={hrefMonitorCola} class="{btnSecundario} {chico}">
              <ExternalLink size={14} />
              Ver cola
            </Link>
          {/if}
        </div>
      {/if}

      {#if datos.cola.fallidos_count > 0}
        <div class="{aviso} {avisoTono.error}">
          <AlertTriangle size={18} class="mt-0.5 shrink-0 text-inst-error" />
          <div class="min-w-0 flex-1">
            <p class="m-0 font-bold text-inst-error">
              Se registraron {datos.cola.fallidos_count} trabajo(s) fallido(s) al recalcular la pre-acta
            </p>
            {#if datos.cola.fallidos[0]}
              <p class="mt-0.5 mb-0 text-xs text-inst-ink-2">
                Último error ({formatearFechaHora(datos.cola.fallidos[0].failed_at)}): {datos.cola
                  .fallidos[0].error_resumen}
              </p>
            {/if}
          </div>
          {#if hrefMonitorCola}
            <Link href={hrefMonitorCola} class="{btnSecundario} {chico}">
              <ExternalLink size={14} />
              Gestionar en cola
            </Link>
          {/if}
        </div>
      {/if}

      {#if !datos.curso.esta_cerrado}
        {#if datos.precondiciones.enviable}
          <div class="{aviso} {avisoTono.ok}">
            <CheckCircle2 size={18} class="mt-0.5 shrink-0 text-inst-ok" />
            <p class="m-0 text-inst-ink">
              Todas las precondiciones locales están completas (sumativas al 100%, sin notas
              faltantes). El acta está lista para enviarse a Intranet.
            </p>
          </div>
        {:else}
          <div class="{aviso} {avisoTono.warn}">
            <AlertTriangle size={18} class="mt-0.5 shrink-0 text-inst-warn" />
            <div class="min-w-0 flex-1 space-y-2">
              <p class="m-0 font-bold text-inst-ink">
                Requisitos pendientes antes de emitir el acta:
              </p>
              <ul class="m-0 list-disc space-y-0.5 pl-4 text-inst-ink-2">
                {#each mensajesPrecondiciones as msg (msg)}
                  <li>{msg}</li>
                {/each}
              </ul>
              {#if datos.precondiciones.sugiere_relleno_minimas && datos.permisos.puede_rellenar_minimas}
                <button
                  type="button"
                  class="{btnSecundario} {chico}"
                  onclick={() => (modalRellenoAbierto = true)}
                >
                  <FileCheck2 size={15} />
                  Rellenar notas faltantes con 1.0
                </button>
              {/if}
            </div>
          </div>
        {/if}
      {/if}
    </div>
  </section>

  <!-- Tabla de estudiantes -->
  <section class={tarjeta}>
    <div class={tarjetaCabecera}>
      <div class="min-w-0 flex-1">
        <h3 class="{titulo} m-0 text-base text-inst-ink">Nómina y calificaciones de Pre-Acta</h3>
        <p class="mt-0.5 mb-0 text-xs text-inst-ink-2">
          Mostrando {estudiantesFiltrados.length} de {datos.estudiantes.length} estudiante(s) inscritos.
        </p>
      </div>

      <div class="flex flex-wrap items-center gap-2">
        <div class="relative min-w-[210px]">
          <Search
            size={15}
            class="pointer-events-none absolute top-1/2 left-3 -translate-y-1/2 text-inst-ink-3"
          />
          <input
            type="search"
            bind:value={busqueda}
            placeholder="Buscar por nombre o RUT..."
            aria-label="Buscar estudiante por nombre o RUT"
            class="{campo} pl-9"
          />
        </div>

        <select
          bind:value={filtroSituacion}
          aria-label="Filtrar por situación de acta"
          class="{campo} w-auto min-w-[180px]"
        >
          <option value="TODAS">Todas las situaciones</option>
          <option value="PENDIENTES">Con pendientes / Incompletos</option>
          <option value="A_EXAMEN">A examen</option>
          <option value="EXIMIDO">Eximidos</option>
          <option value="APROBADO_EXAMEN">Aprobados (examen)</option>
          <option value="REPROBADOS">Reprobados</option>
        </select>
      </div>
    </div>

    <div class="overflow-x-auto">
      {#if estudiantesFiltrados.length === 0}
        <div class="p-6 text-center text-inst-ink-2">
          {datos.estudiantes.length === 0
            ? 'No hay estudiantes inscritos en este curso.'
            : 'Ningún estudiante coincide con el filtro aplicado.'}
        </div>
      {:else}
        <table class="w-full border-collapse text-left text-sm">
          <thead>
            <tr class="border-b border-inst-linea bg-inst-sutil">
              <th class="px-4 py-2.5 {etiqueta}">Estudiante</th>
              <th class="px-3 py-2.5 text-right {etiqueta}">PP</th>
              <th class="px-3 py-2.5 text-right {etiqueta}">NP</th>
              <th class="px-3 py-2.5 text-right {etiqueta}">Examen</th>
              <th class="px-3 py-2.5 text-right {etiqueta}">Asistencia</th>
              <th class="px-3 py-2.5 text-right {etiqueta}">PF</th>
              <th class="px-3 py-2.5 {etiqueta}">Situación</th>
              <th class="px-4 py-2.5 text-right {etiqueta}">Pendientes</th>
            </tr>
          </thead>
          <tbody>
            {#each estudiantesFiltrados as est (est.id_inscripcion_curso)}
              {@const sit = etiquetaSituacionActa(est.situacion_acta)}
              <tr class="border-b border-inst-linea last:border-b-0 hover:bg-inst-sutil/60">
                <td class="px-4 py-3">
                  <div class="font-bold text-inst-ink">{est.nombre_completo}</div>
                  <div class="text-xs text-inst-ink-3">{est.rut ?? 'Sin RUT'}</div>
                </td>
                <td class="px-3 py-3 text-right tabular-nums text-inst-ink">
                  {formatearNota(est.promedio_parcial, 2)}
                </td>
                <td class="px-3 py-3 text-right tabular-nums text-inst-ink">
                  <span class={est.tiene_rojo_sumativo ? tono.error : ''}>
                    {formatearNota(est.nota_presentacion, 1)}
                  </span>
                </td>
                <td class="px-3 py-3 text-right tabular-nums">
                  {#if est.examen_anulado}
                    <div class="inline-flex flex-col items-end gap-0.5">
                      <span class="text-inst-ink-3 line-through">
                        {formatearNota(est.nota_examen, 1)}
                      </span>
                      <span
                        class="{chip} {tono.warn}"
                        title={etiquetaMotivoAnulacion(est.motivo_anulacion_examen)}
                      >
                        Anulado
                      </span>
                      <span
                        class="mt-0.5 block max-w-[160px] text-right text-[11px] leading-tight text-inst-ink-2 md:hidden"
                      >
                        {etiquetaMotivoAnulacion(est.motivo_anulacion_examen)}
                      </span>
                    </div>
                  {:else}
                    <span class="text-inst-ink">{formatearNota(est.nota_examen, 1)}</span>
                  {/if}
                </td>
                <td class="px-3 py-3 text-right tabular-nums text-inst-ink">
                  {formatearPorcentaje(est.porcentaje_asistencia)}
                </td>
                <td class="px-3 py-3 text-right font-bold tabular-nums text-inst-ink">
                  {formatearNota(est.promedio_final, 1)}
                </td>
                <td class="px-3 py-3">
                  <span class="{chip} {tono[sit.tono]}">{sit.texto}</span>
                </td>
                <td class="px-4 py-3 text-right tabular-nums">
                  {#if est.notas_pendientes_count > 0}
                    <span class="{chip} {tono.warn}">{est.notas_pendientes_count}</span>
                  {:else}
                    <span class="text-inst-ink-3">0</span>
                  {/if}
                </td>
              </tr>
            {/each}
          </tbody>
        </table>
      {/if}
    </div>
  </section>

  <!-- Historial de envíos (colapsable) -->
  <details class="{tarjeta} group">
    <summary class="{tarjetaCabecera} cursor-pointer list-none select-none hover:bg-inst-sutil">
      <div class="flex min-w-0 flex-1 items-center gap-2">
        <h3 class="{titulo} m-0 text-base text-inst-ink">Historial de envíos a Intranet</h3>
        <span class="{chip} {tono.off}">{datos.envios.length}</span>
      </div>
      <ChevronDown size={18} class="text-inst-ink-3 transition-transform group-open:rotate-180" />
    </summary>

    <div class="p-4.5">
      {#if datos.envios.length === 0}
        <p class="m-0 text-inst-ink-2">
          Aún no se han registrado envíos ni intentos de emisión para este curso.
        </p>
      {:else}
        <div class="space-y-2.5">
          {#each datos.envios as envio (envio.id_acta_envio)}
            {@const exitoso = envio.estado_envio === 'ENVIADO'}
            <div class="rounded-md border border-inst-linea bg-inst-sutil/40 p-3">
              <div class="flex flex-wrap items-center justify-between gap-2">
                <div class="flex flex-wrap items-center gap-2">
                  <span class="{chip} {exitoso ? tono.ok : tono.error}">
                    v{envio.version} · {exitoso ? 'Enviado' : 'Fallido'}
                  </span>
                  {#if envio.cba_id_oracle}
                    <span class="text-xs text-inst-ink-2">
                      CBA_ID: <strong>{envio.cba_id_oracle}</strong>
                    </span>
                  {/if}
                  {#if envio.enviado_por_admin}
                    <span class="{chip} {tono.info}">Enviado por Admin en representación</span>
                  {/if}
                </div>
                <span class="text-xs text-inst-ink-3">{formatearFechaHora(envio.fecha_envio)}</span>
              </div>
              <p class="mt-1 mb-0 text-xs text-inst-ink-2">
                Actor: {envio.actor?.nombre_completo ?? 'Sistema'} · Hash:
                <code class="text-[11px]">{envio.hash_contenido.slice(0, 12)}…</code>
              </p>
              {#if envio.error_detalle}
                <p class="mt-1 mb-0 text-xs text-inst-error">{envio.error_detalle}</p>
              {/if}
            </div>
          {/each}
        </div>
      {/if}
    </div>
  </details>

  <!-- Bitácora de eventos (colapsable) -->
  <details class="{tarjeta} group">
    <summary class="{tarjetaCabecera} cursor-pointer list-none select-none hover:bg-inst-sutil">
      <div class="flex min-w-0 flex-1 items-center gap-2">
        <h3 class="{titulo} m-0 text-base text-inst-ink">Bitácora de eventos del acta</h3>
        <span class="{chip} {tono.off}">{datos.eventos.length}</span>
      </div>
      <ChevronDown size={18} class="text-inst-ink-3 transition-transform group-open:rotate-180" />
    </summary>

    <div class="p-4.5">
      {#if datos.eventos.length === 0}
        <p class="m-0 text-inst-ink-2">No hay eventos registrados todavía.</p>
      {:else}
        <ul class="m-0 list-none space-y-2.5 p-0">
          {#each datos.eventos as ev (ev.id_acta_evento_log)}
            {@const badgeEv = etiquetaTipoEventoActa(ev.tipo_evento)}
            <li class="rounded-md border border-inst-linea p-3">
              <div class="flex flex-wrap items-center justify-between gap-2">
                <div class="flex flex-wrap items-center gap-2">
                  <span class="{chip} {tono[badgeEv.tono]}">{badgeEv.texto}</span>
                  {#if ev.estado_anterior && ev.estado_nuevo && ev.estado_anterior !== ev.estado_nuevo}
                    <span class="text-xs text-inst-ink-3">
                      {ev.estado_anterior} → {ev.estado_nuevo}
                    </span>
                  {/if}
                  {#if ev.ejecutado_por_admin}
                    <span class="{chip} {tono.info}">Por Admin</span>
                  {/if}
                </div>
                <span class="text-xs text-inst-ink-3">{formatearFechaHora(ev.fecha_evento)}</span>
              </div>
              {#if ev.mensaje}
                <p class="mt-1 mb-0 text-inst-ink">{ev.mensaje}</p>
              {/if}
              <p class="mt-1 mb-0 text-xs text-inst-ink-3">
                Registrado por: {ev.actor?.nombre_completo ?? 'Sistema'}
              </p>
            </li>
          {/each}
        </ul>
      {/if}
    </div>
  </details>
</div>

<ActaRellenarMinimasModal
  bind:open={modalRellenoAbierto}
  {idCurso}
  {rutaBase}
  {esRepresentacion}
  precondiciones={datos.precondiciones}
  onCompletado={onAccionCompletada}
  onCerrado={onCursoCerrado}
/>

<ActaEnviarModal
  bind:open={modalEnviarAbierto}
  {idCurso}
  {rutaBase}
  {esRepresentacion}
  {versionActual}
  precondiciones={datos.precondiciones}
  estudiantes={datos.estudiantes}
  puedeRellenarMinimas={datos.permisos.puede_rellenar_minimas}
  onAbrirRelleno={() => (modalRellenoAbierto = true)}
  onCompletado={onAccionCompletada}
  onCerrado={onCursoCerrado}
  onRefrescar={refrescarDatos}
/>

<Toaster richColors position="bottom-right" />
