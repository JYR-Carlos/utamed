<?php

namespace App\Models\Curso;

use App\Models\Base\Curso\BaseAsistencia;
use App\Traits\BloqueablePorCursoCerrado;
use Illuminate\Support\Facades\DB;

/**
 * Modelo Asistencia
 * 
 * Extiende de BaseAsistencia (auto-generado)
 * Agrega aquí tus personalizaciones, relaciones adicionales, etc.
 */
class Asistencia extends BaseAsistencia
{
    use BloqueablePorCursoCerrado;

    protected function resolverIdCursoParaBloqueo(bool $usarOriginal = false): ?int
    {
        $idClase = $this->valorAtributoBloqueo('id_clase', $usarOriginal);
        if (!is_numeric($idClase)) {
            return null;
        }

        $idCurso = DB::table('curso.clase as cl')
            ->join('curso.componente as c', 'c.id_componente', '=', 'cl.id_componente')
            ->where('cl.id_clase', (int) $idClase)
            ->value('c.id_curso');

        return is_numeric($idCurso) ? (int) $idCurso : null;
    }
    // Agrega aquí tus métodos personalizados
    // Scopes personalizados
    // Relaciones adicionales
    // Accessors/Mutators
    // etc.
}
