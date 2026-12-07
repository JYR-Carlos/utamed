<?php

namespace App\Models\Agenda;

use App\Enums\DB\EstadoActividadAsignada;
use App\Models\Base\Agenda\BaseActividadAsignadaGrupo;
use App\Traits\BloqueablePorCursoCerrado;

/**
 * Modelo ActividadAsignadaGrupo
 * 
 * Extiende de BaseActividadAsignadaGrupo (auto-generado)
 * Agrega aquí tus personalizaciones, relaciones adicionales, etc.
 */
class ActividadAsignadaGrupo extends BaseActividadAsignadaGrupo
{
    use BloqueablePorCursoCerrado;

    protected function resolverIdCursoParaBloqueo(bool $usarOriginal = false): ?int
    {
        return $this->resolverIdCursoDesdeActividad(
            $this->valorAtributoBloqueo('id_actividad', $usarOriginal)
        );
    }
    /**
     * Cómo se nombra un grupo ante el docente.
     *
     * En una actividad individual el «grupo» de 1 persona sólo emula su registro
     * individual: se muestra el nombre del estudiante, nunca el id del grupo. En
     * una grupal vale el nombre propio del grupo (`nombre_grupo`, que ponen sus
     * integrantes) y, si todavía no lo tiene, «Grupo N», con N la posición dentro
     * de la actividad —no el id interno, que es global a toda la tabla—.
     *
     * @param  string|null  $nombreEstudiante  Nombre del único integrante (individual).
     * @param  int  $posicion  Posición del grupo dentro de la actividad, desde 1.
     */
    public static function etiqueta(bool $esGrupal, ?string $nombreGrupo, ?string $nombreEstudiante, int $posicion): string
    {
        if (!$esGrupal) {
            $nombre = trim((string) $nombreEstudiante);

            return $nombre !== '' ? $nombre : 'Estudiante';
        }

        $nombre = trim((string) $nombreGrupo);

        return $nombre !== '' ? $nombre : "Grupo {$posicion}";
    }

    /**
     * Obtiene todos los integrantes del grupo con sus detalles de estudiante
     */
    public function miembros()
    {
        return $this->hasMany(IntegranteGrupo::class, 'id_actividad_asignada_grupo', 'id_actividad_asignada_grupo');
    }

    /**
     * Obtiene todos los mensajes/entregas del grupo a través de agenda
     */
    public function entregas()
    {
        return $this->hasMany(Agenda::class, 'id_actividad_asignada_grupo', 'id_actividad_asignada_grupo');
    }

    /**
     * Si el docente ya evaluó al grupo.
     *
     * Las evaluaciones no quedan amarradas a una entrega: `id_agenda_entrega`
     * es opcional y en una actividad formativa no hay nota. Por eso no basta
     * con mirar la nota ni el archivo evaluado; cualquier fila del grupo con
     * registro en agenda.evaluacion cuenta como evaluación.
     */
    public function yaFueEvaluado(): bool
    {
        return $this->nota !== null
            || $this->miembros()->whereNotNull('nota_individual')->exists()
            || $this->entregas()->whereHas('evaluacion')->exists();
    }

    /**
     * Verifica si el grupo registra al menos una entrega de archivo vigente
     * (no cancelada por el estudiante).
     */
    public function tieneEntregaVigente(): bool
    {
        return $this->entregas()->entregasVigentes()->exists();
    }

    /**
     * Determina si la actividad está pendiente de entrega para este grupo:
     * - La actividad requiere entrega (no es 'Sin entrega').
     * - No se encuentra en estado CERRADA.
     * - El grupo no registra entrega vigente confirmada.
     * - El grupo aún no ha sido evaluado.
     */
    public function estaPendienteEntrega(?Actividad $actividad = null): bool
    {
        $act = $actividad ?? $this->actividad;

        if ($act && strtolower($act->tipo_entrega ?? '') === 'sin entrega') {
            return false;
        }

        if ($this->estaCerrada($act)) {
            return false;
        }

        if ($this->exists && $this->tieneEntregaVigente()) {
            return false;
        }

        if ($this->exists && $this->yaFueEvaluado()) {
            return false;
        }

        return true;
    }

    /**
     * Obtiene los miembros con sus datos de estudiante cargados
     */
    public function getMiembrosConDetalles()
    {
        return $this->miembros()
            ->with('estudiante.usuario')
            ->get()
            ->map(function ($miembro) {
                return [
                    'id_asignado_actividad' => $miembro->id_asignado_actividad,
                    'id_estudiante' => $miembro->id_estudiante,
                    'nota_individual' => $miembro->nota_individual !== null ? (float) $miembro->nota_individual : null,
                    'diferencia_decimas' => $miembro->diferencia_decimas !== null ? (float) $miembro->diferencia_decimas : 0.0,
                    'nombre_completo' => $miembro->estudiante?->usuario?->nombre_apellidos_primero ?? '',
                    'rut' => $miembro->estudiante?->usuario?->rut,
                ];
            })
            ->sortBy('nombre_completo')
            ->values();
    }

    /**
     * Deriva el estado específico de la actividad para este grupo,
     * sumando la holgura base de la actividad y la holgura personal del grupo.
     * 
     * Reglas:
     * - No visible + Pre-Fin (+holgura total)  => PLANIFICADA
     * - Visible    + Pre-Fin (+holgura total)  => ACTIVA
     * - Visible    + Post-Fin (+holgura total) => CERRADA
     * - No visible + Post-Fin (+holgura total) => NO VISIBLE
     */
    public function calcularEstadoGrupo(?Actividad $actividad = null): string
    {
        $act = $actividad ?? $this->actividad;
        
        $holguraBase = (int) ($act?->nro_dias_adicionales_para_bloqueo ?? 0);
        $holguraPersonal = (int) ($this->nro_dias_adicionales_para_bloqueo_personal ?? 0);
        $holguraTotal = $holguraBase + $holguraPersonal;

        if ($act?->fecha_limite) {
            $fechaFinConHolgura = \Carbon\Carbon::parse($act->fecha_limite)->endOfDay()->addDays($holguraTotal);
            $esPostFin = \Carbon\Carbon::now()->greaterThan($fechaFinConHolgura);
        } else {
            $esPostFin = false;
        }

        $esVisible = (bool) $act?->getAttribute('visible');

        if (!$esVisible) {
            return $esPostFin ? 'NO VISIBLE' : 'PLANIFICADA';
        }

        return $esPostFin ? 'CERRADA' : 'ACTIVA';
    }

    /**
     * Determina si la actividad para este grupo se encuentra en estado CERRADA.
     */
    public function estaCerrada(?Actividad $actividad = null): bool
    {
        return $this->calcularEstadoGrupo($actividad) === EstadoActividadAsignada::CERRADA->value;
    }

    /**
     * Persiste en la BD el estado calculado (calcularEstadoGrupo), si difiere
     * del guardado. El registro no queda "vivo" por sí solo -nada recalcula el
     * paso del tiempo-, así que hay que llamar a esto en los puntos donde se
     * lee o se escribe el grupo para que la columna no quede pegada en el
     * valor con el que se creó.
     *
     * 'NO VISIBLE' no es un valor válido de agenda.en_estado_actividad_asignada
     * (sólo PLANIFICADA/ACTIVA/CERRADA), así que en ese caso no se escribe nada
     * y la columna conserva su último estado persistible.
     *
     * @return bool true si el registro se actualizó.
     */
    public function sincronizarEstado(?Actividad $actividad = null): bool
    {
        $estadoCalculado = $this->calcularEstadoGrupo($actividad);

        if (!EstadoActividadAsignada::tryFrom($estadoCalculado)) {
            return false;
        }

        if ($this->estado_actividad_asignada?->value === $estadoCalculado) {
            return false;
        }

        $this->estado_actividad_asignada = $estadoCalculado;
        $this->save();

        return true;
    }
}