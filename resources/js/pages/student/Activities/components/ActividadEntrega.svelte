<script lang="ts">
  /**
   * Entrega de la actividad: el plazo, el archivo vigente y lo que se puede
   * hacer con él. El estudiante ve siempre la fecha límite original; la
   * holgura (general o personal) es del docente y no se nombra (decisión
   * 07-10). Con holgura vigente el backend sigue diciendo ACTIVA y la píldora
   * dice «Atrasada · aún se recibe». Va en la columna lateral (en el móvil,
   * en la pestaña Entrega), así que todo se apila; es la segunda parte de la
   * tarjeta que abre ActividadNota, por eso no trae tarjeta propia.
   */
  import { Link } from '@inertiajs/svelte';
  import { CircleAlert, CircleCheck, Clock, Download, Eye, FileText, Lock, PenLine, RefreshCw, Trash2, Upload, Users } from 'lucide-svelte';
  import { btnPrimario, btnSecundario, btnSuave, pildora, tono } from '@/lib/dm';
  import { claveDia, formatBytes, formatDiaCorto } from '@/utils/formatters';
  import { textoCierre } from '@/utils/plazo';

  interface Props {
    fechaLimite: string;
    estado?: string | null;
    esGrupal: boolean;
    sinGrupo: boolean;
    yaEvaluada: boolean;
    puedeSubir: boolean;
    estaCerrado?: boolean;
    entrega?: {
      fecha_emision: string;
      archivo?: {
        nombre_original: string | null;
        peso_bytes: number | null;
        mime_type?: string | null;
        visualizable?: boolean;
      } | null;
    } | null;
    urlDescarga?: string | null;
    /** Mensajería del curso, para el «avísale» de quien no tiene grupo. */
    hrefMensajeria?: string | null;
    onSubir: () => void;
    onBorrar: () => void;
    /** Abre Consultas listo para escribir; sin él (no hay grupo) no hay dónde. */
    onEscribirDocente?: () => void;
  }

  let {
    fechaLimite,
    estado,
    esGrupal,
    sinGrupo,
    yaEvaluada,
    puedeSubir,
    estaCerrado = false,
    entrega = null,
    urlDescarga = null,
    hrefMensajeria = null,
    onSubir,
    onBorrar,
    onEscribirDocente,
  }: Props = $props();

  const hoy = claveDia();
  const dia = $derived(fechaLimite?.slice(0, 10) ?? '');
  const cierre = $derived(dia ? textoCierre(dia) : null);

  // La píldora del plazo. Calificada gana: ya no hay nada que reemplazar.
  const plazo = $derived.by((): { texto: string; tono: keyof typeof tono; icono: typeof Clock } => {
    if (estaCerrado) {
      return { texto: 'Curso cerrado · solo lectura', tono: 'off', icono: Lock };
    }
    if (estado === 'CERRADA') {
      return { texto: dia ? `Plazo cerrado el ${formatDiaCorto(dia)}` : 'Plazo cerrado', tono: 'off', icono: Lock };
    }
    if (yaEvaluada) return { texto: 'Calificada · ya no se reemplaza', tono: 'off', icono: Lock };
    if (!dia) return { texto: 'Sin fecha límite', tono: 'off', icono: Clock };
    if (dia < hoy) return { texto: 'Atrasada · aún se recibe', tono: 'warn', icono: Clock };
    if (dia === hoy) {
      return { texto: 'Vence hoy a las 23:59 (hora de Chile)', tono: 'warn', icono: Clock };
    }
    return { texto: `Vence el ${formatDiaCorto(dia)} a las 23:59 (hora de Chile)`, tono: 'off', icono: Clock };
  });

  const archivo = $derived(entrega?.archivo ?? null);
  const extension = $derived(archivo?.nombre_original?.split('.').pop()?.toUpperCase() ?? '');

  // «PDF · 8,4 MB · entregado el dom 11 oct a las 22:47».
  const detalleArchivo = $derived.by(() => {
    if (!entrega) return '';
    const d = new Date(entrega.fecha_emision);
    const hora = d.toLocaleTimeString('es-CL', { hour: '2-digit', minute: '2-digit', hourCycle: 'h23' });
    return [extension, archivo?.peso_bytes ? formatBytes(archivo.peso_bytes) : '', `entregado el ${formatDiaCorto(d)} a las ${hora}`]
      .filter(Boolean)
      .join(' · ');
  });

  const visualizable = $derived(
    archivo?.visualizable ??
      (archivo?.mime_type === 'application/pdf' || (archivo?.mime_type ?? '').startsWith('image/')),
  );

  const quien = $derived(esGrupal ? 'tu grupo' : 'tú');
</script>

<section aria-labelledby="t-entrega" class="border-t border-dm-linea">
  <div class="flex flex-col items-start gap-2 px-4 pt-4 lg:px-5 lg:pt-5">
    <h3 id="t-entrega" class="text-base leading-[22px] font-bold">{esGrupal ? 'Entrega del grupo' : 'Tu entrega'}</h3>
    {#if !sinGrupo}
      {@const Icono = plazo.icono}
      <span class="{pildora} {tono[plazo.tono]}">
        <Icono size={14} aria-hidden="true" />
        {plazo.texto}
      </span>
    {/if}
  </div>

  <div class="flex flex-col gap-3.5 p-4 lg:p-5">
    {#if sinGrupo}
      <div class="flex items-start gap-4">
        <span class="flex size-12 shrink-0 items-center justify-center rounded-full bg-dm-sutil text-dm-ink-3">
          <Users size={22} aria-hidden="true" />
        </span>
        <div class="flex flex-col gap-1">
          <span class="text-base leading-[22px] font-semibold">
            {esGrupal ? 'Aún no tienes grupo en esta actividad' : 'Tu registro en esta actividad aún no está listo'}
          </span>
          <span class="text-sm leading-5 text-dm-ink-2">
            {esGrupal
              ? 'Cuando tu docente te asigne a un grupo podrás entregar y escribirle en Consultas. Si crees que es un error, avísale.'
              : 'Avisa a tu docente para que lo revise: sin él no puedes entregar ni escribir en Consultas.'}
          </span>
          {#if hrefMensajeria && !estaCerrado}
            <Link href={hrefMensajeria} class="{btnSecundario} mt-2 self-start">Escribir al equipo docente</Link>
          {/if}
        </div>
      </div>
    {:else if entrega}
      <div class="flex flex-col gap-3 rounded-[10px] border border-dm-linea p-3">
        <span class="flex min-w-0 items-center gap-3">
          <span class="flex size-10 shrink-0 items-center justify-center rounded-lg bg-(--curso-s) text-(--curso-t)">
            <FileText size={20} aria-hidden="true" />
          </span>
          <span class="flex min-w-0 flex-1 flex-col">
            <span class="truncate text-[15px] font-semibold">{archivo?.nombre_original ?? 'Archivo entregado'}</span>
            <span class="text-[13px] leading-[18px] text-dm-ink-3">{detalleArchivo}</span>
          </span>
        </span>
        {#if urlDescarga}
          <!-- Ver y descargar, los dos a la vista (OBS-38). -->
          <span class="flex flex-wrap gap-2">
            {#if visualizable}
              <a href={`${urlDescarga}?ver=1`} target="_blank" rel="noopener noreferrer" class="{btnSuave} min-h-10 flex-1 px-3! whitespace-nowrap">
                <Eye size={16} aria-hidden="true" />{archivo?.mime_type === 'application/pdf' ? 'Ver PDF' : 'Ver'}<span class="sr-only"
                  >{' '}(se abre en otra pestaña)</span
                >
              </a>
            {/if}
            <a href={urlDescarga} class="{btnSecundario} min-h-10 flex-1 px-3! whitespace-nowrap">
              <Download size={16} aria-hidden="true" />Descargar
            </a>
          </span>
        {/if}
      </div>

      {#if puedeSubir}
        <div class="flex flex-col gap-3">
          <span class="flex items-center gap-2 text-sm leading-5 text-dm-ink-2">
            <CircleCheck size={16} aria-hidden="true" class="shrink-0 text-dm-ok" />
            Entregada. Puedes reemplazarla mientras el plazo siga abierto.
          </span>
          <div class="flex flex-wrap gap-2">
            <button type="button" class="{btnSecundario} flex-1" onclick={onSubir}>
              <RefreshCw size={16} aria-hidden="true" />Reemplazar entrega
            </button>
            <button
              type="button"
              class="inline-flex min-h-11 cursor-pointer items-center gap-2 rounded-[10px] px-3 text-sm font-semibold text-dm-error hover:bg-dm-error-s"
              onclick={onBorrar}
            >
              <Trash2 size={16} aria-hidden="true" />Eliminar
            </button>
          </div>
        </div>
      {/if}
    {:else if puedeSubir}
      <div class="flex flex-col gap-3.5">
        <div class="flex items-start gap-3">
          <span class="flex size-10 shrink-0 items-center justify-center rounded-full bg-dm-sutil text-dm-ink-3">
            <Upload size={20} aria-hidden="true" />
          </span>
          <div class="flex flex-col gap-1">
            <span class="text-base leading-[22px] font-semibold">
              {esGrupal ? 'Tu grupo todavía no entrega' : 'Todavía no entregas'}
            </span>
            <span class="text-sm leading-5 text-dm-ink-2">
              Sube un PDF o un archivo comprimido.
              {esGrupal ? 'Cualquier integrante puede hacerlo, y una' : 'Una'} entrega nueva reemplaza a la anterior mientras el plazo siga abierto.
            </span>
          </div>
        </div>
        <button type="button" class="{btnPrimario} min-h-12 w-full px-5 text-base lg:min-h-11 lg:text-[15px]" onclick={onSubir}>
          <Upload size={18} aria-hidden="true" />Subir entrega
        </button>
      </div>
    {:else}
      <div class="flex items-start gap-4">
        <span class="flex size-12 shrink-0 items-center justify-center rounded-full bg-dm-sutil text-dm-ink-3">
          <CircleAlert size={22} aria-hidden="true" />
        </span>
        <div class="flex flex-col gap-1">
          <span class="text-base leading-[22px] font-semibold">Sin entrega registrada</span>
          <span class="text-sm leading-5 text-dm-ink-2">
            {#if estaCerrado}
              Este curso está cerrado (solo lectura) y no admite nuevas entregas.
            {:else if estado === 'CERRADA'}
              {`El plazo cerró sin que ${quien === 'tú' ? 'entregaras' : 'tu grupo entregara'}. Si crees que es un error, escríbele a tu docente.`}
            {:else}
              Esta actividad ya no recibe entregas.
            {/if}
          </span>
          {#if !estaCerrado && estado === 'CERRADA' && onEscribirDocente}
            <button type="button" class="{btnSecundario} mt-2 self-start" onclick={onEscribirDocente}>
              <PenLine size={16} aria-hidden="true" />Escribir a mi docente
            </button>
          {/if}
        </div>
      </div>
    {/if}

    {#if cierre?.local && !sinGrupo && estado !== 'CERRADA' && !yaEvaluada && !estaCerrado}
      <span class="text-[13px] leading-[18px] text-dm-ink-3">En tu hora local cierra el {cierre.local}.</span>
    {/if}
  </div>
</section>
