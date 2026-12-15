<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CursoResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        // Cargar programa actual del curso si existe. Si el llamador ya
        // precargó 'programas' (p. ej. filtrada a es_actual=true desde un
        // listado paginado), se usa esa colección en memoria; si no
        // (show()/previewCopia() sobre un único curso), se consulta directo.
        // Sin esto, CursoResource::collection() sobre N cursos disparaba N
        // consultas adicionales (N+1) en cada carga del listado admin.
        $programa = $this->relationLoaded('programas')
            ? $this->programas->first()
            : $this->programas()->where('es_actual', true)->first();

        $acta = $this->relationLoaded('acta')
            ? $this->acta
            : $this->acta()->first();

        // Docente del componente Cátedra (para mostrar en tabla)
        $componenteCatedra = $this->relationLoaded('componentes')
            ? $this->componentes->first(fn($c) => optional($c?->tipoComponente)->tipo === 'Cátedra')
            : null;
        $docenteTitular = $this->relationLoaded('docenteTitular') ? $this->docenteTitular : null;
        $docenteUser = $docenteTitular?->usuario;

        return [
            'id_curso' => $this->id_curso,
            'cod_curso' => $this->cod_curso,
            'nombre' => $this->nombre,
            'fecha_inicio' => $this->fecha_inicio,
            'fecha_fin' => $this->fecha_fin,
            'indice_grupo' => $this->indice_grupo,
            'letra_grupo' => $this->letra_grupo,
            'es_plantilla' => (bool) $this->es_plantilla,
            'agno_real' => $this->agno_real,
            'semestre_real' => $this->semestre_real,
            'id_asignacion_plan' => $this->id_asignacion_plan,
            'id_docente_titular' => $this->id_docente_titular,
            
            // Computed properties for table display
            'asignatura_nombre'    => $this->asignacionPlan?->asignatura?->nombre,
            'carrera_nombre'       => $this->asignacionPlan?->plan?->carrera?->nombre,
            'id_carrera'           => $this->asignacionPlan?->plan?->carrera?->id_carrera,
            'numero_semestre'      => $this->asignacionPlan?->semestre_planificado,
            'docente_nombre'       => $docenteUser
                ? trim(($docenteUser->nombre1 ?? '') . ' ' . ($docenteUser->apellido1 ?? ''))
                : null,
            'docente_email'        => $docenteUser?->email,
            'docente_cargo'        => $docenteTitular?->cargo,
            // Asignatura details for quick-view modal
            'cod_asignatura'       => $this->asignacionPlan?->asignatura?->cod_asignatura,
            'creditos_sct'         => $this->asignacionPlan?->asignatura?->creditos_sct,
            'horas_catedra'        => $this->asignacionPlan?->asignatura?->horas_catedra,
            'horas_taller'         => $this->asignacionPlan?->asignatura?->horas_taller,
            'horas_laboratorio'    => $this->asignacionPlan?->asignatura?->horas_laboratorio,
            'horas_dirigidas'      => $this->asignacionPlan?->asignatura?->horas_dirigidas,
            'horas_autonomas'      => $this->asignacionPlan?->asignatura?->horas_autonomas,
            
            // Programa information
            'has_programa' => $programa !== null,
            'programa_estado' => $programa?->estado,
            'id_programa' => $programa?->id_programa,

            // Pre-Acta y cierre
            'estado_acta' => $acta?->estado_acta ?? $this->estado_acta,
            'acta_version_actual' => (int) ($acta?->version_actual ?? 0),
            'esta_cerrado' => $this->estaCerrado(),
            'fecha_cierre' => $this->fecha_cierre?->toIso8601String(),
            
            // Fechas límite de entrega del programa y sincronización
            'fecha_limite_entrega_basico'   => $this->fecha_limite_entrega_basico?->toIso8601String(),
            'fecha_limite_entrega_syllabus' => $this->fecha_limite_entrega_syllabus?->toIso8601String(),
            'fecha_ultima_sincronizacion'   => $this->fecha_ultima_sincronizacion?->toIso8601String(),
            
            // Relationships
            'asignacionPlan' => new AsignacionPlanResource($this->whenLoaded('asignacionPlan')),
            'componentes' => ComponenteResource::collection($this->whenLoaded('componentes')),
            'inscripcionCursos' => InscripcionCursoResource::collection($this->whenLoaded('inscripcionCursos')),
        ];
    }
}
