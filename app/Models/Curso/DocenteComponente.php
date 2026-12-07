<?php

namespace App\Models\Curso;

use App\Models\Base\Curso\BaseDocenteComponente;
use App\Traits\BloqueablePorCursoCerrado;

/**
 * Modelo DocenteComponente
 * 
 * Extiende de BaseDocenteComponente (auto-generado)
 * Agrega aquí tus personalizaciones, relaciones adicionales, etc.
 */
class DocenteComponente extends BaseDocenteComponente
{
    use BloqueablePorCursoCerrado;

    protected function resolverIdCursoParaBloqueo(bool $usarOriginal = false): ?int
    {
        return $this->resolverIdCursoDesdeComponente(
            $this->valorAtributoBloqueo('id_componente', $usarOriginal)
        );
    }
    protected $fillable = [
        'id_docente',
        'id_componente',
        'es_titular',
    ];
}