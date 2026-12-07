<?php

namespace App\Models\Agenda;

use App\Enums\DB\EstadoRubrica;
use App\Enums\DB\TipoActividad;
use App\Models\Agenda\Evaluacion;
use App\Models\Base\Agenda\BaseActividad;
use App\Traits\BloqueablePorCursoCerrado;
use DateTimeInterface;

/**
 * Modelo Actividad
 *
 * Extiende de BaseActividad (auto-generado)
 * Agrega aquí tus personalizaciones, relaciones adicionales, etc.
 *
 * @property \Illuminate\Support\Carbon|null $fecha_limite
 */
class Actividad extends BaseActividad
{
    use BloqueablePorCursoCerrado;

    protected function resolverIdCursoParaBloqueo(bool $usarOriginal = false): ?int
    {
        return $this->resolverIdCursoDesdeComponente(
            $this->valorAtributoBloqueo('id_componente', $usarOriginal)
        );
    }
    /**
     * Casts adicionales a los ya declarados en BaseActividad.
     *
     * Se usa el método casts() y no la propiedad $casts porque Laravel fusiona
     * ambos (array_merge), mientras que redeclarar la propiedad reemplazaría
     * los casts de la clase base (tipo_actividad, visible, es_grupal…).
     */
    protected function casts(): array
    {
        return [
            // agenda.actividad.fecha_limite es DATE: sin este cast llega como
            // string y revienta todo el código que la trata como Carbon.
            'fecha_limite' => 'date',
        ];
    }

    /**
     * Serializa las fechas como 'Y-m-d' (sin hora ni zona horaria).
     *
     * fecha_limite es una fecha-solo-día; enviarla como ISO8601 con hora UTC
     * provocaría desfases de un día al mostrarla en Chile (UTC-4/-3).
     */
    protected function serializeDate(DateTimeInterface $date): string
    {
        return $date->format('Y-m-d');
    }

    /**
     * Deriva el estado base de la actividad según su visibilidad y su fecha límite ajustada por la holgura base.
     * 
     * Reglas:
     * - No visible + Pre-Fin (+holgura base)  => PLANIFICADA
     * - Visible    + Pre-Fin (+holgura base)  => ACTIVA
     * - Visible    + Post-Fin (+holgura base) => CERRADA
     * - No visible + Post-Fin (+holgura base) => NO VISIBLE
     */
    public function calcularEstadoBase(): string
    {
        $diasHolgura = (int) ($this->nro_dias_adicionales_para_bloqueo ?? 0);
        
        if ($this->fecha_limite) {
            $fechaFinConHolgura = \Carbon\Carbon::parse($this->fecha_limite)->endOfDay()->addDays($diasHolgura);
            $esPostFin = \Carbon\Carbon::now()->greaterThan($fechaFinConHolgura);
        } else {
            $esPostFin = false;
        }

        $esVisible = (bool) $this->getAttribute('visible');

        if (!$esVisible) {
            return $esPostFin ? 'NO VISIBLE' : 'PLANIFICADA';
        }

        return $esPostFin ? 'CERRADA' : 'ACTIVA';
    }

    /**
     * Alias de retrocompatibilidad que delega a calcularEstadoBase().
     */
    public function calcularEstado(): string
    {
        return $this->calcularEstadoBase();
    }

    /**
     * Determina si la actividad se encuentra en estado CERRADA.
     */
    public function estaCerrada(): bool
    {
        return $this->calcularEstadoBase() === 'CERRADA';
    }

    /**
     * Indica si esta actividad es el Examen especial del componente/curso.
     */
    public function esExamen(): bool
    {
        return $this->tipo_actividad === TipoActividad::EXAMEN;
    }

    /**
     * Indica si esta actividad se evalúa con calificación numérica (SUMATIVA o EXAMEN).
     */
    public function esEvaluacionNumerica(): bool
    {
        return in_array($this->tipo_actividad, [TipoActividad::SUMATIVA, TipoActividad::EXAMEN], true);
    }

    /**
     * Determina si la actividad ya tiene evaluaciones iniciadas o registradas,
     * lo cual congela la rúbrica impidiendo cualquier edición posterior.
     */
    public function hanComenzadoEvaluaciones(): bool
    {
        // 1. Rúbrica explícitamente cerrada
        if ($this->rubricas()->where('estado_rubrica', EstadoRubrica::CERRADA)->exists()) {
            return true;
        }

        // 2. Evaluaciones asociadas a cualquiera de las rúbricas de la actividad
        if ($this->rubricas()->whereHas('evaluaciones')->exists()) {
            return true;
        }

        // 3. Evaluaciones asociadas a grupos de esta actividad (vía agenda)
        return Evaluacion::whereHas('agenda.actividadAsignadaGrupo', function ($q) {
            $q->where('id_actividad', $this->id_actividad);
        })->exists();
    }
}