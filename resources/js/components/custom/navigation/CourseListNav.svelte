<script lang="ts">
  import { Link, page } from '@inertiajs/svelte';
  import { Search, ChevronRight } from 'lucide-svelte';
  import type { SidebarCourse } from '@/types';
  import { hasPermission } from '@/services/permissionValidator';
  import { tonoGrupo } from '@/utils/grupoColor';

  /**
   * Lista de cursos con buscador, período vigente e histórico colapsable.
   *
   * Un solo componente para docente, estudiante y ayudante: lo único que
   * cambia por rol es el prefijo de ruta y qué accesos rápidos (Programa /
   * Actividades) tienen sentido, según qué rutas existen para ese rol.
   */
  interface Props {
    courses: SidebarCourse[];
    basePath: string;
    showPrograma?: boolean;
    showActividades?: boolean;
    emptyLabel: string;
  }

  let { courses, basePath, showPrograma = false, showActividades = false, emptyLabel }: Props = $props();

  let byYear = $derived(
    courses.reduce(
      (acc, curso) => {
        const year = curso.agno_real;
        const sem = curso.semestre_real;
        if (year == null || sem == null) return acc;
        if (!acc[year]) acc[year] = {};
        if (!acc[year][sem]) acc[year][sem] = [];
        acc[year][sem].push(curso);
        return acc;
      },
      {} as Record<number, Record<number, SidebarCourse[]>>,
    ),
  );

  let sortedYears = $derived(
    Object.keys(byYear)
      .map(Number)
      .filter((n) => !isNaN(n))
      .sort((a, b) => b - a),
  );

  // Período vigente = el más reciente con cursos asignados.
  let currentPeriod = $derived.by(() => {
    const year = sortedYears[0];
    if (year == null) return null;
    const sems = Object.keys(byYear[year])
      .map(Number)
      .sort((a, b) => b - a);
    if (sems.length === 0) return null;
    return { year, sem: sems[0] };
  });

  let currentCourses = $derived(
    currentPeriod ? byYear[currentPeriod.year][currentPeriod.sem] : [],
  );

  let historicalYears = $derived(
    sortedYears
      .map((year) => ({
        year,
        sems: Object.keys(byYear[year])
          .map(Number)
          .sort((a, b) => b - a)
          .filter(
            (sem) => !(currentPeriod && year === currentPeriod.year && sem === currentPeriod.sem),
          ),
      }))
      .filter((y) => y.sems.length > 0),
  );

  // Historial aplanado a un nivel: "Año · Semestre" en vez de año > semestre.
  let historicalGroups = $derived(
    historicalYears.flatMap(({ year, sems }) =>
      sems.map((sem) => ({
        key: `${year}-${sem}`,
        label: `Año ${year} · Semestre ${sem}`,
        courses: byYear[year][sem],
      })),
    ),
  );

  let historicalCount = $derived(
    historicalGroups.reduce((acc, g) => acc + g.courses.length, 0),
  );

  // ─── Acordeón (NAV-02) ──────────────────────────────────────────────────
  // Período actual desplegado y anteriores plegados por defecto; lo que el
  // usuario elija se recuerda en localStorage (por rol, vía basePath).
  const storageKey = () => `utamed:course-list-nav:${basePath}`;

  function leerEstado(): { actual: boolean; anteriores: boolean } {
    try {
      const guardado = JSON.parse(localStorage.getItem(storageKey()) ?? 'null');
      if (guardado && typeof guardado === 'object') {
        return { actual: guardado.actual !== false, anteriores: guardado.anteriores === true };
      }
    } catch {
      // Sin almacenamiento disponible: valores por defecto.
    }
    return { actual: true, anteriores: false };
  }

  const estadoInicial = leerEstado();
  let currentOpen = $state(estadoInicial.actual);
  let historicalOpen = $state(estadoInicial.anteriores);

  function guardarEstado() {
    try {
      localStorage.setItem(
        storageKey(),
        JSON.stringify({ actual: currentOpen, anteriores: historicalOpen }),
      );
    } catch {
      // No se pudo recordar; no afecta a la navegación.
    }
  }

  let search = $state('');

  // El curso abierto (su ficha o cualquiera de sus páginas) queda resaltado.
  function esActivo(curso: SidebarCourse): boolean {
    const ruta = `${basePath}/${curso.id_curso}`;
    const url = $page.url;
    return url === ruta || ['/', '?', '#'].some((c) => url.startsWith(ruta + c));
  }

  /** La etiqueta termina en «Grupo A»; el grupo va en la línea de abajo, junto al código. */
  function nombreSinGrupo(curso: SidebarCourse): string {
    const base = curso.etiqueta ?? curso.nombre;
    return curso.letra_grupo ? base.replace(new RegExp(`\\s+Grupo\\s+${curso.letra_grupo}$`), '') : base;
  }

  /** Código de asignatura (DM054); el cod_curso es interno y sólo queda de respaldo. */
  function codigo(curso: SidebarCourse): string {
    return curso.cod_asignatura || String(curso.cod_curso ?? '');
  }

  function matches(curso: SidebarCourse, q: string) {
    return (
      (curso.etiqueta ?? curso.nombre).toLowerCase().includes(q) ||
      codigo(curso).toLowerCase().includes(q)
    );
  }

  let filteredCurrent = $derived.by(() => {
    const q = search.trim().toLowerCase();
    if (!q) return currentCourses;
    return currentCourses.filter((c) => matches(c, q));
  });

  let filteredHistorical = $derived.by(() => {
    const q = search.trim().toLowerCase();
    if (!q) return historicalGroups;
    return historicalGroups
      .map((g) => ({ ...g, courses: g.courses.filter((c) => matches(c, q)) }))
      .filter((g) => g.courses.length > 0);
  });

  // Mientras se busca, los grupos con coincidencias se muestran desplegados
  // sin tocar lo que el usuario dejó guardado.
  let buscando = $derived(search.trim() !== '');
  let mostrarActual = $derived(currentOpen || buscando);
  let mostrarAnteriores = $derived(historicalOpen || (buscando && filteredHistorical.length > 0));
</script>

{#snippet courseRow(curso: SidebarCourse, current: boolean)}
  {@const activo = esActivo(curso)}
  {@const grupo = tonoGrupo(curso.letra_grupo)}
  <div class="rounded-[10px] transition-colors {activo ? 'bg-uta-blue-light' : 'hover:bg-slate-50'}">
    <Link
      href="{basePath}/{curso.id_curso}"
      class="flex min-h-11 flex-col justify-center gap-1 rounded-[10px] px-2.5 pt-2.5 pb-1.5 no-underline"
      aria-current={activo ? 'page' : undefined}
    >
      <!-- El nombre puede ocupar dos líneas: con truncate se cortaba justo lo
           que distingue a dos cursos hermanos; el grupo va debajo, con el código. -->
      <span
        class="line-clamp-2 text-sm leading-snug font-semibold {current ? 'text-ink' : 'text-slate-600'}"
        title={curso.etiqueta ?? curso.nombre}>{nombreSinGrupo(curso)}</span
      >
      <span class="flex items-center gap-2 text-xs text-slate-600">
        <span class="truncate font-mono">{codigo(curso)}</span>
        {#if curso.letra_grupo}
          <span class="shrink-0 rounded-full px-2 py-px text-[11px] font-semibold {grupo.chip}">Grupo {curso.letra_grupo}</span>
        {/if}
      </span>
    </Link>
    {#if showPrograma || showActividades}
      <div class="flex flex-wrap items-center gap-2 px-2.5 pb-2.5">
        {#if showPrograma}
          {#if curso.tiene_programa}
            <Link
              href="{basePath}/{curso.id_curso}/programa"
              class="flex min-h-11 lg:min-h-8 items-center rounded-lg border border-slate-200 bg-white px-2.5 text-xs font-semibold text-slate-600 transition-colors hover:border-uta-blue hover:text-uta-blue"
            >
              Programa
            </Link>
          {:else if hasPermission(curso.permisos, 'cursos/programas:agregar')}
            <!-- Lleva al visor y no al asistente: el visor sin programa ofrece
                 elegir BÁSICO o COMPLETO, y el asistente sin `?tipo=` abre
                 siempre un COMPLETO. -->
            <Link
              href="{basePath}/{curso.id_curso}/programa"
              class="flex min-h-11 lg:min-h-8 items-center rounded-lg border border-slate-200 bg-white px-2.5 text-xs font-semibold text-slate-600 transition-colors hover:border-uta-blue hover:text-uta-blue"
            >
              Crear programa
            </Link>
          {/if}
        {/if}
        {#if showActividades}
          <Link
            href="{basePath}/{curso.id_curso}/actividades"
            class="flex min-h-11 lg:min-h-8 items-center rounded-lg border border-slate-200 bg-white px-2.5 text-xs font-semibold text-slate-600 transition-colors hover:border-uta-blue hover:text-uta-blue"
          >
            Actividades
          </Link>
        {/if}
      </div>
    {/if}
  </div>
{/snippet}

<!-- Buscador -->
<div class="px-4 mb-3">
  <div
    class="flex h-10 items-center gap-2 px-3 bg-white border border-line-control rounded-lg transition-all focus-within:border-uta-blue focus-within:ring-2 focus-within:ring-uta-blue"
  >
    <Search size={16} class="text-ink-2 shrink-0" />
    <input
      type="text"
      bind:value={search}
      placeholder="Buscar curso o período…"
      class="flex-1 bg-transparent border-0 outline-none text-sm text-slate-700 placeholder:text-muted-foreground"
    />
  </div>
</div>

{#if courses.length === 0}
  <p class="px-8 py-2 text-sm text-muted-foreground italic font-medium">{emptyLabel}</p>
{:else}
  <!-- Período actual: desplegado por defecto, plegable -->
  {#if currentPeriod}
    <div class="px-4 mt-2 mb-2">
      <button
        type="button"
        class="flex w-full items-center gap-2 px-2 py-1.5 mb-1 rounded-lg text-left hover:bg-slate-50 transition-all"
        aria-expanded={mostrarActual}
        onclick={() => {
          currentOpen = !mostrarActual;
          guardarEstado();
        }}
      >
        <ChevronRight
          size={12}
          class="shrink-0 text-slate-600 transition-transform {mostrarActual ? 'rotate-90' : ''}"
        />
        <span class="text-[11px] font-bold uppercase tracking-wide text-slate-600">
          Período actual · Año {currentPeriod.year} · Semestre {currentPeriod.sem}
        </span>
        <span
          class="ml-auto shrink-0 rounded-full border border-slate-200 bg-slate-100 px-[7px] py-px text-[11px] font-semibold text-slate-600"
        >
          {currentCourses.length}
        </span>
      </button>

      {#if mostrarActual}
        <div class="flex flex-col gap-1.5">
          {#each filteredCurrent as curso (curso.id_curso)}
            {@render courseRow(curso, true)}
          {/each}
          {#if filteredCurrent.length === 0}
            <p class="px-2 py-1 text-xs text-muted-foreground italic">Sin coincidencias</p>
          {/if}
        </div>
      {/if}
    </div>
  {/if}

  <!-- Períodos anteriores: un solo nivel "Año · Semestre" en un <details> nativo. -->
  {#if historicalYears.length > 0}
    <div class="px-4">
      <details
        open={mostrarAnteriores}
        ontoggle={(e) => {
          const abierto = (e.currentTarget as HTMLDetailsElement).open;
          if (abierto !== mostrarAnteriores && !buscando) {
            historicalOpen = abierto;
            guardarEstado();
          }
        }}
      >
        <summary
          class="flex items-center gap-2 px-2 py-1.5 rounded-lg text-[11px] font-bold uppercase tracking-wide text-slate-600 hover:bg-slate-50 transition-all cursor-pointer list-none [&::-webkit-details-marker]:hidden"
        >
          <ChevronRight
            size={12}
            class="shrink-0 text-slate-600 transition-transform {mostrarAnteriores ? 'rotate-90' : ''}"
          />
          Períodos anteriores
          <span
            class="ml-auto shrink-0 rounded-full border border-slate-200 bg-slate-100 px-[7px] py-px text-[11px] font-semibold text-slate-600"
          >
            {historicalCount}
          </span>
        </summary>

        <div class="flex flex-col gap-3 mt-2 mb-1">
          {#each filteredHistorical as group (group.key)}
            <div>
              <p class="px-2 mb-1.5 text-[10.5px] font-bold uppercase tracking-wide text-muted-foreground">
                {group.label}
              </p>
              <div class="flex flex-col gap-1.5">
                {#each group.courses as curso (curso.id_curso)}
                  {@render courseRow(curso, false)}
                {/each}
              </div>
            </div>
          {/each}
          {#if search.trim() && filteredHistorical.length === 0}
            <p class="px-2 py-1 text-xs text-muted-foreground italic">
              Sin coincidencias en períodos anteriores
            </p>
          {/if}
        </div>
      </details>
    </div>
  {/if}
{/if}
