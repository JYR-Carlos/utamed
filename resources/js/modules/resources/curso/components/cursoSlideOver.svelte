<script lang="ts">
  /**
   * Componente: Modal de Gestión de Curso
   *
   * Diálogo modal centrado en pantalla que muestra detalles del curso
   * con Progressive Disclosure en cuatro pestañas:
   *   1. Componentes — sub-tabla de componentes + acción "+ Añadir componente"
   *   2. Equipo Docente — info del docente titular + botón "Ver equipo completo"
   *   3. Inscritos — lista de alumnos inscritos con búsqueda y enlace a perfil
   *   4. Configuración — datos de período, créditos y acceso al programa/syllabus
   *
   * Se activa haciendo clic en cualquier fila de la tabla principal.
   * La tabla de fondo queda oscurecida (backdrop) con blur mínimo.
   */
  import { ordenarComponentesCTL } from '@/lib/componentes';
  import { etiquetaEstadoActa } from '@/lib/actaDocente';
  import CursoCerradoBanner from '@/components/curso/CursoCerradoBanner.svelte';
  import { chip, tono } from '@/lib/inst';
  import { X, Plus, Edit2, Trash2, Users, BookOpen, ChevronRight, Calendar, Copy, UserPlus, Search, Loader2, ArrowUpRight, FileCheck2 } from 'lucide-svelte';
  import { router } from '@inertiajs/svelte';
  import { untrack } from 'svelte';
  import type { Curso, Componente } from '../types/curso.types';
  import { tonoGrupo, limpiarNombreGrupo } from '@/utils/grupoColor';
  import { fetchRoster } from '@/modules/resources/inscripcion/services/inscripcionApi';
  import type { RosterItem } from '@/modules/resources/inscripcion/types/inscripcion.types';
  import { studentName } from '@/modules/resources/inscripcion/types/inscripcion.types';



  interface Props {
    isOpen?: boolean;
    curso?: Curso | null;
    onClose?: () => void;
    onEdit?: (curso: Curso) => void;
    onDelete?: (curso: Curso) => void;
    onTeam?: (curso: Curso) => void;
    onSyllabus?: (curso: Curso) => void;
    onCopy?: (curso: Curso) => void;
    onAddComponente?: (curso: Curso) => void;
    onEditComponente?: (curso: Curso, comp: Componente) => void;
    onDeleteComponente?: (curso: Curso, comp: Componente) => void;
    onSincronizarIntranet?: (curso: Curso) => void;
  }

  let {
    isOpen = $bindable(false),
    curso = null,
    onClose = () => {},
    onEdit = () => {},
    onDelete = () => {},
    onTeam = () => {},
    onSyllabus = () => {},
    onCopy = () => {},
    onAddComponente = () => {},
    onEditComponente = () => {},
    onDeleteComponente = () => {},
    onSincronizarIntranet = () => {},
  }: Props = $props();

  type Tab = 'secciones' | 'equipo' | 'inscritos' | 'configuracion';
  let activeTab = $state<Tab>('secciones');

  // ─── Estado de la lista de inscritos (FEAT-08) ─────────────────────────
  let roster = $state<RosterItem[]>([]);
  let loadingRoster = $state(false);
  let rosterError = $state('');
  let loadedCursoId = $state<number | null>(null);
  let filtroInscritos = $state('');

  async function cargarRoster(idCurso: number) {
    loadingRoster = true;
    rosterError = '';
    try {
      roster = await fetchRoster(idCurso);
      loadedCursoId = idCurso;
    } catch (e) {
      rosterError = e instanceof Error ? e.message : 'Error al cargar los inscritos del curso';
    } finally {
      loadingRoster = false;
    }
  }

  const estudiantesInscritos = $derived(
    [...roster.filter((r) => r.estado_inscripcion !== 'ANULADO')].sort((a, b) =>
      studentName(a).localeCompare(studentName(b), 'es', { sensitivity: 'base' }),
    ),
  );

  const inscritosCount = $derived(
    loadingRoster && loadedCursoId !== curso?.id_curso ? null : estudiantesInscritos.length,
  );

  const inscritosFiltrados = $derived(
    filtroInscritos.trim()
      ? estudiantesInscritos.filter((item) =>
          studentName(item).toLowerCase().includes(filtroInscritos.trim().toLowerCase()),
        )
      : estudiantesInscritos,
  );

  function getTerminoBusqueda(item: RosterItem): string {
    const u = item.estudiante?.usuario as any;
    const est = item.estudiante as any;
    return (u?.rut || est?.rut || u?.username || studentName(item)).trim();
  }

  function handleStudentClick(e: MouseEvent, item: RosterItem) {
    if (e.metaKey || e.ctrlKey) return;
    e.preventDefault();
    const term = getTerminoBusqueda(item);
    quitarEntradaPropia();
    isOpen = false;
    onClose();
    router.visit(`/admin/usuarios?tipo=estudiante&search=${encodeURIComponent(term)}`);
  }

  // ─── Estado del editor de fechas límite ────────────────────────────────
  let fechaBasico = $state('');
  let fechaSyllabus = $state('');
  // Lo guardado en el servidor. La vista «Vence el…» depende de esto y no de lo
  // que se está escribiendo: si no, al elegir una fecha el campo se cerraba y
  // desaparecía «Guardar fechas» sin haber guardado nada.
  let guardadaBasico = $state('');
  let guardadaSyllabus = $state('');
  let savingFechas = $state(false);
  let fechasError = $state('');
  let fechasSuccess = $state(false);
  let editingFechaBasico = $state(false);
  let editingFechaSyllabus = $state(false);

  /** Orden CTL (Cátedra, Taller, Laboratorio), no el de inserción en la BD (FEAT-01). */
  const componentesOrdenados = $derived(
    ordenarComponentesCTL(curso?.componentes ?? [], (c) => c.tipo_componente?.tipo),
  );

  const hasPrograma = $derived(
    Boolean(curso?.has_programa || curso?.id_programa || curso?.programa_estado),
  );

  const programaEstado = $derived(curso?.programa_estado ?? null);
  const estaCerrado = $derived(Boolean(curso?.esta_cerrado));
  const actaEstado = $derived(
    curso
      ? etiquetaEstadoActa(curso.estado_acta, curso.acta_version_actual ?? 0, Boolean(curso.esta_cerrado))
      : null,
  );

  const basicoYaCreado = $derived.by(() => {
    return (
      programaEstado === 'BASICO_COMPLETO' ||
      programaEstado === 'COMPLETO' ||
      programaEstado === 'APROBADO' ||
      programaEstado === 'PUBLICADO' ||
      programaEstado === 'ENVIADO'
    );
  });

  const completoYaCreado = $derived.by(() => {
    return (
      programaEstado === 'COMPLETO' ||
      programaEstado === 'APROBADO' ||
      programaEstado === 'PUBLICADO' ||
      programaEstado === 'ENVIADO'
    );
  });

  function isoToInput(iso: string | null | undefined): string {
    if (!iso) return '';
    return iso.slice(0, 10);
  }

  function diasRestantes(dateStr: string): number {
    const [y, m, d] = dateStr.split('-').map(Number);
    const today = new Date();
    today.setHours(0, 0, 0, 0);
    const target = new Date(y, m - 1, d);
    return Math.ceil((target.getTime() - today.getTime()) / (1000 * 60 * 60 * 24));
  }

  function formatFechaLarga(dateStr: string): string {
    const [y, m, d] = dateStr.split('-').map(Number);
    return new Date(y, m - 1, d).toLocaleDateString('es-CL', {
      day: 'numeric',
      month: 'long',
      year: 'numeric',
    });
  }

  // Reinicia la pestaña activa y los campos de fecha cada vez que se abre el panel
  $effect(() => {
    if (isOpen && curso) {
      if (!window.location.hash || !TAB_IDS.includes(window.location.hash.slice(1) as Tab)) {
        activeTab = 'secciones';
      }
      guardadaBasico = fechaBasico = isoToInput(curso.fecha_limite_entrega_basico);
      guardadaSyllabus = fechaSyllabus = isoToInput(curso.fecha_limite_entrega_syllabus);
      fechasError = '';
      fechasSuccess = false;
      editingFechaBasico = false;
      editingFechaSyllabus = false;

      if (loadedCursoId !== curso.id_curso) {
        cargarRoster(curso.id_curso);
      }
    } else if (!isOpen) {
      filtroInscritos = '';
    }
  });

  function guardarFechas() {
    if (!curso) return;
    savingFechas = true;
    fechasError = '';
    fechasSuccess = false;
    router.put(
      `/admin/cursos/${curso.id_curso}/programa/fechas`,
      {
        fecha_limite_entrega_basico: fechaBasico || null,
        fecha_limite_entrega_syllabus: fechaSyllabus || null,
      },
      {
        preserveScroll: true,
        onSuccess: () => {
          savingFechas = false;
          fechasSuccess = true;
          guardadaBasico = fechaBasico;
          guardadaSyllabus = fechaSyllabus;
          editingFechaBasico = false;
          editingFechaSyllabus = false;
        },
        onError: (errors) => {
          savingFechas = false;
          fechasError = Object.values(errors).flat().join('. ');
        },
      },
    );
  }

  // ─── Historial del navegador (NAV-01) ───────────────────────────────────
  /*
   * Al abrirse, el panel agrega una entrada al historial con la pestaña en el
   * hash (#secciones, #equipo, #configuracion), así «Atrás» cierra el panel en
   * vez de abandonar /admin/cursos. Cambiar de pestaña sólo reemplaza el hash.
   *
   * Al cerrarlo desde la interfaz NO se retrocede en el historial: Inertia
   * atiende todo popstate aunque se le haga stopImmediatePropagation en
   * captura, y vuelve a montar la página (preserveState: false). Como casi
   * todas las acciones del panel lo cierran y enseguida abren un modal
   * (equipo, componente, editar, copiar, sincronizar), ese remontaje se
   * llevaba el modal recién abierto. Se limpia el hash en el sitio y la
   * entrada queda en el historial como una más de /admin/cursos.
   */
  const TAB_IDS: Tab[] = ['secciones', 'equipo', 'inscritos', 'configuracion'];
  let entradaPropia = false;

  /** Quita el hash del panel sin disparar popstate. */
  function quitarEntradaPropia() {
    if (!entradaPropia) return;
    entradaPropia = false;
    if (TAB_IDS.includes(window.location.hash.slice(1))) {
      history.replaceState(history.state, '', window.location.pathname + window.location.search);
    }
  }

  $effect(() => {
    if (!isOpen || !curso) return;

    untrack(() => {
      // Si el efecto vuelve a correr con el panel ya abierto (cambió `curso`),
      // no se apila una segunda entrada.
      if (entradaPropia) return;
      history.pushState(history.state, '', `#${activeTab}`);
      entradaPropia = true;
    });

    const alRetroceder = (e: PopStateEvent) => {
      if (!entradaPropia || TAB_IDS.includes(window.location.hash.slice(1))) return;
      entradaPropia = false;
      e.stopImmediatePropagation();
      isOpen = false;
      onClose();
    };

    window.addEventListener('popstate', alRetroceder, true);
    return () => window.removeEventListener('popstate', alRetroceder, true);
  });

  // Cerrado desde la interfaz o por el padre: se retira la entrada propia.
  $effect(() => {
    if (!isOpen) untrack(quitarEntradaPropia);
  });

  function cambiarTab(tab: Tab) {
    activeTab = tab;
    if (entradaPropia) history.replaceState(history.state, '', `#${tab}`);
  }

  function handleClose() {
    isOpen = false;
    onClose();
  }

  function handleBackdropKey(e: KeyboardEvent) {
    if (e.key === 'Escape' || e.key === 'Enter' || e.key === ' ') handleClose();
  }

  function getDocenteName(comp: Componente): string {
    const d = comp.docentes?.[0] as any;
    if (!d) return 'Sin asignar';
    return d.nombre_completo || `${d.nombre1 ?? ''} ${d.apellido1 ?? ''}`.trim() || 'Sin nombre';
  }

  function getPeriodo(c: Curso): string {
    const agno = c.agno_real ?? (c.fecha_inicio ? new Date(c.fecha_inicio).getFullYear() : (c.asignacionPlan?.agno_planificado && c.asignacionPlan.agno_planificado > 1900 ? c.asignacionPlan.agno_planificado : null));
    const sem = c.semestre_real ?? c.numero_semestre ?? c.asignacionPlan?.semestre_planificado;
    if (agno && sem) {
      return `${agno} · Semestre ${sem}`;
    }
    if (agno) return `${agno}`;
    if (c.asignacionPlan?.agno_planificado && sem) {
      return `Año ${c.asignacionPlan.agno_planificado} · Semestre ${sem}`;
    }
    if (sem) return `Semestre ${sem}`;
    return '—';
  }

  const TABS: { id: Tab; label: string }[] = [
    { id: 'secciones', label: 'Componentes' },
    { id: 'equipo', label: 'Equipo Docente' },
    { id: 'inscritos', label: 'Inscritos' },
    { id: 'configuracion', label: 'Configuración' },
  ];
</script>

<svelte:window onkeydown={(e) => { if (isOpen && e.key === 'Escape') handleClose(); }} />

{#if isOpen && curso}
  <!-- Backdrop -->
  <!-- svelte-ignore a11y_interactive_supports_focus -->
  <div
    class="fixed inset-0 z-40 bg-gray-900/40 backdrop-blur-[1px] transition-opacity"
    role="button"
    aria-label="Cerrar modal"
    onclick={handleClose}
    onkeydown={handleBackdropKey}
  ></div>

  <!-- Modal centrado -->
  <div
    class="fixed inset-0 z-50 flex items-center justify-center p-3 sm:p-4 md:p-6 pointer-events-none"
  >
    <div
      class="pointer-events-auto w-full max-w-4xl h-full sm:h-[85dvh] bg-white rounded-2xl shadow-2xl flex flex-col border border-gray-200 overflow-hidden modal-panel"
      role="dialog"
      aria-modal="true"
      aria-labelledby="slideover-title"
    >
    <!-- ── Header ──────────────────────────────────────────────────────────── -->
    <div class="flex items-start gap-4 px-6 pt-5 pb-4 border-b border-gray-100 flex-shrink-0">
      <div class="flex-1 min-w-0">
        <p class="text-[11px] font-semibold text-blue-600 uppercase tracking-widest mb-1.5">
          Gestión de Curso
        </p>
        <div class="flex items-center gap-2 flex-wrap mb-1.5">
          <h2 id="slideover-title" class="text-base font-bold text-gray-900 leading-snug">
            {limpiarNombreGrupo(curso.asignatura_nombre || curso.nombre || 'Curso sin nombre', curso.letra_grupo)}
          </h2>
          {#if curso.letra_grupo}
            <span
              class="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-semibold {tonoGrupo(curso.letra_grupo).chip}"
            >
              Grupo {curso.letra_grupo}
            </span>
          {/if}
        </div>
        <div class="flex flex-wrap items-center gap-x-2 gap-y-1 mt-2">
          <span class="font-mono text-[11px] bg-gray-100 text-gray-500 px-2 py-0.5 rounded-md">
            {curso.cod_curso}
          </span>
          {#if curso.carrera_nombre}
            <span class="flex items-center gap-0.5 text-xs text-gray-500">
              <ChevronRight size={11} class="text-gray-300 flex-shrink-0" />
              {curso.carrera_nombre}
            </span>
          {/if}
          <span class="flex items-center gap-0.5 text-xs text-gray-400">
            <ChevronRight size={11} class="text-gray-300 flex-shrink-0" />
            {getPeriodo(curso)}
          </span>
        </div>
      </div>
      <button
        onclick={handleClose}
        class="mt-0.5 p-2 rounded-lg text-gray-400 hover:text-gray-700 hover:bg-gray-100 transition flex-shrink-0"
        aria-label="Cerrar panel"
      >
        <X size={17} />
      </button>
    </div>

    <!-- ── Tabs ────────────────────────────────────────────────────────────── -->
    <div class="flex border-b border-gray-100 px-6 flex-shrink-0" role="tablist">
      {#each TABS as tab}
        <button
          role="tab"
          aria-selected={activeTab === tab.id}
          onclick={() => cambiarTab(tab.id)}
          class="relative py-3 px-1 mr-7 text-sm font-medium transition-colors outline-none flex items-center gap-1.5
            {activeTab === tab.id ? 'text-blue-600' : 'text-gray-500 hover:text-gray-800'}"
        >
          <span>{tab.label}</span>
          {#if tab.id === 'inscritos' && inscritosCount !== null}
            <span
              class="inline-flex items-center justify-center px-1.5 py-0.5 rounded-full text-[11px] font-bold
                {activeTab === tab.id ? 'bg-blue-100 text-blue-700' : 'bg-gray-100 text-gray-600'}"
            >
              {inscritosCount}
            </span>
          {/if}
          {#if activeTab === tab.id}
            <span class="absolute bottom-0 left-0 right-0 h-[2px] bg-blue-600 rounded-t-full"
            ></span>
          {/if}
        </button>
      {/each}
    </div>

    <!-- ── Contenido (scrollable) ──────────────────────────────────────────── -->
    <div class="flex-1 overflow-y-auto" role="tabpanel">
      {#if estaCerrado}
        <div class="px-6 pt-4">
          <CursoCerradoBanner fechaCierre={curso.fecha_cierre} compacto />
        </div>
      {/if}
      <!-- Tab 1: Componentes.
           Esta pestaña los llamaba «secciones» mientras el modal que abre se
           titula «Crear componente» y el asistente pregunta «¿qué componentes
           tendrá este curso?»: son la misma cosa (cátedra, laboratorio,
           taller) y ahora se llaman igual en todas partes. -->
      {#if activeTab === 'secciones'}
        <div class="p-6 space-y-4">
          <div class="flex items-center justify-between">
            <h3 class="text-sm font-semibold text-gray-800">
              Componentes del curso
              {#if (curso.componentes?.length ?? 0) > 0}
                <span
                  class="ml-2 inline-flex items-center justify-center w-5 h-5 rounded-full text-[11px] font-bold bg-slate-100 text-slate-600"
                >
                  {curso.componentes!.length}
                </span>
              {/if}
            </h3>
            {#if !estaCerrado}
              <button onclick={() => onAddComponente(curso)} class="btn btn-primary btn-sm">
                <Plus size={12} />
                Añadir componente
              </button>
            {/if}
          </div>

          {#if !curso.componentes || curso.componentes.length === 0}
            <div
              class="flex flex-col items-center justify-center py-14 text-center bg-gray-50 rounded-xl border-2 border-dashed border-gray-200"
            >
              <div class="w-10 h-10 rounded-full bg-gray-100 flex items-center justify-center mb-3">
                <Plus size={18} class="text-gray-400" />
              </div>
              <p class="text-sm font-medium text-gray-600">Sin componentes</p>
              <p class="text-xs text-gray-400 mt-1">
                {estaCerrado
                  ? 'Este curso cerró sin componentes registrados.'
                  : 'Añade al menos un componente (cátedra, laboratorio o taller) para poder asignar docentes y actividades.'}
              </p>
            </div>
          {:else}
            <div class="rounded-xl border border-gray-200 overflow-hidden bg-white">
              <table class="w-full text-sm">
                <thead class="bg-gray-50 border-b border-gray-200">
                  <tr>
                    <th
                      class="px-4 py-2.5 text-left text-[11px] font-semibold text-gray-500 uppercase tracking-wider"
                      >Tipo</th
                    >
                    <th
                      class="px-4 py-2.5 text-left text-[11px] font-semibold text-gray-500 uppercase tracking-wider"
                      >Docente</th
                    >
                    <th
                      class="px-4 py-2.5 text-center text-[11px] font-semibold text-gray-500 uppercase tracking-wider"
                      >Cód. Intranet</th
                    >
                    <th
                      class="px-4 py-2.5 text-center text-[11px] font-semibold text-gray-500 uppercase tracking-wider"
                      >Acta</th
                    >
                    {#if !estaCerrado}
                      <th
                        class="px-4 py-2.5 text-right text-[11px] font-semibold text-gray-500 uppercase tracking-wider"
                        >Acciones</th
                      >
                    {/if}
                  </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                  {#each componentesOrdenados as comp (comp.id_componente)}
                    <tr class="hover:bg-gray-50/80 transition-colors">
                      <td class="px-4 py-3 font-medium text-gray-800">
                        {comp.tipo_componente?.tipo ?? '—'}
                      </td>
                      <td class="px-4 py-3 text-gray-500 text-xs">
                        {getDocenteName(comp)}
                      </td>
                      <td class="px-4 py-3 text-center">
                        {#if comp.intranet_cur_codigo}
                          <span
                            class="inline-flex items-center gap-1 px-2.5 py-0.5 rounded-md text-xs font-mono font-semibold bg-blue-50 text-blue-700 border border-blue-200"
                            title="Código oficial en Intranet (CUR_CODIGO)"
                          >
                            {comp.intranet_cur_codigo}
                          </span>
                        {:else}
                          <span class="text-gray-300 text-xs" title="Sin código Intranet asociado">—</span>
                        {/if}
                      </td>
                      <td class="px-4 py-3 text-center">
                        {#if comp.genera_acta}
                          <span
                            class="inline-flex items-center px-2 py-0.5 rounded-full text-[11px] font-semibold bg-green-50 text-green-700 border border-green-200"
                            >Sí</span
                          >
                        {:else}
                          <span class="text-gray-300 text-xs">—</span>
                        {/if}
                      </td>
                      {#if !estaCerrado}
                        <td class="px-4 py-3 text-right">
                          <!-- Iconos de 16 px en un objetivo de 36 px: los de
                               13 px con relleno 1.5 daban un área de pulsación
                               de unos 26 px, por debajo del mínimo. -->
                          <div class="flex items-center justify-end gap-0.5">
                            <button
                              onclick={() => onEditComponente(curso, comp)}
                              class="btn-icon"
                              aria-label="Editar componente"
                              title="Editar componente"
                            >
                              <Edit2 size={16} />
                            </button>
                            <button
                              onclick={() => onDeleteComponente(curso, comp)}
                              class="btn-icon btn-icon-danger"
                              aria-label="Eliminar componente"
                              title="Eliminar componente"
                            >
                              <Trash2 size={16} />
                            </button>
                          </div>
                        </td>
                      {/if}
                    </tr>
                  {/each}
                </tbody>
              </table>
            </div>
          {/if}
        </div>

        <!-- Tab 2: Equipo Docente -->
      {:else if activeTab === 'equipo'}
        <div class="p-6 space-y-4">
          <div class="flex items-center justify-between">
            <h3 class="text-sm font-semibold text-gray-800">Equipo docente</h3>
            <button onclick={() => onTeam(curso)} class="btn btn-neutral btn-sm">
              <Users size={14} />
              Ver equipo completo
            </button>
          </div>

          {#if curso.docente_nombre}
            <!-- Docente titular card -->
            <div
              class="flex items-center gap-3.5 p-4 rounded-xl border border-gray-200 bg-gray-50/60"
            >
              <div
                class="w-10 h-10 rounded-full bg-blue-100 flex items-center justify-center flex-shrink-0 text-sm font-bold text-blue-600"
              >
                {(curso.docente_nombre || '?').charAt(0).toUpperCase()}
              </div>
              <div class="min-w-0 flex-1">
                <p class="text-sm font-semibold text-gray-900 truncate">
                  {curso.docente_nombre}
                </p>
                {#if curso.docente_email}
                  <p class="text-xs text-gray-500 truncate">{curso.docente_email}</p>
                {/if}
                {#if curso.docente_cargo}
                  <p class="text-xs text-gray-400 mt-0.5">{curso.docente_cargo}</p>
                {/if}
              </div>
              <span
                class="flex-shrink-0 inline-flex items-center px-2.5 py-0.5 rounded-full text-[11px] font-semibold bg-blue-50 text-blue-700 border border-blue-100"
              >
                Titular
              </span>
            </div>

            <!-- La pestaña sólo tiene sitio para el titular; el aviso dice qué
                 falta y el botón de arriba es dónde verlo, en vez de
                 mandar a buscar un control por su nombre. -->
            <p class="text-xs text-gray-400 text-center py-2">
              Aquí se muestra el docente titular. El resto del equipo está en «Ver equipo
              completo».
            </p>
          {:else}
            <div
              class="flex flex-col items-center justify-center py-14 text-center bg-gray-50 rounded-xl border-2 border-dashed border-gray-200"
            >
              <Users size={28} class="text-gray-300 mb-2" />
              <p class="text-sm font-medium text-gray-600">Sin docente asignado</p>
              <p class="text-xs text-gray-400 mt-1">
                {estaCerrado ? 'Este curso cerró sin docente asignado.' : 'Usa "Gestionar equipo" para asignar docentes.'}
              </p>
            </div>
          {/if}
        </div>

        <!-- Tab 3: Inscritos (FEAT-08) -->
      {:else if activeTab === 'inscritos'}
        <div class="p-6 space-y-4">
          <div class="flex items-center justify-between">
            <h3 class="text-sm font-semibold text-gray-800">
              Alumnos inscritos
              {#if inscritosCount !== null}
                <span
                  class="ml-2 inline-flex items-center justify-center px-2 py-0.5 rounded-full text-[11px] font-bold bg-slate-100 text-slate-700"
                >
                  {inscritosCount}
                </span>
              {/if}
            </h3>
          </div>

          {#if loadingRoster && loadedCursoId !== curso.id_curso}
            <div class="flex flex-col items-center justify-center py-14 text-center">
              <Loader2 size={24} class="animate-spin text-blue-600 mb-2" />
              <p class="text-xs text-gray-500">Cargando lista de inscritos…</p>
            </div>
          {:else if rosterError}
            <div class="p-4 rounded-xl border border-red-200 bg-red-50 text-center space-y-2">
              <p class="text-xs text-red-700">{rosterError}</p>
              <button
                type="button"
                onclick={() => cargarRoster(curso!.id_curso)}
                class="text-xs font-semibold text-red-700 underline hover:no-underline"
              >
                Reintentar
              </button>
            </div>
          {:else if estudiantesInscritos.length === 0}
            <div
              class="flex flex-col items-center justify-center py-14 text-center bg-gray-50 rounded-xl border-2 border-dashed border-gray-200"
            >
              <div class="w-10 h-10 rounded-full bg-gray-100 flex items-center justify-center mb-3">
                <Users size={18} class="text-gray-400" />
              </div>
              <p class="text-sm font-medium text-gray-600">Sin alumnos inscritos</p>
              <p class="text-xs text-gray-400 mt-1">
                Este curso no registra estudiantes inscritos actualmente.
              </p>
            </div>
          {:else}
            {#if estudiantesInscritos.length > 6}
              <div class="relative">
                <Search size={14} class="absolute left-3 top-1/2 -translate-y-1/2 text-gray-400 pointer-events-none" />
                <input
                  type="text"
                  bind:value={filtroInscritos}
                  placeholder="Buscar alumno por nombre…"
                  class="w-full text-xs pl-8 pr-3 py-2 border border-gray-200 rounded-lg focus:outline-none focus:ring-1 focus:ring-blue-500 focus:border-blue-500 bg-gray-50/60"
                />
              </div>
            {/if}

            {#if inscritosFiltrados.length === 0 && filtroInscritos.trim()}
              <p class="text-xs text-gray-400 text-center py-8">
                No se encontraron alumnos que coincidan con «{filtroInscritos}».
              </p>
            {:else}
              <div class="rounded-xl border border-gray-200 overflow-hidden bg-white shadow-sm">
                <ul class="divide-y divide-gray-100">
                  {#each inscritosFiltrados as item (item.id_inscripcion_curso)}
                    {@const nombre = studentName(item)}
                    <li>
                      <a
                        href={`/admin/usuarios?tipo=estudiante&search=${encodeURIComponent(getTerminoBusqueda(item))}`}
                        onclick={(e) => handleStudentClick(e, item)}
                        class="w-full flex items-center justify-between px-4 py-3 text-left hover:bg-blue-50/60 transition-colors group cursor-pointer"
                        title="Ver perfil de {nombre}"
                      >
                        <span class="text-sm font-medium text-gray-800 group-hover:text-blue-600 transition-colors">
                          {nombre}
                        </span>
                        <span class="flex items-center text-xs text-gray-400 group-hover:text-blue-600 transition-colors gap-1 shrink-0">
                          <span class="hidden group-hover:inline text-[11px] font-medium">Ver perfil</span>
                          <ArrowUpRight size={14} class="text-gray-300 group-hover:text-blue-600 transition-colors" />
                        </span>
                      </a>
                    </li>
                  {/each}
                </ul>
              </div>
            {/if}
          {/if}
        </div>

        <!-- Tab 4: Configuración / Syllabus -->
      {:else if activeTab === 'configuracion'}
        <div class="p-6 space-y-5">
          <h3 class="text-sm font-semibold text-gray-800">Configuración del Curso</h3>

          <!-- Programa card -->
          <div class="p-4 rounded-xl border border-gray-200 space-y-3">
            <div class="flex items-start justify-between gap-3">
              <div class="min-w-0">
                <p class="text-sm font-semibold text-gray-900">Programa Académico</p>
                <p class="text-xs text-gray-500 mt-0.5 leading-relaxed">
                  {#if hasPrograma}
                    Programa en estado
                    <span class="font-medium capitalize">
                      {curso.programa_estado?.toLowerCase().replace('_', ' ') ?? 'disponible'}.
                    </span>
                  {:else}
                    No hay programa generado para este curso.
                  {/if}
                </p>
              </div>
              {#if hasPrograma || !estaCerrado}
                <button
                  onclick={() => onSyllabus(curso)}
                  class="flex-shrink-0 flex items-center gap-1.5 px-3 py-1.5 text-xs font-semibold text-indigo-600 bg-indigo-50 border border-indigo-100 rounded-lg hover:bg-indigo-100 transition"
                >
                  <BookOpen size={13} />
                  {hasPrograma ? 'Ver programa' : 'Crear programa'}
                </button>
              {/if}
            </div>
          </div>

          <!-- Pre-Acta y cierre -->
          <div class="p-4 rounded-xl border border-gray-200 space-y-3">
            <div class="flex items-start justify-between gap-3">
              <div class="min-w-0 space-y-1">
                <div class="flex flex-wrap items-center gap-2">
                  <p class="text-sm font-semibold text-gray-900">Pre-Acta y cierre</p>
                  {#if actaEstado}
                    <span class="{chip} {tono[actaEstado.tono]} text-[11px]">{actaEstado.texto}</span>
                  {/if}
                </div>
                <p class="text-xs text-gray-500 leading-relaxed">
                  Revisa calificaciones finales, verifica cierre en Intranet o emite el acta en representación del titular.
                </p>
              </div>
              <a
                href={`/admin/cursos/${curso.id_curso}/acta`}
                onclick={(e) => {
                  if (e.metaKey || e.ctrlKey) return;
                  e.preventDefault();
                  const target = `/admin/cursos/${curso!.id_curso}/acta`;
                  quitarEntradaPropia();
                  isOpen = false;
                  onClose();
                  router.visit(target);
                }}
                class="flex-shrink-0 flex items-center gap-1.5 px-3 py-1.5 text-xs font-semibold text-blue-700 bg-blue-50 border border-blue-100 rounded-lg hover:bg-blue-100 transition"
              >
                <FileCheck2 size={13} />
                Abrir Pre-Acta
              </a>
            </div>
          </div>

          <!-- Fechas límite de entrega -->
          <div class="space-y-3">
            <p
              class="text-xs font-semibold text-gray-500 uppercase tracking-wider flex items-center gap-1.5"
            >
              <Calendar size={12} />
              Fechas límite de entrega
            </p>
            {#if !completoYaCreado}
              <div class="p-4 rounded-xl border border-gray-200 space-y-4">
                <!-- Fecha básico -->
                {#if !basicoYaCreado}
                  <div class="space-y-1.5">
                    <div class="flex items-center justify-between">
                      <span class="text-xs font-medium text-gray-700"
                        >Básico (programa sin contenidos)</span
                      >
                      {#if !estaCerrado && guardadaBasico && !editingFechaBasico}
                        <button
                          onclick={() => (editingFechaBasico = true)}
                          class="text-xs text-blue-600 hover:underline">Cambiar</button
                        >
                      {/if}
                    </div>
                    {#if guardadaBasico && (!editingFechaBasico || estaCerrado)}
                      {@const dias = diasRestantes(guardadaBasico)}
                      <div
                        class="flex items-center gap-3 px-3 py-2.5 rounded-lg bg-gray-50 border border-gray-200"
                      >
                        <p class="flex-1 text-xs text-gray-500">
                          Vence el {formatFechaLarga(guardadaBasico)}
                        </p>
                        <span
                          class="inline-flex items-center px-2.5 py-1 rounded-full text-xs font-bold
                          {dias < 0
                            ? 'bg-red-100 text-red-700'
                            : dias <= 7
                              ? 'bg-amber-100 text-amber-700'
                              : 'bg-green-100 text-green-700'}"
                        >
                          {dias < 0
                            ? `Vencida hace ${Math.abs(dias)}d`
                            : dias === 0
                              ? 'Hoy'
                              : `${dias} días`}
                        </span>
                      </div>
                    {:else if estaCerrado}
                      <p class="text-xs text-gray-500">Sin definir</p>
                    {:else}
                      <input
                        id="fecha-basico"
                        type="date"
                        bind:value={fechaBasico}
                        class="w-full text-sm border border-gray-300 rounded-lg px-3 py-2 focus:outline-none focus:ring-2 focus:ring-blue-500 focus:border-transparent"
                      />
                    {/if}
                  </div>
                {/if}

                <!-- Fecha syllabus -->
                <div class="space-y-1.5">
                  <div class="flex items-center justify-between">
                    <span class="text-xs font-medium text-gray-700">Syllabus completo</span>
                    {#if !estaCerrado && guardadaSyllabus && !editingFechaSyllabus}
                      <button
                        onclick={() => (editingFechaSyllabus = true)}
                        class="text-xs text-blue-600 hover:underline">Cambiar</button
                      >
                    {/if}
                  </div>
                  {#if guardadaSyllabus && (!editingFechaSyllabus || estaCerrado)}
                    {@const dias = diasRestantes(guardadaSyllabus)}
                    <div
                      class="flex items-center gap-3 px-3 py-2.5 rounded-lg bg-gray-50 border border-gray-200"
                    >
                      <p class="flex-1 text-xs text-gray-500">
                        Vence el {formatFechaLarga(guardadaSyllabus)}
                      </p>
                      <span
                        class="inline-flex items-center px-2.5 py-1 rounded-full text-xs font-bold
                        {dias < 0
                          ? 'bg-red-100 text-red-700'
                          : dias <= 7
                            ? 'bg-amber-100 text-amber-700'
                            : 'bg-green-100 text-green-700'}"
                      >
                        {dias < 0
                          ? `Vencida hace ${Math.abs(dias)}d`
                          : dias === 0
                            ? 'Hoy'
                            : `${dias} días`}
                      </span>
                    </div>
                  {:else if estaCerrado}
                    <p class="text-xs text-gray-500">Sin definir</p>
                  {:else}
                    <input
                      id="fecha-syllabus"
                      type="date"
                      bind:value={fechaSyllabus}
                      class="w-full text-sm border border-gray-300 rounded-lg px-3 py-2 focus:outline-none focus:ring-2 focus:ring-blue-500 focus:border-transparent"
                    />
                  {/if}
                </div>

                {#if fechasError}
                  <p class="text-xs text-red-600">{fechasError}</p>
                {/if}
                {#if fechasSuccess}
                  <p class="text-xs text-green-600">Fechas guardadas correctamente.</p>
                {/if}
                {#if !estaCerrado && ((!basicoYaCreado && (!guardadaBasico || editingFechaBasico)) || !guardadaSyllabus || editingFechaSyllabus)}
                  <button
                    onclick={guardarFechas}
                    disabled={savingFechas}
                    class="w-full flex items-center justify-center gap-1.5 px-4 py-2 text-sm font-semibold text-white bg-blue-600 rounded-lg hover:bg-blue-700 disabled:opacity-60 transition"
                  >
                    {savingFechas ? 'Guardando…' : 'Guardar fechas'}
                  </button>
                {/if}
              </div>
            {/if}
          </div>

          <!-- Metadata grid -->
          <div>
            <p class="text-xs font-semibold text-gray-500 uppercase tracking-wider mb-3">
              Datos del período
            </p>
            <div class="grid grid-cols-2 gap-3">
              {#if curso.numero_semestre}
                <div class="p-3.5 rounded-xl bg-gray-50 border border-gray-200">
                  <p class="text-[11px] text-gray-400 mb-1">Semestre en malla</p>
                  <p class="text-sm font-bold text-gray-900">{curso.numero_semestre}°</p>
                </div>
              {/if}
              {#if curso.asignacionPlan?.agno_planificado}
                <div class="p-3.5 rounded-xl bg-gray-50 border border-gray-200">
                  <p class="text-[11px] text-gray-400 mb-1">Año académico</p>
                  <p class="text-sm font-bold text-gray-900">
                    {curso.asignacionPlan.agno_planificado}
                  </p>
                </div>
              {/if}
              {#if curso.asignacionPlan?.semestre_planificado}
                <div class="p-3.5 rounded-xl bg-gray-50 border border-gray-200">
                  <p class="text-[11px] text-gray-400 mb-1">Semestre planificado</p>
                  <p class="text-sm font-bold text-gray-900">
                    {curso.asignacionPlan.semestre_planificado}°
                  </p>
                </div>
              {/if}
              {#if curso.creditos_sct}
                <div class="p-3.5 rounded-xl bg-gray-50 border border-gray-200">
                  <p class="text-[11px] text-gray-400 mb-1">Créditos SCT</p>
                  <p class="text-sm font-bold text-gray-900">{curso.creditos_sct}</p>
                </div>
              {/if}
              {#if curso.es_colegiado !== undefined}
                <div class="p-3.5 rounded-xl bg-gray-50 border border-gray-200">
                  <p class="text-[11px] text-gray-400 mb-1">Colegiado</p>
                  <p class="text-sm font-bold text-gray-900">{curso.es_colegiado ? 'Sí' : 'No'}</p>
                </div>
              {/if}
            </div>
          </div>
        </div>
      {/if}
    </div>

    <!-- ── Footer ──────────────────────────────────────────────────────────── -->
    <div
      class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3 px-6 py-4 border-t border-gray-100 bg-gray-50/50 flex-shrink-0"
    >
      <button onclick={handleClose} class="btn btn-ghost order-2 sm:order-1 self-start sm:self-auto"> Cerrar </button>
      <div class="flex flex-wrap items-center gap-2 order-1 sm:order-2 justify-end">
        {#if !estaCerrado}
          <button
            onclick={() => onSincronizarIntranet(curso!)}
            class="btn btn-neutral"
            title="Detecta componentes y alumnos en la Intranet, y deja revisar antes de confirmar"
          >
            <UserPlus size={14} />
            Sincronizar con Intranet
          </button>
        {/if}
        <button
          onclick={() => onCopy(curso)}
          class="btn btn-neutral"
          title="Copiar este curso en un nuevo período"
        >
          <Copy size={14} />
          Copiar
        </button>

        {#if !estaCerrado}
          <button onclick={() => onEdit(curso)} class="btn btn-primary">
            <Edit2 size={14} />
            Editar curso
          </button>
        {/if}
      </div>
    </div>
  </div>
</div>
{/if}

<style>
  @keyframes modal-scale {
    from {
      transform: scale(0.96) translateY(6px);
      opacity: 0;
    }
    to {
      transform: scale(1) translateY(0);
      opacity: 1;
    }
  }

  .modal-panel {
    animation: modal-scale 0.18s cubic-bezier(0.16, 1, 0.3, 1);
  }
</style>
