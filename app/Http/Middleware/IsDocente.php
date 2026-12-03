<?php

namespace App\Http\Middleware;

use App\Services\Authorization\PermissionValidator;
use App\Services\Docente\AccesoPortalDocente;
use App\Support\Permissions;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Puerta del portal docente.
 *
 * Entra quien tiene algún curso con el que trabajar ahí
 * ({@see AccesoPortalDocente::idsCursos()}): el titular, el docente de
 * componente y, desde la Fase 2 de permisos, también quien recibió un permiso
 * de gestión en un curso aunque no tenga ficha `usuario.docente` (un ayudante
 * con su rol, un alumno o un docente a quien se lo delegaron). Los cursos en
 * los que la persona está inscrita como alumno no cuentan.
 *
 * El docente con ficha y permisos de docencia entra aunque no tenga cursos
 * (entre semestres, jefatura de carrera). Quien tiene permisos de docencia y
 * un rol docente pero ni ficha ni cursos va al panel de perfil incompleto.
 */
class IsDocente
{
    public function handle(Request $request, Closure $next): Response
    {
        /** @var \App\Models\Usuario\Usuario|null $user */
        $user = Auth::user();

        if (!$user) {
            return redirect('/login');
        }

        $validator = app(PermissionValidator::class);
        if ($validator->isSuperAdmin($user)) {
            return $next($request);
        }

        if (app(AccesoPortalDocente::class)->tieneCursos($user)) {
            return $next($request);
        }

        $tienePermisoDocente = !empty($validator->getContextsFromPermission($user, Permissions::CURSOS_VER))
            || !empty($validator->getContextsFromPermission($user, Permissions::COMPONENTES_VER))
            || !empty($validator->getContextsFromPermission($user, Permissions::ACTIVIDADES_VER));

        if (!$tienePermisoDocente) {
            return redirect('/dashboard')->with('error', 'No tienes permisos para acceder a esta sección. Acceso restringido a docentes.');
        }

        if (!$user->docente) {
            return redirect()->route('docente.perfil-incompleto');
        }

        return $next($request);
    }
}
