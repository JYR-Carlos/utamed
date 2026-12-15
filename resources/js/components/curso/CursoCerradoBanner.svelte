<script lang="ts">
  import { Link } from '@inertiajs/svelte';
  import { Lock } from 'lucide-svelte';
  import { formatearFechaHora } from '@/lib/actaDocente';
  import { aviso, avisoTono } from '@/lib/inst';

  interface Props {
    fechaCierre?: string | null;
    descripcion?: string;
    hrefActa?: string | null;
    variante?: 'inst' | 'dm';
    compacto?: boolean;
    class?: string;
  }

  let {
    fechaCierre = null,
    descripcion = 'No se admiten modificaciones en este curso.',
    hrefActa = null,
    variante = 'inst',
    compacto = false,
    class: clase = '',
  }: Props = $props();

  const contenedor = $derived(
    variante === 'dm'
      ? `flex flex-wrap items-start gap-x-3 gap-y-2 rounded-xl border border-dm-linea border-l-4 border-l-dm-info bg-dm-info-s ${compacto ? 'px-3.5 py-2.5 text-[13px]' : 'px-4 py-3 text-sm'}`
      : `${aviso} ${avisoTono.info} ${compacto ? 'px-3.5 py-2.5 text-[13px]' : 'text-sm'}`,
  );

  const claseIcono = $derived(variante === 'dm' ? 'text-dm-info' : 'text-inst-info');
  const claseTitulo = $derived(variante === 'dm' ? 'text-dm-ink' : 'text-inst-ink');
  const claseTexto = $derived(variante === 'dm' ? 'text-dm-ink-2' : 'text-inst-ink-2');
  const claseEnlace = $derived(variante === 'dm' ? 'text-dm-enlace' : 'text-inst-enlace');
</script>

<div role="status" class="{contenedor} print:hidden {clase}">
  <Lock size={compacto ? 16 : 18} class="mt-0.5 shrink-0 {claseIcono}" aria-hidden="true" />
  <div class="min-w-0 flex-1">
    <p class="m-0 font-bold {claseTitulo}">Curso cerrado por firma oficial en Intranet (solo lectura)</p>
    <p class="mt-0.5 mb-0 {claseTexto}">
      {#if fechaCierre}Cerrado el {formatearFechaHora(fechaCierre)}. {/if}{descripcion}
    </p>
  </div>
  {#if hrefActa}
    <Link
      href={hrefActa}
      class="shrink-0 self-center text-xs font-bold underline underline-offset-2 {claseEnlace}"
    >
      Ver Pre-Acta
    </Link>
  {/if}
</div>
