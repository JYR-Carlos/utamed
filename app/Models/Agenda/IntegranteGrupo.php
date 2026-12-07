<?php

namespace App\Models\Agenda;

use App\Models\Base\Agenda\BaseIntegranteGrupo;
use App\Traits\BloqueablePorCursoCerrado;

/**
 * Modelo IntegranteGrupo
 * 
 * Extiende de BaseIntegranteGrupo (auto-generado)
 * Agrega aquí tus personalizaciones, relaciones adicionales, etc.
 */
class IntegranteGrupo extends BaseIntegranteGrupo
{
    use BloqueablePorCursoCerrado;

    protected function resolverIdCursoParaBloqueo(bool $usarOriginal = false): ?int
    {
        return $this->resolverIdCursoDesdeGrupo(
            $this->valorAtributoBloqueo('id_actividad_asignada_grupo', $usarOriginal)
        );
    }
    /**
     * Obtiene los detalles del estudiante
     */
    public function getDetallesEstudiante()
    {
        return [
            'id_estudiante' => $this->id_estudiante,
            'nombre_completo' => $this->estudiante?->usuario?->nombre_apellidos_primero ?? '',
            'rut' => $this->estudiante?->usuario?->rut,
            'email' => $this->estudiante?->usuario?->email,
        ];
    }
}