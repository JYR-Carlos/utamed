<script lang="ts">
  /**
   * Vista de Pre-Acta, Verificación Externa y Emisión del curso —
   * /docente/cursos/{curso}/acta (FEAT-05.4).
   */
  import ActaPanel from '@/components/curso/ActaPanel.svelte';
  import CursoDocenteLayout from '@/layouts/CursoDocenteLayout.svelte';
  import type { ActaShowPayload } from '@/lib/actaDocente';

  let props: ActaShowPayload = $props();

  const idCurso = $derived(props.curso.id_curso);
  const nombreCurso = $derived(props.curso.etiqueta ?? props.curso.nombre);
</script>

<svelte:head>
  <title>Pre-Acta y cierre · {nombreCurso} | UTAmed</title>
</svelte:head>

<CursoDocenteLayout
  {idCurso}
  seccion="gestion"
  subpagina="Pre-Acta y cierre"
  nombre={nombreCurso}
  estaCerrado={props.curso.esta_cerrado}
  fechaCierre={props.curso.fecha_cierre}
  ocultarBannerCerrado={true}
>
  <ActaPanel
    initialData={props}
    rutaBase={`/docente/cursos/${idCurso}/acta`}
    rutaVolver={`/docente/cursos/${idCurso}/gestion`}
    etiquetaVolver="Volver a Gestión"
  />
</CursoDocenteLayout>
