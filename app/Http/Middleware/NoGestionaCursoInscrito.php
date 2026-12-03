<?php

namespace App\Http\Middleware;

use App\Models\Curso\Curso;
use App\Services\Docente\AccesoPortalDocente;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Nadie gestiona un curso en el que está inscrito como alumno.
 *
 * Va en los portales de gestión (docente y ayudante): si la ruta trae un
 * `{curso}` y la persona tiene ahí una inscripción vigente, 403, tenga los
 * permisos que tenga. Así un alumno al que se le delegó algo en otro curso no
 * puede usar el portal docente para calificar el suyo, y una inscripción que
 * llega después de otorgado el permiso también lo apaga.
 *
 * Al otorgar, el mismo criterio lo aplican los modelos de asignación
 * ({@see AccesoPortalDocente::asegurarQueNoEsAlumnoDelCurso()}).
 */
class NoGestionaCursoInscrito
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = Auth::user();
        $curso = $request->route('curso');

        if ($user === null || $curso === null) {
            return $next($request);
        }

        $idCurso = $curso instanceof Curso ? (int) $curso->id_curso : (int) $curso;

        if ($idCurso > 0 && app(AccesoPortalDocente::class)->estaInscrito($user, $idCurso)) {
            Log::channel('seguridad')->warning('Acceso denegado: gestión de un curso en el que la persona es alumna', [
                'evento'     => 'GESTION_CURSO_INSCRITO',
                'id_usuario' => $user->id_usuario,
                'id_curso'   => $idCurso,
                'ruta'       => $request->route()?->getName(),
                'ip'         => $request->ip(),
            ]);

            abort(403, 'No puedes gestionar un curso en el que estás inscrito como alumno.');
        }

        return $next($request);
    }
}
