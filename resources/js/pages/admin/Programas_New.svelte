<script lang="ts">
  import ProgramasListView from '@/modules/resources/programa/components/ProgramasListView.svelte';
  import type { DataSyllabus } from '@/types/syllabus.types';

  interface Programa {
    id_programa: number;
    version_programa: number;
    estado: string;
    creado_por: number;
    revisado_por?: number;
    fecha_creacion: string;
    data_syllabus?: DataSyllabus;
    completenessPercentage?: number;
    creator?: { id_usuario: number; nombre_completo: string };
    reviewer?: { id_usuario: number; nombre_completo: string };
  }

  interface Props {
    cursoId: number;
    cursoNombre: string;
    estaCerrado?: boolean;
    fechaCierre?: string | null;
    programas: Programa[];
    userRole: string;
    userId: number;
  }

  let {
    cursoId,
    cursoNombre,
    estaCerrado = false,
    fechaCierre = null,
    programas,
    userRole,
    userId,
  }: Props = $props();
</script>

<div class="min-h-screen bg-gray-50 py-8">
  <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
    <ProgramasListView
      {programas}
      {cursoId}
      {cursoNombre}
      {estaCerrado}
      {fechaCierre}
      {userRole}
      {userId}
    />
  </div>
</div>
