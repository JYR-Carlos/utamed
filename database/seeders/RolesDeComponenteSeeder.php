<?php

namespace Database\Seeders;

use App\Services\CursoService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Da a cada docente de componente sembrado el rol que le corresponde:
 * «Docente Componente» si es titular del componente y «Docente Componente
 * Colegiado» si no.
 *
 * Desde la migración 25 las actividades, la asistencia y los grupos se abren
 * con esos roles, no con «Docente Titular». La migración hace el backfill de
 * los datos que ya existen, pero al reconstruir la base corre antes de la
 * siembra y no encuentra nada; los seeders de demo crean `docente_componente`
 * sin rol. Este paso los alinea con la misma regla que usa la aplicación
 * (CursoService::asignarRolDocenteComponente), que es idempotente.
 */
class RolesDeComponenteSeeder extends Seeder
{
    public function run(CursoService $cursos): void
    {
        $filas = DB::table('curso.docente_componente as dc')
            ->join('curso.componente as comp', 'comp.id_componente', '=', 'dc.id_componente')
            ->join('curso.curso as c', 'c.id_curso', '=', 'comp.id_curso')
            ->whereNotNull('comp.id_contexto')
            ->whereNotNull('c.id_contexto')
            ->whereNull('c.fecha_eliminacion')
            // Los titulares primero: el colegiado no degrada a quien ya es titular.
            ->orderByDesc('dc.es_titular')
            ->get([
                'dc.id_docente',
                'dc.es_titular',
                'comp.id_contexto as id_contexto_componente',
                'c.id_contexto as id_contexto_curso',
                'c.id_docente_titular',
            ]);

        foreach ($filas as $fila) {
            $cursos->asignarRolDocenteComponente(
                (int) $fila->id_docente,
                (int) $fila->id_contexto_curso,
                (bool) $fila->es_titular,
                $fila->id_docente_titular !== null ? (int) $fila->id_docente_titular : null,
                (int) $fila->id_contexto_componente,
            );
        }

        $this->command?->info("✓ Roles de componente revisados para {$filas->count()} docentes de componente.");
    }
}
