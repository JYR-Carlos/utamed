<script lang="ts" module>
  export interface PermisoAyudante {
    slug: string;
    grupo: string;
    /** No se ofrece quitarlo (ver la componente). */
    fijo: boolean;
  }
</script>

<script lang="ts">
  /**
   * Lista de permisos que tendrá un ayudante al registrarlo (PERM-14).
   *
   * Todo viene marcado: es lo que da el rol Ayudante. Quien lo registra puede
   * desmarcar; al desmarcar un permiso se desmarcan los que no funcionan sin
   * él (calificar sin ver las actividades, por ejemplo), y al volver a marcar
   * uno se marcan los que necesita. `quitados` es lo desmarcado: es lo que se
   * envía, y el servidor vuelve a cerrar la cascada.
   */
  import { formatSlugAction, resolveCascadeToRevoke, resolveRequiredToGrant } from '@/utils/permisos';

  interface Props {
    permisos: PermisoAyudante[];
    dependencias: Record<string, string[]>;
    quitados?: string[];
  }

  let { permisos, dependencias, quitados = $bindable([]) }: Props = $props();

  const NOMBRE_GRUPO: Record<string, string> = {
    'Grupos de Actividad': 'Grupos de trabajo',
    Actividades: 'Actividades y notas',
  };

  const grupos = $derived.by(() => {
    const mapa = new Map<string, PermisoAyudante[]>();
    for (const p of permisos) {
      const lista = mapa.get(p.grupo) ?? [];
      lista.push(p);
      mapa.set(p.grupo, lista);
    }
    return [...mapa.entries()];
  });

  const delRol = $derived(new Set(permisos.map((p) => p.slug)));
  const marcados = $derived(permisos.length - quitados.filter((s) => delRol.has(s)).length);

  function alternar(p: PermisoAyudante, marcado: boolean) {
    if (p.fijo) return;
    if (marcado) {
      const necesarios = new Set(resolveRequiredToGrant(p.slug, dependencias));
      quitados = quitados.filter((s) => !necesarios.has(s));
    } else {
      const caen = resolveCascadeToRevoke(p.slug, dependencias).filter((s) => delRol.has(s));
      quitados = [...new Set([...quitados, ...caen])];
    }
  }
</script>

<div class="space-y-3">
  <p class="text-[13px] text-slate-600">
    Tendrá <strong class="font-semibold text-slate-800">{marcados} de {permisos.length}</strong> permisos.
    Desmarca lo que no quieras que haga.
  </p>

  <div class="grid gap-3 sm:grid-cols-2">
    {#each grupos as [grupo, delGrupo] (grupo)}
      <fieldset class="rounded-lg border border-slate-200 px-3 py-2.5">
        <legend class="px-1 text-xs font-semibold tracking-wide text-slate-500 uppercase">
          {NOMBRE_GRUPO[grupo] ?? grupo}
        </legend>
        <ul class="space-y-1.5">
          {#each delGrupo as p (p.slug)}
            {@const marcado = !quitados.includes(p.slug)}
            <li>
              <label class="flex items-center gap-2 text-sm text-slate-800 {p.fijo ? 'cursor-default' : 'cursor-pointer'}">
                <input
                  type="checkbox"
                  class="h-4 w-4 rounded border-slate-300 accent-blue-700"
                  checked={marcado}
                  disabled={p.fijo}
                  onchange={(e) => alternar(p, (e.currentTarget as HTMLInputElement).checked)}
                />
                <span>{formatSlugAction(p.slug)}</span>
                {#if p.fijo}
                  <span class="text-xs text-slate-500">(siempre)</span>
                {/if}
              </label>
            </li>
          {/each}
        </ul>
      </fieldset>
    {/each}
  </div>
</div>
