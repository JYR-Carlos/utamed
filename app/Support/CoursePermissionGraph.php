<?php

namespace App\Support;

/**
 * Qué se puede delegar dentro de un curso y cómo dependen esos permisos entre sí.
 *
 * DELEGABLE_MATRIX es la lista cerrada de la pantalla de delegación (por grupo).
 * Fuera quedan, a propósito, los permisos que no son de docencia o que un
 * colaborador no debería recibir: eliminar el curso, inscribir o retirar
 * alumnos, crear plantillas y subir entregas en nombre del alumno. Las
 * unidades no tienen permiso propio: salen de la Sección VI del syllabus
 * (`cursos/programas/modificar:modulo_6`).
 *
 * La nómina («Estudiantes» en el curso docente) se delega con
 * `componentes/inscripciones:ver`: dado en el curso alcanza a todos sus
 * componentes, y dado en un componente, sólo a ése. `cursos/inscripciones:ver`
 * no hace falta en la matriz: con el otro se cubren los dos niveles.
 *
 * DEPENDENCIES: [ slug_dependiente => [ slugs_prerrequisito_inmediato ] ], sólo
 * entre slugs de la matriz.
 * - Al otorgar: se otorgan también todos los prerrequisitos (upstream).
 * - Al revocar: se revocan en cascada los dependientes que no subsisten sin él (downstream).
 */
final class CoursePermissionGraph
{
    public const DELEGABLE_MATRIX = [
        'Curso' => [
            Permissions::CURSOS_VER->value,
            Permissions::CURSOS_EDITAR->value,
        ],
        'Programas' => [
            Permissions::CURSOS_PROGRAMAS_VER_TODOS->value,
            Permissions::CURSOS_PROGRAMAS_AGREGAR->value,
            Permissions::CURSOS_PROGRAMAS_ELIMINAR->value,
            Permissions::CURSOS_PROGRAMAS_MODIFICAR_MODULO_1->value,
            Permissions::CURSOS_PROGRAMAS_MODIFICAR_MODULO_2->value,
            Permissions::CURSOS_PROGRAMAS_MODIFICAR_MODULO_3->value,
            Permissions::CURSOS_PROGRAMAS_MODIFICAR_MODULO_4->value,
            Permissions::CURSOS_PROGRAMAS_MODIFICAR_MODULO_5->value,
            Permissions::CURSOS_PROGRAMAS_MODIFICAR_MODULO_6->value,
            Permissions::CURSOS_PROGRAMAS_MODIFICAR_MODULO_7->value,
            Permissions::CURSOS_PROGRAMAS_MODIFICAR_MODULO_8->value,
            Permissions::CURSOS_PROGRAMAS_MODIFICAR_MODULO_9->value,
        ],
        'Estudiantes' => [
            Permissions::COMPONENTES_INSCRIPCIONES_VER->value,
        ],
        'Asistencia' => [
            Permissions::COMPONENTES_ASISTENCIA_VER->value,
            Permissions::COMPONENTES_ASISTENCIA_REGISTRAR->value,
            Permissions::COMPONENTES_ASISTENCIA_EDITAR->value,
            Permissions::COMPONENTES_ASISTENCIA_ELIMINAR->value,
        ],
        'Actividades' => [
            Permissions::ACTIVIDADES_VER->value,
            Permissions::ACTIVIDADES_CREAR->value,
            Permissions::ACTIVIDADES_EDITAR->value,
            Permissions::ACTIVIDADES_ELIMINAR->value,
            Permissions::ACTIVIDADES_EVALUAR->value,
            Permissions::ACTIVIDADES_DAR_FEEDBACK->value,
            Permissions::ACTIVIDADES_DESCARGAR_ENTREGAS->value,
            Permissions::ACTIVIDADES_ENVIAR_RECORDATORIOS->value,
        ],
        'Grupos de Actividad' => [
            Permissions::ACTIVIDADES_GRUPOS_VER->value,
            Permissions::ACTIVIDADES_GRUPOS_CREAR->value,
            Permissions::ACTIVIDADES_GRUPOS_EDITAR->value,
            Permissions::ACTIVIDADES_GRUPOS_ELIMINAR->value,
        ],
    ];
    private const DEPENDENCIES = [
        // ── Actividades ───────────────────────────────────────────────────────
        Permissions::ACTIVIDADES_CREAR->value                => [Permissions::ACTIVIDADES_VER->value],
        Permissions::ACTIVIDADES_EDITAR->value               => [Permissions::ACTIVIDADES_VER->value],
        Permissions::ACTIVIDADES_ELIMINAR->value             => [Permissions::ACTIVIDADES_VER->value],
        Permissions::ACTIVIDADES_EVALUAR->value              => [Permissions::ACTIVIDADES_VER->value],
        Permissions::ACTIVIDADES_DAR_FEEDBACK->value         => [Permissions::ACTIVIDADES_EVALUAR->value, Permissions::ACTIVIDADES_VER->value],
        Permissions::ACTIVIDADES_DESCARGAR_ENTREGAS->value   => [Permissions::ACTIVIDADES_VER->value],
        Permissions::ACTIVIDADES_ENVIAR_RECORDATORIOS->value => [Permissions::ACTIVIDADES_VER->value],

        // ── Grupos de Actividad ───────────────────────────────────────────────
        Permissions::ACTIVIDADES_GRUPOS_VER->value           => [Permissions::ACTIVIDADES_VER->value],
        Permissions::ACTIVIDADES_GRUPOS_CREAR->value         => [Permissions::ACTIVIDADES_GRUPOS_VER->value, Permissions::ACTIVIDADES_VER->value],
        Permissions::ACTIVIDADES_GRUPOS_EDITAR->value        => [Permissions::ACTIVIDADES_GRUPOS_VER->value, Permissions::ACTIVIDADES_VER->value],
        Permissions::ACTIVIDADES_GRUPOS_ELIMINAR->value      => [Permissions::ACTIVIDADES_GRUPOS_VER->value, Permissions::ACTIVIDADES_VER->value],

        // ── Programas (Syllabus) ──────────────────────────────────────────────
        Permissions::CURSOS_PROGRAMAS_AGREGAR->value         => [Permissions::CURSOS_PROGRAMAS_VER_TODOS->value],
        Permissions::CURSOS_PROGRAMAS_ELIMINAR->value        => [Permissions::CURSOS_PROGRAMAS_VER_TODOS->value],
        Permissions::CURSOS_PROGRAMAS_MODIFICAR_MODULO_1->value => [Permissions::CURSOS_PROGRAMAS_VER_TODOS->value],
        Permissions::CURSOS_PROGRAMAS_MODIFICAR_MODULO_2->value => [Permissions::CURSOS_PROGRAMAS_VER_TODOS->value],
        Permissions::CURSOS_PROGRAMAS_MODIFICAR_MODULO_3->value => [Permissions::CURSOS_PROGRAMAS_VER_TODOS->value],
        Permissions::CURSOS_PROGRAMAS_MODIFICAR_MODULO_4->value => [Permissions::CURSOS_PROGRAMAS_VER_TODOS->value],
        Permissions::CURSOS_PROGRAMAS_MODIFICAR_MODULO_5->value => [Permissions::CURSOS_PROGRAMAS_VER_TODOS->value],
        Permissions::CURSOS_PROGRAMAS_MODIFICAR_MODULO_6->value => [Permissions::CURSOS_PROGRAMAS_VER_TODOS->value],
        Permissions::CURSOS_PROGRAMAS_MODIFICAR_MODULO_7->value => [Permissions::CURSOS_PROGRAMAS_VER_TODOS->value],
        Permissions::CURSOS_PROGRAMAS_MODIFICAR_MODULO_8->value => [Permissions::CURSOS_PROGRAMAS_VER_TODOS->value],
        Permissions::CURSOS_PROGRAMAS_MODIFICAR_MODULO_9->value => [Permissions::CURSOS_PROGRAMAS_VER_TODOS->value],

        // ── Asistencia ────────────────────────────────────────────────────────
        // (componentes:ver no se delega: lo trae el rol base de quien está en el componente)
        Permissions::COMPONENTES_ASISTENCIA_REGISTRAR->value => [Permissions::COMPONENTES_ASISTENCIA_VER->value],
        Permissions::COMPONENTES_ASISTENCIA_EDITAR->value    => [Permissions::COMPONENTES_ASISTENCIA_VER->value],
        Permissions::COMPONENTES_ASISTENCIA_ELIMINAR->value  => [Permissions::COMPONENTES_ASISTENCIA_EDITAR->value, Permissions::COMPONENTES_ASISTENCIA_VER->value],

        // ── Curso ─────────────────────────────────────────────────────────────
        Permissions::CURSOS_EDITAR->value                    => [Permissions::CURSOS_VER->value],
    ];

    /**
     * Resuelve recursivamente todos los prerrequisitos que deben otorgarse junto a $slugs.
     * Retorna un array único que incluye los slugs originales y todos sus ancestros necesarios.
     *
     * @param string|array<string> $slugs
     * @return array<string>
     */
    public static function resolveRequiredToGrant(string|array $slugs): array
    {
        $input = is_array($slugs) ? $slugs : [$slugs];
        $resolved = [];
        $queue = $input;

        while (!empty($queue)) {
            $current = array_shift($queue);
            if (!in_array($current, $resolved, true)) {
                $resolved[] = $current;
                foreach (self::DEPENDENCIES[$current] ?? [] as $dep) {
                    if (!in_array($dep, $resolved, true)) {
                        $queue[] = $dep;
                    }
                }
            }
        }

        return array_values($resolved);
    }

    /**
     * Resuelve recursivamente todos los dependientes que deben revocarse en cascada si se apagan $slugs.
     * Retorna un array único que incluye los slugs originales y todos los que dependen de ellos.
     *
     * @param string|array<string> $slugs
     * @return array<string>
     */
    public static function resolveCascadeToRevoke(string|array $slugs): array
    {
        $input = is_array($slugs) ? $slugs : [$slugs];
        $toRevoke = $input;

        $changed = true;
        while ($changed) {
            $changed = false;
            foreach (self::DEPENDENCIES as $candidate => $prerequisites) {
                if (in_array($candidate, $toRevoke, true)) {
                    continue;
                }
                foreach ($prerequisites as $prereq) {
                    if (in_array($prereq, $toRevoke, true)) {
                        $toRevoke[] = $candidate;
                        $changed = true;
                        break;
                    }
                }
            }
        }

        return array_values(array_unique($toRevoke));
    }

    /**
     * Todos los slugs de la matriz, en orden.
     *
     * @return string[]
     */
    public static function delegableSlugs(): array
    {
        return array_merge(...array_values(self::DELEGABLE_MATRIX));
    }

    /**
     * Retorna el mapa completo de dependencias para el frontend.
     *
     * @return array<string, array<string>>
     */
    public static function dependencyMap(): array
    {
        return self::DEPENDENCIES;
    }
}
