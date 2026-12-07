<?php

namespace App\Models\Curso;

use App\Models\Base\Curso\BaseClase;
use App\Traits\BloqueablePorCursoCerrado;

/**
 * Modelo Clase
 * 
 * Extiende de BaseClase (auto-generado)
 * Agrega aquí tus personalizaciones, relaciones adicionales, etc.
 */
class Clase extends BaseClase
{
    use BloqueablePorCursoCerrado;

    protected function resolverIdCursoParaBloqueo(bool $usarOriginal = false): ?int
    {
        return $this->resolverIdCursoDesdeComponente(
            $this->valorAtributoBloqueo('id_componente', $usarOriginal)
        );
    }
    // Agrega aquí tus métodos personalizados
    // Scopes personalizados
    // Relaciones adicionales
    // Accessors/Mutators
    // etc.
}