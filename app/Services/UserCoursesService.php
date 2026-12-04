<?php

namespace App\Services;

use App\Models\Curso\Programa;
use App\Models\Curso\Curso;
use App\Models\Usuario\Docente;
use App\Models\Usuario\Estudiante;
use App\Models\Usuario\Usuario;
use App\Models\Usuario\UsuarioRolAsignacion;
use Illuminate\Support\Collection;

/**
 * Servicio para obtener los cursos de un usuario según su rol.
 *
 * Centraliza las queries del sidebar (docente_courses, estudiante_courses,
 * ayudante_courses) que antes vivían inline en HandleInertiaRequests.
 *
 * **Todo se resuelve en lote.** Estos métodos corren en el `share()` global, o
 * sea en cada navegación: antes cada curso disparaba dos consultas propias —una
 * para `tiene_programa` y otra para sus permisos—, así que un docente con ocho
 * cursos pagaba dieciséis consultas sólo para pintar el sidebar.
 */
class UserCoursesService
{
    /**
     * Mapea permisos de un usuario para un contexto específico al formato frontend.
     *
     * Hace una consulta por llamada: dentro de un bucle usar
     * {@see permisosPorContexto()}.
     *
     * @param  Usuario  $user  Usuario autenticado
     * @param  int  $contextId  ID del contexto (id_contexto del curso/componente)
     * @return array<
     *  int,
     *  array{
     *   id_permiso: int,
     *   slug: string,
     *   esta_permitido: bool
     *  }
     * >
     */
    public function getPermissionsForContext(Usuario $user, int $contextId): array
    {
        return $this->formatearPermisos(collect($user->getAllPermissions($contextId)));
    }

    /**
     * Cursos del portal docente para la barra lateral: titular, docente de
     * alguno de sus componentes o con permisos de gestión otorgados (ayudante,
     * delegado), sin los que cursa como alumno. No exige ficha docente: el
     * criterio es el de {@see \App\Services\Docente\AccesoPortalDocente}.
     *
     * @return array<
     *  int,
     *  array{
     *   id_curso: int,
     *   nombre: string,
     *   cod_curso: string,
     *   cod_asignatura: ?string,
     *   letra_grupo: ?string,
     *   etiqueta: string,
     *   carrera_nombre: string,
     *   agno_real: int,
     *   semestre_real: int,
     *   tiene_programa: bool,
     *   es_delegado: bool,
     *   permisos: array
     *  }
     * >
     */
    public function getDocenteCourses(Usuario $user): array
    {
        $acceso = app(\App\Services\Docente\AccesoPortalDocente::class);
        $idsCursos = $acceso->idsCursos($user);
        if ($idsCursos === []) {
            return [];
        }
        $delegados = $acceso->idsCursosDelegados($user);

        $cursos = Curso::whereIn('id_curso', $idsCursos)
            ->where('es_plantilla', false)
            ->select('id_curso', 'nombre', 'cod_curso', 'id_contexto', 'agno_real', 'semestre_real', 'letra_grupo', 'id_asignacion_plan')
            ->with(['asignacionPlan.plan.carrera', 'asignacionPlan.asignatura'])
            ->get();

        $conPrograma = $this->cursosConPrograma($cursos);
        $permisosPorCurso = $this->permisosPorCursos($user, $cursos);

        return $cursos
            ->map(fn($curso) => [
                'id_curso'       => $curso->id_curso,
                'nombre'         => $curso->nombre,
                'cod_curso'      => $curso->cod_curso,
                'cod_asignatura' => $curso->asignacionPlan?->asignatura?->cod_asignatura,
                'letra_grupo'    => $curso->letra_grupo,
                'etiqueta'       => $curso->etiqueta(),
                'agno_real'      => $curso->agno_real,
                'semestre_real'  => $curso->semestre_real,
                'carrera_nombre' => $curso->asignacionPlan?->plan?->carrera?->nombre ?? 'N/A',
                'tiene_programa' => $conPrograma->contains($curso->id_curso),
                // Lo tiene sólo por permisos: ni titular ni docente de un componente.
                'es_delegado'    => in_array((int) $curso->id_curso, $delegados, true),
                'permisos'       => $permisosPorCurso[$curso->id_curso] ?? [],
            ])
            ->values()
            ->all();
    }

    /**
     * Cursos en los que un estudiante está inscrito.
     *
     * @return array<
     *  int,
     *  array{
     *   id_curso: int,
     *   nombre: string,
     *   cod_curso: string,
     *   cod_asignatura: ?string,
     *   letra_grupo: ?string,
     *   etiqueta: string,
     *   agno_real: int,
     *   semestre_real: int,
     *   tiene_programa: bool,
     *   permisos: string[]
     *  }
     * >
     */
    public function getEstudianteCourses(Estudiante $estudiante): array
    {
        // Se consulta Curso directamente en vez de traer las inscripciones y
        // sacar el curso de cada una: así se puede acotar con select() y no
        // viajan modelos completos.
        // Sólo los que puede abrir: los que cursa y los que terminó. Un curso
        // retirado, suspendido o anulado conserva su inscripción por
        // componente, y antes aparecía en el menú y daba 403.
        $cursos = Curso::whereHas(
            'componentes.inscripcionComponentes',
            fn($q) => $q->where('id_estudiante', $estudiante->id_estudiante)
        )
            ->whereHas(
                'inscripcionCursos',
                fn($q) => $q->where('id_estudiante', $estudiante->id_estudiante)->deLectura()
            )
            ->select('id_curso', 'nombre', 'cod_curso', 'id_contexto', 'agno_real', 'semestre_real', 'letra_grupo', 'id_asignacion_plan')
            ->with('asignacionPlan.asignatura')
            ->get();

        $conPrograma = $this->cursosConPrograma($cursos);
        $permisosPorCurso = $this->permisosPorCursos($estudiante->usuario, $cursos);

        return $cursos
            ->map(fn($curso) => [
                'id_curso'       => $curso->id_curso,
                'nombre'         => $curso->nombre,
                'cod_curso'      => $curso->cod_curso,
                'cod_asignatura' => $curso->asignacionPlan?->asignatura?->cod_asignatura,
                'letra_grupo'    => $curso->letra_grupo,
                'etiqueta'       => $curso->etiqueta(),
                'agno_real'      => $curso->agno_real,
                'semestre_real'  => $curso->semestre_real,
                'tiene_programa' => $conPrograma->contains($curso->id_curso),
                'permisos'       => $permisosPorCurso[$curso->id_curso] ?? [],
            ])
            ->values()
            ->all();
    }

    /**
     * Cursos donde el usuario actúa como ayudante, con sus permisos efectivos por curso.
     *
     * @param  Collection|null  $allPermsGrouped  Parámetro legado mantenido por compatibilidad de firma.
     * @return array<
     *  int,
     *  array{
     *   id_curso: int,
     *   nombre: string,
     *   cod_curso: string,
     *   cod_asignatura: ?string,
     *   letra_grupo: ?string,
     *   etiqueta: string,
     *   agno_real: int,
     *   semestre_real: int,
     *   tiene_programa: bool,
     *   permisos: string[]
     *  }
     * >
     */
    public function getAyudanteCourses(Usuario $user, ?Collection $allPermsGrouped = null): array
    {
        $contextoIds = UsuarioRolAsignacion::where('id_usuario', $user->id_usuario)
            ->where('esta_activo', true)
            ->where('fue_eliminado', false)
            ->whereHas('rol', fn($q) => $q->whereRaw('LOWER(nombre) = ?', ['ayudante']))
            ->pluck('id_contexto');

        $cursos = Curso::whereIn('id_contexto', $contextoIds)
            ->where('es_plantilla', false)
            ->select('id_curso', 'nombre', 'cod_curso', 'id_contexto', 'agno_real', 'semestre_real', 'letra_grupo', 'id_asignacion_plan')
            ->with('asignacionPlan.asignatura')
            ->get()
            ->unique('id_curso');

        $conPrograma = $this->cursosConPrograma($cursos);
        $permisosPorCurso = $this->permisosPorCursos($user, $cursos);

        return $cursos
            ->map(fn($curso) => [
                'id_curso'       => $curso->id_curso,
                'nombre'         => $curso->nombre,
                'cod_curso'      => $curso->cod_curso,
                'cod_asignatura' => $curso->asignacionPlan?->asignatura?->cod_asignatura,
                'letra_grupo'    => $curso->letra_grupo,
                'etiqueta'       => $curso->etiqueta(),
                'agno_real'      => $curso->agno_real,
                'semestre_real'  => $curso->semestre_real,
                'tiene_programa' => $conPrograma->contains($curso->id_curso),
                'permisos'       => $permisosPorCurso[$curso->id_curso] ?? [],
            ])
            ->values()
            ->all();
    }

    /**
     * IDs de los cursos que tienen programa, en una sola consulta.
     *
     * @param  Collection<int, Curso>  $cursos
     * @return Collection<int, int>
     */
    private function cursosConPrograma(Collection $cursos): Collection
    {
        $ids = $cursos->pluck('id_curso')->unique();

        if ($ids->isEmpty()) {
            return collect();
        }

        return Programa::whereIn('id_curso', $ids)
            ->distinct()
            ->pluck('id_curso');
    }

    /**
     * Resuelve los slugs efectivos por curso en una sola consulta batch sobre `vw_permisos_usuario`.
     *
     * @param  Collection<int, Curso>  $cursos
     * @return array<int, string[]>
     */
    private function permisosPorCursos(?Usuario $user, Collection $cursos): array
    {
        if (!$user || $cursos->isEmpty()) {
            return [];
        }

        return app(\App\Services\Authorization\PermissionValidator::class)
            ->resolveEffectiveSlugsForResources($user, $cursos->keyBy('id_curso'));
    }
}
