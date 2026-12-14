<?php

namespace App\Http\Middleware;

use App\Models\Agenda\ActividadAsignadaGrupo;
use App\Models\Agenda\Agenda;
use App\Models\Curso\Curso;
use App\Models\Curso\InscripcionCurso;
use App\Models\Curso\Programa;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Impide cualquier operación de escritura (POST/PUT/PATCH/DELETE) sobre un curso
 * cerrado (estado_interno = CERRADO o estado_acta = FIRMADO_INTRANET).
 *
 * Las lecturas (GET/HEAD/OPTIONS) y las operaciones explícitas de solo lectura
 * sobre el curso origen (copiar curso, replicar syllabus/actividades a otros
 * cursos, marcar mensajes como leídos) siguen permitidas.
 */
class EnsureCursoAbierto
{
    /**
     * Rutas de escritura cuyo `{curso}` actúa solo como fuente de lectura o
     * cambia únicamente el estado de lectura del usuario actual.
     *
     * @var array<int, string>
     */
    private const RUTAS_EXENTAS = [
        'admin.cursos.copiar',
        'admin.cursos.syllabus.replicar',
        'admin.cursos.acta.verificarEstado',
        'docente.cursos.actividades.copiar',
        'docente.cursos.acta.verificarEstado',
        'estudiante.actividades.agenda.marcarLeida',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        if (in_array($request->method(), ['GET', 'HEAD', 'OPTIONS'], true)) {
            return $next($request);
        }

        $routeName = $request->route()?->getName();
        if ($routeName !== null && in_array($routeName, self::RUTAS_EXENTAS, true)) {
            return $next($request);
        }

        $curso = $this->resolverCurso($request);
        if ($curso !== null) {
            $curso->asegurarAbierto();
        }

        return $next($request);
    }

    private function resolverCurso(Request $request): ?Curso
    {
        $route = $request->route();
        if (!$route) {
            return null;
        }

        // 1. Parámetro directo {curso}
        $cursoParam = $route->parameter('curso');
        if ($cursoParam instanceof Curso) {
            return $cursoParam;
        }
        if (is_numeric($cursoParam)) {
            return Curso::find((int) $cursoParam);
        }

        // 2. Parámetro {inscripcionCurso} o {inscripciones_curso}
        foreach (['inscripcionCurso', 'inscripciones_curso'] as $key) {
            $insc = $route->parameter($key);
            if ($insc instanceof InscripcionCurso) {
                return $insc->curso;
            }
            if (is_numeric($insc)) {
                return InscripcionCurso::with('curso')->find((int) $insc)?->curso;
            }
        }

        // 3. Parámetro {actividadAsignadaGrupo} (entregas / agenda de estudiante)
        $grupoParam = $route->parameter('actividadAsignadaGrupo');
        if ($grupoParam instanceof ActividadAsignadaGrupo) {
            return $grupoParam->actividad?->componente?->curso;
        }
        if (is_numeric($grupoParam)) {
            return ActividadAsignadaGrupo::with('actividad.componente.curso')
                ->find((int) $grupoParam)
                ?->actividad?->componente?->curso;
        }

        // 4. Parámetro {registroAgenda} (adjuntos en agenda de estudiante)
        $agendaParam = $route->parameter('registroAgenda');
        if ($agendaParam instanceof Agenda) {
            return $agendaParam->actividadAsignadaGrupo?->actividad?->componente?->curso;
        }
        if (is_numeric($agendaParam)) {
            return Agenda::with('actividadAsignadaGrupo.actividad.componente.curso')
                ->find((int) $agendaParam)
                ?->actividadAsignadaGrupo?->actividad?->componente?->curso;
        }

        // 5. Parámetro {programaId} (aprobación/rechazo Jefe de Carrera)
        $programaId = $route->parameter('programaId');
        if (is_numeric($programaId)) {
            return Programa::with('curso')->find((int) $programaId)?->curso;
        }

        // 6. Body `id_curso` (ej. inscripciones_cursos.store / inscripciones_cursos.bulk)
        $idCursoBody = $request->input('id_curso');
        if (is_numeric($idCursoBody)) {
            return Curso::find((int) $idCursoBody);
        }

        return null;
    }
}
