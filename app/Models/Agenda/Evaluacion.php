<?php

namespace App\Models\Agenda;

use App\Models\Base\Agenda\BaseEvaluacion;
use App\Traits\BloqueablePorCursoCerrado;
use Illuminate\Support\Facades\DB;

/**
 * Modelo Evaluacion
 * 
 * Extiende de BaseEvaluacion (auto-generado)
 * Agrega aquí tus personalizaciones, relaciones adicionales, etc.
 */
class Evaluacion extends BaseEvaluacion
{
    use BloqueablePorCursoCerrado;

    protected function resolverIdCursoParaBloqueo(bool $usarOriginal = false): ?int
    {
        $idAgenda = $this->valorAtributoBloqueo('id_agenda', $usarOriginal);
        if (!is_numeric($idAgenda)) {
            return null;
        }

        $idCurso = DB::table('agenda.agenda as ag')
            ->join('agenda.actividad_asignada_grupo as g', 'g.id_actividad_asignada_grupo', '=', 'ag.id_actividad_asignada_grupo')
            ->join('agenda.actividad as a', 'a.id_actividad', '=', 'g.id_actividad')
            ->join('curso.componente as c', 'c.id_componente', '=', 'a.id_componente')
            ->where('ag.id_agenda', (int) $idAgenda)
            ->value('c.id_curso');

        return is_numeric($idCurso) ? (int) $idCurso : null;
    }
    // Agrega aquí tus métodos personalizados
    // Scopes personalizados
    // Relaciones adicionales
    // Accessors/Mutators
    // etc.
}