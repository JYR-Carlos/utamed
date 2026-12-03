<?php

namespace App\Services\Curso;

use App\Enums\DB\TipoActividad;
use App\Models\Agenda\Actividad;
use App\Models\Curso\Componente;
use App\Models\Curso\Curso;
use Illuminate\Support\Collection;

/**
 * Gestiona la actividad especial de tipo EXAMEN por componente que genera acta.
 *
 * Regla vigente de la carrera: cada curso tiene 1 componente oficial
 * (`genera_acta = true`, primero en orden C > T > L) y 1 actividad EXAMEN
 * asociada a cada componente con `genera_acta = true`.
 *
 * El diseño está desacoplado por componente para admitir en el futuro carreras
 * con múltiples componentes generadores de acta o reglas distintas.
 *
 * La actividad EXAMEN nace oculta (`visible = false`), individual
 * (`es_grupal = false`), sin unidad (`id_unidad = null`), sin ponderación en el
 * promedio parcial (`ponderacion = 0`) y sin grupos creados (Opción 2: los
 * grupos individuales se crean automáticamente cuando el docente la marca
 * `visible = true`, y cualquier nuevo inscrito los recibe automáticamente vía
 * `InscripcionCurso::saved` + `GrupoIndividualService`).
 */
class ExamenActividadService
{
    /**
     * Asegura que cada componente con `genera_acta = true` del curso posea su
     * actividad EXAMEN (idempotente). No actúa sobre cursos plantilla.
     *
     * @return Collection<int, Actividad>
     */
    public function asegurarExamenesParaCurso(Curso $curso): Collection
    {
        if ($curso->es_plantilla) {
            return collect();
        }

        $componentes = $curso->componentes()
            ->where('genera_acta', true)
            ->orderBy('id_componente')
            ->get();

        // Fallback defensivo solo si ningún componente tiene genera_acta aún,
        // respetando el orden institucional C > T > L (ver docs/Business_Logic/actas/actas.md).
        if ($componentes->isEmpty()) {
            $principal = $this->resolverComponentePrincipalPorOrdenCTL($curso);
            $componentes = $principal ? collect([$principal]) : collect();
        }

        return $componentes
            ->map(fn (Componente $componente) => $this->asegurarExamenParaComponente($componente))
            ->values();
    }

    /**
     * Devuelve el EXAMEN existente del componente o lo crea si aún no existe.
     */
    public function asegurarExamenParaComponente(Componente $componente): Actividad
    {
        $existente = Actividad::where('id_componente', $componente->id_componente)
            ->where('tipo_actividad', TipoActividad::EXAMEN->value)
            ->first();

        if ($existente) {
            return $existente;
        }

        return Actividad::create([
            'nombre'                            => 'Examen',
            'fecha_limite'                      => null,
            'nro_dias_adicionales_para_bloqueo' => 0,
            'visible'                           => false,
            'ponderacion'                       => 0,
            'exigencia'                         => 60,
            'tipo_actividad'                    => TipoActividad::EXAMEN->value,
            'tipo_entrega'                      => 'presencial',
            'es_grupal'                         => false,
            'max_integrantes'                   => 1,
            'es_plantilla'                      => false,
            'id_componente'                     => $componente->id_componente,
            'id_unidad'                         => null,
        ]);
    }

    /**
     * Obtiene la actividad EXAMEN del curso (priorizando el componente genera_acta = true).
     */
    public function obtenerExamenDeCurso(Curso $curso): ?Actividad
    {
        return Actividad::whereHas('componente', fn ($q) => $q->where('id_curso', $curso->id_curso))
            ->where('tipo_actividad', TipoActividad::EXAMEN->value)
            ->orderBy('id_actividad')
            ->first();
    }

    /**
     * Resuelve el componente principal en orden Cátedra > Taller > Laboratorio.
     */
    private function resolverComponentePrincipalPorOrdenCTL(Curso $curso): ?Componente
    {
        $componentes = $curso->componentes()->with('tipoComponente')->get();
        if ($componentes->isEmpty()) {
            return null;
        }

        $prioridad = function (Componente $c): int {
            $tipo = str_replace(
                ['Á', 'É', 'Í', 'Ó', 'Ú'],
                ['A', 'E', 'I', 'O', 'U'],
                mb_strtoupper(trim((string) ($c->tipoComponente?->tipo ?? '')))
            );

            return match ($tipo) {
                'CATEDRA'     => 1,
                'TALLER'      => 2,
                'LABORATORIO' => 3,
                default       => 99,
            };
        };

        return $componentes->sortBy($prioridad)->first();
    }
}
