<script lang="ts">
  /**
   * Vista Admin de Pre-Acta, Verificación Externa y Emisión en representación —
   * /admin/cursos/{curso}/acta (FEAT-05.5).
   */
  import PageHeader from '@/components/admin/PageHeader.svelte';
  import ActaPanel from '@/components/curso/ActaPanel.svelte';
  import AdminLayout from '@/layouts/AdminLayout.svelte';
  import type { ActaShowPayload } from '@/lib/actaDocente';
  import type { BreadcrumbItem } from '@/types';
  import { Link } from '@inertiajs/svelte';

  let props: ActaShowPayload = $props();

  const idCurso = $derived(props.curso.id_curso);
  const nombreCurso = $derived(props.curso.etiqueta ?? props.curso.nombre);

  const breadcrumbs = $derived<BreadcrumbItem[]>([
    { title: 'Inicio', href: '/admin/dashboard' },
    { title: 'Cursos Ofertados', href: '/admin/cursos' },
    { title: `Pre-Acta · ${nombreCurso}`, href: `/admin/cursos/${idCurso}/acta` },
  ]);
</script>

<svelte:head>
  <title>Pre-Acta · {nombreCurso} | Admin UTAmed</title>
</svelte:head>

<AdminLayout {breadcrumbs} width="wide">
  <div class="space-y-4">
    <PageHeader
      title={`Pre-Acta · ${nombreCurso}`}
      subtitle="Revisión de calificaciones, verificación externa en Intranet y emisión en representación administrativa."
    >
      {#snippet secondaryActions()}
        <Link href="/admin/actas/cola" class="btn btn-neutral">Cola de actas</Link>
      {/snippet}
    </PageHeader>

    <ActaPanel
      initialData={props}
      rutaBase={`/admin/cursos/${idCurso}/acta`}
      rutaVolver="/admin/cursos"
      etiquetaVolver="Volver a Cursos Ofertados"
      modoAdmin={true}
      hrefMonitorCola="/admin/actas/cola"
    />
  </div>
</AdminLayout>
