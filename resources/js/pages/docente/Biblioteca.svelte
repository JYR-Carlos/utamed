<script lang="ts">
  /**
   * Pestaña «Biblioteca» del curso — /docente/cursos/{curso}/biblioteca.
   *
   * Lee los recursos desde la tabla `bibliografia` (con fallback a la sección
   * VIII de `data_syllabus` para programas legacy) y permite agregar nuevas
   * bibliografías cuando existe un programa vigente y el usuario puede editarlo.
   */
  import { Link, page, router } from '@inertiajs/svelte';
  import { BookOpen, Download, ExternalLink, Eye, FileText, Link2, Plus, Search } from 'lucide-svelte';
  import CursoDocenteLayout from '@/layouts/CursoDocenteLayout.svelte';
  import { btnPrimario, btnSecundario, campo, chico, chip, cuerpo, tarjeta, tarjetaCabecera, titulo, tono } from '@/lib/inst';
  import { gruposDeRecursos, type GrupoRecursos, type Recurso, type TipoRecurso } from '@/lib/programaAlumno';
  import BibliografiaModal from '@/modules/resources/programa/components/BibliografiaModal.svelte';
  import type { BibliografiaSyllabus } from '@/types/syllabus.types';
  import { nombreUnidad } from '@/utils/formatters';

  interface BibliografiaItem {
    uuid_bibliografia: string;
    titulo: string;
    autor?: string | null;
    cita?: string | null;
    editorial?: string | null;
    anio: number;
    es_bibliografia_uta: boolean;
    url?: string | null;
    uuid_archivo?: string | null;
    id_unidad?: number | null;
    num_unidad?: number | null;
    nombre_unidad?: string | null;
    href?: string | null;
    href_descarga?: string | null;
    nombre_archivo?: string | null;
  }

  interface UnidadCurso {
    id_unidad: number;
    numero: number;
    titulo: string;
  }

  interface Props {
    curso: { id_curso: number; nombre: string; etiqueta?: string; esta_cerrado?: boolean; fecha_cierre?: string | null };
    hayPrograma: boolean;
    idPrograma?: number | null;
    puedeEditar?: boolean;
    bibliografias?: BibliografiaItem[];
    unidadesCurso?: UnidadCurso[];
    secciones: Array<{ numeral_romano?: string; nombre_seccion: string; contenidos?: Array<{ texto_contenido: string | null }> }>;
  }

  let {
    curso,
    hayPrograma,
    idPrograma = null,
    puedeEditar = false,
    bibliografias = [],
    unidadesCurso = [],
    secciones,
  }: Props = $props();

  let modalOpen = $state(false);
  let guardando = $state(false);
  let errorGuardado = $state<string | null>(null);
  const estaCerrado = $derived(Boolean(curso.esta_cerrado));
  const puedeAgregar = $derived(hayPrograma && puedeEditar && !estaCerrado);

  const flash = $derived(($page.props as any)?.flash ?? {});
  const flashSuccess = $derived(flash.success as string | undefined);
  const flashError = $derived(flash.error as string | undefined);

  function direccionDe(href: string): string {
    try {
      const u = new URL(href);
      return `${u.host}${u.pathname}`.replace(/\/$/, '');
    } catch {
      return href;
    }
  }

  function recursoDesdeTabla(b: BibliografiaItem): Recurso {
    const partes = [b.titulo];
    if (b.autor && b.autor !== 'S/A' && b.autor !== 'Desconocido') partes.push(b.autor);
    if (b.anio) partes.push(`(${b.anio})`);
    const texto = partes.join(' · ');

    if (b.uuid_archivo && !b.es_bibliografia_uta) {
      return {
        texto,
        cita: b.cita ?? undefined,
        tipo: 'archivo',
        href: b.href ?? `/api/bibliografias/${b.uuid_bibliografia}/archivo`,
        descarga: b.href_descarga ?? `/api/bibliografias/${b.uuid_bibliografia}/descarga`,
        direccion: b.nombre_archivo ?? undefined,
      };
    }
    if (b.url) {
      return {
        texto,
        cita: b.cita ?? undefined,
        tipo: 'enlace',
        href: b.url,
        direccion: direccionDe(b.url),
      };
    }
    return {
      texto,
      cita: b.cita ?? undefined,
      tipo: 'libro',
      direccion: b.es_bibliografia_uta ? 'Biblioteca UTA' : undefined,
    };
  }

  function gruposDesdeTabla(items: BibliografiaItem[]): GrupoRecursos[] {
    const porUnidad = new Map<number, GrupoRecursos>();
    const generales: Recurso[] = [];

    for (const item of items) {
      const recurso = recursoDesdeTabla(item);
      if (item.num_unidad != null) {
        const num = item.num_unidad;
        if (!porUnidad.has(num)) {
          porUnidad.set(num, {
            id: `unidad-${num}`,
            titulo: [`Unidad ${num}`, nombreUnidad(item.nombre_unidad)].filter(Boolean).join(' · '),
            corto: `Unidad ${num}`,
            recursos: [],
          });
        }
        porUnidad.get(num)!.recursos.push(recurso);
      } else {
        generales.push(recurso);
      }
    }

    const resultado = [...porUnidad.entries()]
      .sort(([a], [b]) => a - b)
      .map(([, grupo]) => grupo);

    if (generales.length > 0) {
      resultado.push({
        id: 'bibliografia-general',
        titulo: 'Bibliografía general',
        corto: 'General',
        recursos: generales,
      });
    }

    return resultado;
  }

  const grupos = $derived(
    bibliografias.length > 0 ? gruposDesdeTabla(bibliografias) : gruposDeRecursos(secciones as any),
  );

  function guardarBibliografia(data: BibliografiaSyllabus) {
    guardando = true;
    errorGuardado = null;
    router.post(`/docente/cursos/${curso.id_curso}/biblioteca`, data as any, {
      preserveScroll: true,
      onSuccess: () => {
        modalOpen = false;
      },
      onError: (errors) => {
        const primero = Object.values(errors)[0];
        errorGuardado = typeof primero === 'string' ? primero : 'No se pudo guardar la bibliografía.';
      },
      onFinish: () => {
        guardando = false;
      },
    });
  }

  let busqueda = $state('');
  let filtroUnidad = $state('todas');
  let filtroTipo = $state<'todos' | TipoRecurso>('todos');

  const NOMBRE_TIPO: Record<TipoRecurso, string> = { libro: 'Libro o texto', archivo: 'Archivo', enlace: 'Enlace' };
  const ICONO = { libro: BookOpen, archivo: FileText, enlace: Link2 } as const;
  const COLOR: Record<TipoRecurso, string> = {
    libro: 'bg-inst-sel text-inst-ink',
    archivo: 'bg-inst-accion-s text-inst-accion-t',
    enlace: 'bg-inst-info-s text-inst-info',
  };

  const gruposVisibles = $derived(
    grupos
      .filter((g) => filtroUnidad === 'todas' || g.id === filtroUnidad)
      .map((g) => ({
        ...g,
        recursos: g.recursos.filter(
          (r) =>
            (filtroTipo === 'todos' || r.tipo === filtroTipo) &&
            (!busqueda.trim() ||
              r.texto.toLowerCase().includes(busqueda.trim().toLowerCase()) ||
              (r.direccion ?? '').toLowerCase().includes(busqueda.trim().toLowerCase())),
        ),
      })),
  );

  const totalRecursos = $derived(grupos.reduce((acc, g) => acc + g.recursos.length, 0));
</script>

<svelte:head>
  <title>Biblioteca · {curso.etiqueta ?? curso.nombre} | UTAmed</title>
</svelte:head>

<CursoDocenteLayout
  idCurso={curso.id_curso}
  seccion="biblioteca"
  nombre={curso.etiqueta ?? curso.nombre}
  estaCerrado={estaCerrado}
  fechaCierre={curso.fecha_cierre ?? null}
>
  <div class={cuerpo}>
    <div class="flex flex-wrap items-center justify-between gap-3">
      <h2 class="{titulo} m-0 text-2xl leading-[30px]">Biblioteca</h2>
      {#if puedeAgregar}
        <button type="button" onclick={() => { errorGuardado = null; modalOpen = true; }} class="{btnPrimario} {chico}">
          <Plus size={16} aria-hidden="true" />
          Agregar bibliografía
        </button>
      {/if}
    </div>

    {#if flashSuccess}
      <p class="m-0 rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm font-medium text-emerald-800" role="status">
        {flashSuccess}
      </p>
    {/if}
    {#if flashError}
      <p class="m-0 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm font-medium text-red-700" role="alert">
        {flashError}
      </p>
    {/if}

    {#if grupos.length === 0}
      <section class="{tarjeta} px-6 py-8 text-center">
        <p class="m-0 font-bold">{hayPrograma ? 'El programa no registra recursos' : 'Todavía no hay programa'}</p>
        <p class="m-0 mt-1 text-inst-ink-2">
          {hayPrograma
            ? 'Los recursos y la bibliografía se escriben en la sección VIII del programa o se agregan desde aquí.'
            : 'La biblioteca muestra los recursos asociados al programa del curso.'}
        </p>
        {#if puedeAgregar}
          <button type="button" onclick={() => { errorGuardado = null; modalOpen = true; }} class="{btnPrimario} {chico} mt-4">
            <Plus size={16} aria-hidden="true" />
            Agregar bibliografía
          </button>
        {/if}
      </section>
    {:else}
      <div class="{tarjeta} flex flex-wrap items-end gap-3 px-4.5 py-3.5">
        <label class="relative min-w-[220px] flex-[1_1_260px]">
          <span class="sr-only">Buscar recurso</span>
          <Search size={16} aria-hidden="true" class="pointer-events-none absolute top-1/2 left-3 -translate-y-1/2 text-inst-ink-3" />
          <input type="search" bind:value={busqueda} placeholder="Buscar recurso" class="{campo} pl-9" />
        </label>
        {#if grupos.length > 1}
          <label class="flex flex-[0_1_200px] flex-col gap-1 text-[13px] font-bold">
            Sección
            <select bind:value={filtroUnidad} class={campo}>
              <option value="todas">Todas</option>
              {#each grupos as g (g.id)}<option value={g.id}>{g.corto}</option>{/each}
            </select>
          </label>
        {/if}
        <label class="flex flex-[0_1_180px] flex-col gap-1 text-[13px] font-bold">
          Tipo
          <select bind:value={filtroTipo} class={campo}>
            <option value="todos">Todos</option>
            <option value="archivo">Archivo</option>
            <option value="enlace">Enlace</option>
            <option value="libro">Libro o texto</option>
          </select>
        </label>
      </div>

      <div class="flex flex-wrap items-start gap-5">
        <div class="flex min-w-0 flex-[999_1_600px] flex-col gap-4">
          {#each gruposVisibles as g (g.id)}
            <section aria-labelledby="t-{g.id}" class="{tarjeta} overflow-hidden">
              <div class={tarjetaCabecera}>
                <h3 id="t-{g.id}" class="{titulo} m-0 text-[17px] leading-[22px]">{g.titulo}</h3>
                <span class="{chip} {tono.off}">{g.recursos.length}</span>
              </div>
              {#if g.recursos.length === 0}
                <p class="m-0 px-4.5 py-4 text-inst-ink-2">Ningún recurso de este grupo coincide con el filtro.</p>
              {:else}
                <ul class="m-0 list-none p-0">
                  {#each g.recursos as r, i (i)}
                    {@const Icono = ICONO[r.tipo]}
                    <li class="flex flex-wrap items-center gap-3 border-b border-inst-linea px-4.5 py-3 last:border-b-0">
                      <span aria-hidden="true" class="flex size-10 shrink-0 items-center justify-center rounded-md {COLOR[r.tipo]}">
                        <Icono size={20} />
                      </span>
                      <span class="flex min-w-0 flex-1 flex-col gap-0.5">
                        <span class="font-bold text-pretty">{r.texto}</span>
                        {#if r.cita}
                          <span class="text-[13px] italic text-inst-ink-2 text-pretty">{r.cita}</span>
                        {/if}
                        <span class="text-[13px] text-inst-ink-2">
                          {NOMBRE_TIPO[r.tipo]}{r.direccion ? ` · ${r.direccion}` : ''}
                        </span>
                      </span>
                      {#if r.tipo === 'archivo' && r.href}
                        <span class="flex shrink-0 flex-wrap items-center gap-2">
                          <a href={r.href} target="_blank" rel="noopener noreferrer" class="{btnSecundario} {chico}">
                            <Eye size={14} aria-hidden="true" />
                            Ver
                          </a>
                          {#if r.descarga}
                            <a href={r.descarga} class="{btnSecundario} {chico}">
                              <Download size={14} aria-hidden="true" />
                              Descargar
                            </a>
                          {/if}
                        </span>
                      {:else if r.href}
                        <a href={r.href} target="_blank" rel="noopener noreferrer" class="{btnSecundario} {chico}">
                          Abrir
                          <ExternalLink size={14} aria-hidden="true" />
                        </a>
                      {/if}
                    </li>
                  {/each}
                </ul>
              {/if}
            </section>
          {/each}
        </div>

        <aside aria-labelledby="t-biblio-prog" class="{tarjeta} flex-[1_1_300px]">
          <div class={tarjetaCabecera}>
            <h3 id="t-biblio-prog" class="{titulo} m-0 text-[17px] leading-[22px]">Sección VIII del programa</h3>
            <span class="{chip} {tono.off}">{totalRecursos}</span>
          </div>
          <div class="flex flex-col gap-3.5 px-4.5 py-4">
            <span class="text-[13px] text-inst-ink-2">
              Los recursos que agregues aquí se sincronizan con la sección VIII del programa y quedan visibles de inmediato para los estudiantes.
            </span>
            <Link href="/docente/cursos/{curso.id_curso}/programa#seccion-VIII" class="{btnSecundario} {chico} self-start">
              <BookOpen size={16} aria-hidden="true" />
              Ver en el programa
            </Link>
          </div>
        </aside>
      </div>
    {/if}
  </div>

  {#if puedeAgregar}
    <BibliografiaModal
      isOpen={modalOpen}
      unidades={unidadesCurso}
      idCurso={curso.id_curso}
      {idPrograma}
      submitting={guardando}
      serverError={errorGuardado}
      closeOnSave={false}
      onClose={() => { errorGuardado = null; modalOpen = false; }}
      onSave={guardarBibliografia}
    />
  {/if}
</CursoDocenteLayout>
