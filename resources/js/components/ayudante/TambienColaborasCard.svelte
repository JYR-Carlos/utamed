<script lang="ts">
  /**
   * Puente hacia el portal docente: se muestra cuando la persona tiene cursos
   * que trabaja sólo por permisos otorgados (su rol Ayudante en el equipo de un
   * curso o un permiso delegado). Evaluar, dar feedback o tomar asistencia se
   * hace allí, no en el área de ayudante.
   */
  import { Link } from '@inertiajs/svelte';
  import { ArrowUpRight, ClipboardCheck } from 'lucide-svelte';

  interface Props {
    total: number;
  }

  let { total }: Props = $props();
</script>

<section class="flex flex-col gap-3 rounded-xl border border-gray-200 bg-white p-5 shadow-[0_1px_3px_rgba(0,0,0,.08)]">
  <div class="flex items-center gap-2">
    <ClipboardCheck class="h-4 w-4 text-ink-2" />
    <h3 class="text-base font-semibold text-ink">También colaboras en el portal docente</h3>
  </div>
  <p class="text-[13px] text-ink-2">
    Tienes permisos en {total === 1 ? 'un curso' : `${total} cursos`}. Lo que te otorgaron (evaluar, dar feedback, tomar
    asistencia…) se hace desde el portal docente.
  </p>
  <Link
    href="/docente/dashboard"
    class="flex w-fit items-center gap-[7px] rounded-lg border border-line bg-white px-3.5 py-2 text-[13.5px] font-medium text-ink no-underline transition-colors hover:bg-slate-50"
  >
    Ir al portal docente
    <ArrowUpRight class="h-[15px] w-[15px] text-ink-2" />
  </Link>
</section>
