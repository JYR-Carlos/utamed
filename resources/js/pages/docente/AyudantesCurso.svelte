<script lang="ts">
  /**
   * «Ayudantes» en la Gestión del curso (PERM-14).
   *
   * Cada docente registra a sus ayudantes, que trabajan donde él: el curso
   * completo o sus componentes. Antes de confirmar ve la lista de permisos
   * que tendrá el ayudante y puede quitarle algunos. Aquí se ven todos los
   * ayudantes del curso, pero cada docente sólo quita a los suyos.
   */
  import { page, router } from '@inertiajs/svelte';
  import CursoDocenteLayout from '@/layouts/CursoDocenteLayout.svelte';
  import { Button } from '@/components/ui/button';
  import * as Card from '@/components/ui/card';
  import { Badge } from '@/components/ui/badge';
  import ListaPermisosAyudante, { type PermisoAyudante } from '@/components/docente/permisos/ListaPermisosAyudante.svelte';
  import { ArrowLeft, Search, UserCheck, UserPlus } from 'lucide-svelte';

  interface Alcance {
    nivel: 'curso' | 'componentes';
    componentes: string[];
  }

  interface Ayudante {
    id_usuario: number;
    nombre: string;
    rut: string;
    curso_completo: boolean;
    componentes: string[];
    duenos: string[];
    es_mio: boolean;
  }

  interface Candidato {
    id_usuario: number;
    nombre_completo: string;
    rut: string;
  }

  interface Props {
    curso: { id_curso: number; nombre: string; cod_curso: string; etiqueta?: string };
    alcance: Alcance | null;
    ayudantes: Ayudante[];
    permisos: PermisoAyudante[];
    dependencias: Record<string, string[]>;
  }

  let { curso, alcance, ayudantes, permisos, dependencias }: Props = $props();

  const base = $derived(`/docente/cursos/${curso.id_curso}`);
  const flash = $derived((($page.props as any).flash ?? {}) as { success?: string; error?: string });
  const errores = $derived((($page.props as any).errors ?? {}) as Record<string, string>);

  let busqueda = $state('');
  let resultados = $state<Candidato[]>([]);
  let buscando = $state(false);
  let buscado = $state(false);
  let seleccionado = $state<Candidato | null>(null);
  let quitados = $state<string[]>([]);
  let enviando = $state(false);
  let porQuitar = $state<number | null>(null);
  let temporizador: ReturnType<typeof setTimeout> | null = null;

  const dondeTrabajan = $derived.by(() => {
    if (!alcance) return '';
    if (alcance.nivel === 'curso') return 'el curso completo';
    const lista = alcance.componentes;
    return lista.length === 1
      ? `tu componente ${lista[0]}`
      : `tus componentes ${lista.slice(0, -1).join(', ')} y ${lista[lista.length - 1]}`;
  });

  function alcanceDe(a: Ayudante): string {
    return a.curso_completo ? 'Curso completo' : a.componentes.join(' · ');
  }

  function alEscribir() {
    resultados = [];
    buscado = false;
    if (temporizador) clearTimeout(temporizador);
    if (busqueda.trim().length >= 3) {
      temporizador = setTimeout(buscar, 350);
    }
  }

  async function buscar() {
    if (busqueda.trim().length < 3) return;
    buscando = true;
    try {
      const res = await fetch(`${base}/ayudantes/buscar?search=${encodeURIComponent(busqueda.trim())}`, {
        headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
      });
      resultados = res.ok ? ((await res.json()) as Candidato[]) : [];
    } catch {
      resultados = [];
    } finally {
      buscando = false;
      buscado = true;
    }
  }

  function elegir(c: Candidato) {
    seleccionado = c;
    quitados = [];
  }

  function cancelar() {
    seleccionado = null;
    quitados = [];
  }

  function confirmar() {
    if (!seleccionado) return;
    enviando = true;
    router.post(
      `${base}/ayudantes`,
      { id_usuario: seleccionado.id_usuario, quitados },
      {
        preserveScroll: true,
        onSuccess: () => {
          seleccionado = null;
          quitados = [];
          busqueda = '';
          resultados = [];
          buscado = false;
        },
        onFinish: () => {
          enviando = false;
        },
      },
    );
  }

  function quitar(a: Ayudante) {
    enviando = true;
    router.delete(`${base}/ayudantes/${a.id_usuario}`, {
      preserveScroll: true,
      onFinish: () => {
        enviando = false;
        porQuitar = null;
      },
    });
  }
</script>

<CursoDocenteLayout idCurso={curso.id_curso} seccion="gestion" subpagina="Ayudantes" nombre={curso.nombre}>
  <div class="mx-auto w-full max-w-[1100px] space-y-6 px-4 pt-4 pb-8 lg:px-10 lg:pt-7">
    <div class="flex flex-wrap items-center gap-4">
      <Button variant="ghost" onclick={() => router.visit(`${base}/gestion`)} class="gap-2">
        <ArrowLeft class="h-4 w-4" />
        Gestión
      </Button>
      <div class="min-w-[200px] flex-1">
        <h1 class="text-2xl font-semibold tracking-tight text-slate-900">Ayudantes</h1>
        <p class="mt-0.5 text-sm text-slate-500">{curso.nombre} • {curso.cod_curso}</p>
      </div>
    </div>

    {#if flash.success}
      <div class="rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-900" role="status">
        {flash.success}
      </div>
    {/if}
    {#if flash.error}
      <div class="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-900" role="alert">
        {flash.error}
      </div>
    {/if}
    {#each Object.values(errores) as mensaje}
      <div class="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-900" role="alert">{mensaje}</div>
    {/each}

    {#if alcance}
      <Card.Root>
        <Card.Header>
          <Card.Title class="flex items-center gap-2">
            <UserPlus class="h-5 w-5 text-blue-700" />
            Registrar un ayudante
          </Card.Title>
          <Card.Description>
            Tus ayudantes trabajan en {dondeTrabajan}: califican, pasan asistencia y arman los grupos de trabajo.
          </Card.Description>
        </Card.Header>
        <Card.Content class="space-y-4">
          {#if !seleccionado}
            <div class="flex gap-2">
              <div class="relative flex-1">
                <Search class="pointer-events-none absolute top-1/2 left-3 h-4 w-4 -translate-y-1/2 text-slate-400" />
                <input
                  type="search"
                  bind:value={busqueda}
                  oninput={alEscribir}
                  onkeydown={(e) => e.key === 'Enter' && buscar()}
                  placeholder="Nombre, apellido o RUT (mínimo 3 letras)"
                  aria-label="Buscar a quién registrar como ayudante"
                  class="w-full rounded-md border border-slate-300 py-2 pr-3 pl-9 text-sm text-slate-900 placeholder:text-slate-400 focus:border-blue-600 focus:ring-1 focus:ring-blue-600 focus:outline-none"
                />
              </div>
            </div>

            {#if buscando}
              <p class="text-sm text-slate-500">Buscando…</p>
            {:else if resultados.length > 0}
              <ul class="divide-y divide-slate-100 rounded-lg border border-slate-200">
                {#each resultados as c (c.id_usuario)}
                  <li class="flex items-center justify-between gap-3 px-3 py-2">
                    <div>
                      <p class="text-sm font-medium text-slate-800">{c.nombre_completo}</p>
                      <p class="text-xs text-slate-500">{c.rut}</p>
                    </div>
                    <Button size="sm" variant="outline" onclick={() => elegir(c)}>Elegir</Button>
                  </li>
                {/each}
              </ul>
            {:else if buscado}
              <p class="text-sm text-slate-500">
                No hay nadie con ese nombre o RUT que pueda ser ayudante. No aparecen los alumnos ni los docentes de este
                curso, ni quienes ya son tus ayudantes.
              </p>
            {/if}
          {:else}
            <div class="flex flex-wrap items-center justify-between gap-3 rounded-lg bg-slate-50 px-4 py-3">
              <div>
                <p class="text-sm font-semibold text-slate-900">{seleccionado.nombre_completo}</p>
                <p class="text-xs text-slate-500">{seleccionado.rut}</p>
              </div>
              <Button size="sm" variant="ghost" onclick={cancelar}>Elegir a otra persona</Button>
            </div>

            <div>
              <h2 class="mb-2 text-sm font-semibold text-slate-800">Permisos que tendrá</h2>
              <ListaPermisosAyudante {permisos} {dependencias} bind:quitados />
            </div>

            <div class="flex flex-wrap justify-end gap-2">
              <Button variant="outline" onclick={cancelar} disabled={enviando}>Cancelar</Button>
              <Button onclick={confirmar} disabled={enviando}>
                {enviando ? 'Registrando…' : 'Confirmar registro'}
              </Button>
            </div>
          {/if}
        </Card.Content>
      </Card.Root>
    {:else}
      <Card.Root class="border-dashed">
        <Card.Content class="py-6 text-sm text-slate-600">
          Cada docente titular de una componente registra a sus propios ayudantes. No eres titular de ninguna
          componente de este curso, así que no puedes registrar ayudantes en él.
        </Card.Content>
      </Card.Root>
    {/if}

    <Card.Root>
      <Card.Header>
        <Card.Title class="flex items-center gap-2">
          <UserCheck class="h-5 w-5 text-slate-600" />
          Ayudantes del curso
        </Card.Title>
        <Card.Description>Quitas sólo a los tuyos. Al quitarlo pierde también lo que le delegaste.</Card.Description>
      </Card.Header>
      <Card.Content>
        {#if ayudantes.length === 0}
          <p class="py-4 text-center text-sm text-slate-500">Este curso todavía no tiene ayudantes.</p>
        {:else}
          <ul class="space-y-2">
            {#each ayudantes as a (a.id_usuario)}
              <li class="rounded-lg border border-slate-200 px-4 py-3">
                <div class="flex flex-wrap items-center justify-between gap-3">
                  <div class="min-w-0">
                    <p class="text-sm font-medium text-slate-800">
                      {a.nombre}
                      {#if a.rut}<span class="ml-1 text-xs font-normal text-slate-500">{a.rut}</span>{/if}
                    </p>
                    <div class="mt-1 flex flex-wrap items-center gap-2 text-xs text-slate-500">
                      <Badge variant="secondary">{alcanceDe(a)}</Badge>
                      {#if a.duenos.length > 0}
                        <span>Ayudante de {a.duenos.join(' y ')}</span>
                      {/if}
                    </div>
                  </div>
                  {#if a.es_mio && porQuitar !== a.id_usuario}
                    <Button size="sm" variant="outline" onclick={() => (porQuitar = a.id_usuario)}>Quitar</Button>
                  {/if}
                </div>
                {#if porQuitar === a.id_usuario}
                  <div class="mt-3 flex flex-wrap items-center justify-between gap-3 rounded-md bg-red-50 px-3 py-2">
                    <p class="text-sm text-red-900">¿Quitar a {a.nombre} como tu ayudante?</p>
                    <div class="flex gap-2">
                      <Button size="sm" variant="outline" onclick={() => (porQuitar = null)} disabled={enviando}>
                        Cancelar
                      </Button>
                      <Button size="sm" variant="destructive" onclick={() => quitar(a)} disabled={enviando}>Quitar</Button>
                    </div>
                  </div>
                {/if}
              </li>
            {/each}
          </ul>
        {/if}
      </Card.Content>
    </Card.Root>
  </div>
</CursoDocenteLayout>
