<?php

/**
 * Auditoría de solo lectura del estado de permisos y roles RelBAC en BD.
 *
 * Diseñado para ejecutarse en producción (o sobre un dump local) antes y
 * después de activar las migraciones 24 a 26 y las Fases 1 y 2 del plan de
 * permisos (ver produccion/RUNBOOK_BLOQUE_PERMISOS.md).
 * NO realiza ninguna escritura ni modificación en la base de datos.
 *
 * El reporte trae nombres de usuario: no lo subas al repositorio.
 *
 * Formas de ejecución:
 *   1) Con Tinker (una línea):
 *      php artisan tinker --execute="require 'scripts/auditar_permisos_prod.php';"
 *
 *   2) Dentro de una sesión interactiva de Tinker:
 *      require 'scripts/auditar_permisos_prod.php';
 *
 *   3) Directo con PHP (sin abrir Tinker):
 *      php scripts/auditar_permisos_prod.php
 *
 *   4) Guardando el reporte a un archivo para compartirlo:
 *      php artisan tinker --execute="require 'scripts/auditar_permisos_prod.php';" > storage/logs/auditoria_permisos.txt
 */

if (!function_exists('app') || !app()->bound('db')) {
    require_once __DIR__ . '/../vendor/autoload.php';
    $app = require_once __DIR__ . '/../bootstrap/app.php';
    $app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
}

(static function (): void {
    $db = \Illuminate\Support\Facades\DB::class;

    $line = static fn (string $char = '=', int $len = 90): string => str_repeat($char, $len) . "\n";

    $section = static function (string $title) use ($line): void {
        echo "\n" . $line('=');
        echo $title . "\n";
        echo $line('-');
    };

    $toBool = static fn (mixed $val): bool => is_bool($val)
        ? $val
        : in_array(strtolower((string) $val), ['t', 'true', '1'], true);

    $formatVal = static function (mixed $val): string {
        if ($val === null) {
            return 'NULL';
        }
        if (is_bool($val)) {
            return $val ? 'true' : 'false';
        }
        $str = trim((string) $val);
        if (function_exists('mb_strlen')) {
            if (mb_strlen($str) > 55) {
                return mb_substr($str, 0, 52) . '...';
            }
        } elseif (strlen($str) > 55) {
            return substr($str, 0, 52) . '...';
        }
        return $str;
    };

    $strLen = static fn (string $s): int => function_exists('mb_strlen') ? mb_strlen($s) : strlen($s);

    $strPad = static function (string $s, int $width) use ($strLen): string {
        $pad = max(0, $width - $strLen($s));
        return $s . str_repeat(' ', $pad);
    };

    $printTable = static function (array $rows, int $maxRows = 50) use ($formatVal, $strLen, $strPad): void {
        $total = count($rows);
        if ($total === 0) {
            echo "(0 filas)\n";
            return;
        }

        $slice = array_slice($rows, 0, $maxRows);
        $normalized = array_map(static fn ($r): array => (array) $r, $slice);
        $headers = array_keys($normalized[0]);

        $widths = [];
        foreach ($headers as $h) {
            $widths[$h] = $strLen((string) $h);
        }

        $formatted = [];
        foreach ($normalized as $row) {
            $fRow = [];
            foreach ($headers as $h) {
                $val = $formatVal($row[$h] ?? null);
                $fRow[$h] = $val;
                $len = $strLen($val);
                if ($len > $widths[$h]) {
                    $widths[$h] = $len;
                }
            }
            $formatted[] = $fRow;
        }

        $sep = '+';
        foreach ($headers as $h) {
            $sep .= str_repeat('-', $widths[$h] + 2) . '+';
        }

        echo $sep . "\n|";
        foreach ($headers as $h) {
            echo ' ' . $strPad((string) $h, $widths[$h]) . ' |';
        }
        echo "\n" . $sep . "\n";

        foreach ($formatted as $fRow) {
            echo '|';
            foreach ($headers as $h) {
                echo ' ' . $strPad($fRow[$h], $widths[$h]) . ' |';
            }
            echo "\n";
        }
        echo $sep . "\n";

        if ($total > $maxRows) {
            echo sprintf("... mostrando %d de %d filas totales.\n", $maxRows, $total);
        }
    };

    $safeQuery = static function (string $sql, array $bindings = []) use ($db): array {
        try {
            return ['ok' => true, 'rows' => $db::select($sql, $bindings), 'error' => null];
        } catch (\Throwable $e) {
            echo "[ERROR SQL] " . $e->getMessage() . "\n";
            return ['ok' => false, 'rows' => [], 'error' => $e->getMessage()];
        }
    };

    $summary = [];

    // -------------------------------------------------------------------------
    // ENCABEZADO
    // -------------------------------------------------------------------------
    echo "\n" . $line('#');
    echo "AUDITORIA DE PERMISOS Y ROLES RELBAC (SOLO LECTURA)\n";
    echo $line('#');
    echo "Fecha:       " . date('Y-m-d H:i:s T') . "\n";
    echo "APP_ENV:     " . (function_exists('config') ? (string) config('app.env') : 'desconocido') . "\n";
    echo "CACHE_STORE: " . (function_exists('config') ? (string) config('cache.default') : 'desconocido') . "\n";

    $meta = $safeQuery("SELECT current_database() AS db, current_setting('server_version') AS pg_version");
    if ($meta['ok'] && !empty($meta['rows'])) {
        echo "Base datos:  " . $meta['rows'][0]->db . " (PostgreSQL " . $meta['rows'][0]->pg_version . ")\n";
    }

    // -------------------------------------------------------------------------
    // 1. ESTADO DE MIGRACIONES (20+) Y DISTRIBUCION DE ROLES ACTIVOS
    // -------------------------------------------------------------------------
    $section('1. ESTADO DE MIGRACIONES (20+) Y ROLES ACTIVOS POR TIPO DE CONTEXTO');

    $migs = $safeQuery(<<<'SQL'
SELECT id, migration, batch
FROM migrations
WHERE migration LIKE '2%'
ORDER BY id DESC
SQL);
    if ($migs['ok']) {
        $printTable($migs['rows'], 20);
        $migNames = array_map(static fn ($r): string => (string) $r->migration, $migs['rows']);
        $has24 = count(array_filter($migNames, static fn (string $m): bool => str_starts_with($m, '24_'))) > 0;
        $has25 = count(array_filter($migNames, static fn (string $m): bool => str_starts_with($m, '25_'))) > 0;
        $has26 = count(array_filter($migNames, static fn (string $m): bool => str_starts_with($m, '26_'))) > 0;
        echo sprintf("Migracion 24 aplicada: %s | Migracion 25 aplicada: %s | Migracion 26 aplicada: %s\n", $has24 ? 'SI' : 'NO', $has25 ? 'SI' : 'NO', $has26 ? 'SI' : 'NO');
        $summary[] = ['chequeo' => 'Migraciones 24, 25 y 26 aplicadas', 'valor' => ($has24 ? '24:SI' : '24:NO') . ' / ' . ($has25 ? '25:SI' : '25:NO') . ' / ' . ($has26 ? '26:SI' : '26:NO'), 'estado' => ($has24 && $has25 && $has26) ? 'OK' : 'PENDIENTE'];
    }

    echo "\nRoles activos por tipo de contexto:\n";
    $rolesDist = $safeQuery(<<<'SQL'
SELECT r.nombre AS rol,
       tc.categoria AS tipo_contexto,
       COUNT(*) AS asignaciones_activas,
       COUNT(DISTINCT ura.id_usuario) AS usuarios
FROM usuario.usuario_rol_asignacion ura
JOIN usuario.rol r ON r.id_rol = ura.id_rol
JOIN usuario.contexto ctx ON ctx.id_contexto = ura.id_contexto
JOIN usuario.tipo_contexto tc ON tc.id_tipo_contexto = ctx.id_tipo_contexto
WHERE ura.esta_activo = true
  AND COALESCE(ura.fue_eliminado, false) = false
  AND ura.fecha_fin_real IS NULL
GROUP BY r.nombre, tc.categoria
ORDER BY r.nombre, tc.categoria
SQL);
    if ($rolesDist['ok']) {
        $printTable($rolesDist['rows'], 100);
    }

    // El validador hereda los permisos del contexto global en todos los cursos,
    // pero AccesoPortalDocente no lista cursos desde ese contexto: quien tenga un
    // rol docente global entra, califica y gestiona cualquier curso por URL sin
    // que ningún listado lo muestre. Aquí se identifica a esas personas.
    echo "\n1b) Quien tiene roles en contexto global (todos menos SuperAdmin):\n";
    $rolesGlobales = $safeQuery(<<<'SQL'
SELECT ura.id_ura,
       r.nombre AS rol,
       u.id_usuario,
       u.username,
       TRIM(CONCAT(u.nombre1, ' ', u.apellido1)) AS nombre,
       (d.id_docente IS NOT NULL) AS tiene_ficha_docente,
       (SELECT COUNT(*)
          FROM curso.curso c
         WHERE c.id_docente_titular = d.id_docente
           AND c.fecha_eliminacion IS NULL) AS cursos_como_titular,
       asig.username AS asignado_por,
       ura.fecha_creacion,
       ura.fecha_fin_planificada
FROM usuario.usuario_rol_asignacion ura
JOIN usuario.rol r ON r.id_rol = ura.id_rol
JOIN usuario.usuario u ON u.id_usuario = ura.id_usuario
JOIN usuario.contexto ctx ON ctx.id_contexto = ura.id_contexto
JOIN usuario.tipo_contexto tc ON tc.id_tipo_contexto = ctx.id_tipo_contexto
LEFT JOIN usuario.docente d ON d.id_usuario = ura.id_usuario
LEFT JOIN usuario.usuario asig ON asig.id_usuario = ura.asignado_por
WHERE tc.categoria = 'global'
  AND r.nombre <> 'SuperAdmin'
  AND ura.esta_activo = true
  AND COALESCE(ura.fue_eliminado, false) = false
  AND ura.fecha_fin_real IS NULL
ORDER BY r.nombre, u.username
SQL);
    if ($rolesGlobales['ok']) {
        $printTable($rolesGlobales['rows'], 50);
        $dtGlobal = count(array_filter(
            $rolesGlobales['rows'],
            static fn ($r): bool => in_array($r->rol, ['Docente Titular', 'Docente Titular Restringido'], true),
        ));
        echo "Asignaciones de Docente Titular en contexto global: {$dtGlobal}\n";
        $summary[] = ['chequeo' => 'Docente Titular en contexto global', 'valor' => (string) $dtGlobal, 'estado' => $dtGlobal === 0 ? 'OK' : 'BLOQUEANTE'];
    }

    echo "\n1c) Quien tiene permisos especiales (UPE) activos en contexto global:\n";
    $upeGlobales = $safeQuery(<<<'SQL'
SELECT upe.id_upe,
       p.slug,
       upe.esta_permitido,
       u.id_usuario,
       u.username,
       TRIM(CONCAT(u.nombre1, ' ', u.apellido1)) AS nombre,
       (d.id_docente IS NOT NULL) AS tiene_ficha_docente,
       crea.username AS creado_por,
       upe.fecha_creacion,
       upe.fecha_fin_planificada
FROM usuario.usuario_permiso_especial upe
JOIN usuario.permiso p ON p.id_permiso = upe.id_permiso
JOIN usuario.usuario u ON u.id_usuario = upe.id_usuario
JOIN usuario.contexto ctx ON ctx.id_contexto = upe.id_contexto
JOIN usuario.tipo_contexto tc ON tc.id_tipo_contexto = ctx.id_tipo_contexto
LEFT JOIN usuario.docente d ON d.id_usuario = upe.id_usuario
LEFT JOIN usuario.usuario crea ON crea.id_usuario = upe.creado_por
WHERE tc.categoria = 'global'
  AND upe.esta_activo = true
  AND COALESCE(upe.fue_borrado, false) = false
  AND upe.fecha_fin_real IS NULL
  AND upe.fecha_inicio_planificada <= NOW()
  AND upe.fecha_fin_planificada >= NOW()
ORDER BY p.slug, u.username
SQL);
    if ($upeGlobales['ok']) {
        $printTable($upeGlobales['rows'], 50);
    }

    // -------------------------------------------------------------------------
    // 2. IMPACTO DE ELIMINAR 'Docente Titular Restringido' (MIGRACION 25)
    // -------------------------------------------------------------------------
    $section("2. USUARIOS CON 'Docente Titular Restringido' ACTIVO (SUBIRIAN A DOCENTE TITULAR)");

    $restringidos = $safeQuery(<<<'SQL'
SELECT u.id_usuario,
       u.username,
       c.id_curso,
       c.cod_curso,
       c.nombre AS curso,
       tc.categoria AS tipo_contexto
FROM usuario.usuario_rol_asignacion ura
JOIN usuario.rol r ON r.id_rol = ura.id_rol
JOIN usuario.usuario u ON u.id_usuario = ura.id_usuario
JOIN usuario.contexto ctx ON ctx.id_contexto = ura.id_contexto
JOIN usuario.tipo_contexto tc ON tc.id_tipo_contexto = ctx.id_tipo_contexto
LEFT JOIN curso.curso c ON c.id_contexto = ura.id_contexto
WHERE r.nombre = 'Docente Titular Restringido'
  AND ura.esta_activo = true
  AND COALESCE(ura.fue_eliminado, false) = false
  AND ura.fecha_fin_real IS NULL
ORDER BY c.cod_curso, u.username
SQL);
    if ($restringidos['ok']) {
        $cnt = count($restringidos['rows']);
        echo "Total asignaciones activas con Docente Titular Restringido: {$cnt}\n";
        $printTable($restringidos['rows'], 50);
        $summary[] = ['chequeo' => 'Asignaciones Docente Titular Restringido', 'valor' => (string) $cnt, 'estado' => $cnt === 0 ? 'OK' : 'ATENCION'];
    }

    // -------------------------------------------------------------------------
    // 3. TITULARES DE CURSO SIN ROL 'Docente Titular' EN CONTEXTO DEL CURSO
    // -------------------------------------------------------------------------
    $section('3. TITULARES DE CURSO (curso.id_docente_titular) SIN ROL EN curso.id_contexto');

    $titularesSinRol = $safeQuery(<<<'SQL'
SELECT c.id_curso,
       c.cod_curso,
       c.nombre AS curso,
       c.id_contexto,
       d.id_docente,
       u.id_usuario,
       u.username
FROM curso.curso c
JOIN usuario.docente d ON d.id_docente = c.id_docente_titular
JOIN usuario.usuario u ON u.id_usuario = d.id_usuario
WHERE c.fecha_eliminacion IS NULL
  AND c.id_docente_titular IS NOT NULL
  AND NOT EXISTS (
      SELECT 1
      FROM usuario.usuario_rol_asignacion ura
      JOIN usuario.rol r ON r.id_rol = ura.id_rol
      WHERE ura.id_usuario = d.id_usuario
        AND ura.id_contexto = c.id_contexto
        AND r.nombre IN ('Docente Titular', 'Docente Titular Restringido')
        AND ura.esta_activo = true
        AND COALESCE(ura.fue_eliminado, false) = false
        AND ura.fecha_fin_real IS NULL
  )
ORDER BY c.id_curso DESC
SQL);
    if ($titularesSinRol['ok']) {
        $cnt = count($titularesSinRol['rows']);
        echo "Total cursos activos cuyo titular NO tiene rol Docente Titular en el contexto del curso: {$cnt}\n";
        $printTable($titularesSinRol['rows'], 50);
        $summary[] = ['chequeo' => 'Titulares de curso sin rol en contexto', 'valor' => (string) $cnt, 'estado' => $cnt === 0 ? 'OK' : 'REVISAR'];
    }

    // -------------------------------------------------------------------------
    // 4. DESFASE EN COMPONENTES (docente_componente vs usuario_rol_asignacion)
    // -------------------------------------------------------------------------
    $section('4. DESFASE EN COMPONENTES (BACKFILL MIGRACIONES 24 Y 25)');

    echo "4a) Docentes en curso.docente_componente SIN su rol esperado en comp.id_contexto:\n";
    $compSinRol = $safeQuery(<<<'SQL'
SELECT dc.es_titular,
       CASE WHEN dc.es_titular THEN 'Docente Componente' ELSE 'Docente Componente Colegiado' END AS rol_esperado,
       COUNT(*) AS filas_sin_rol,
       COUNT(DISTINCT d.id_usuario) AS usuarios_afectados
FROM curso.docente_componente dc
JOIN usuario.docente d ON d.id_docente = dc.id_docente
JOIN curso.componente comp ON comp.id_componente = dc.id_componente
JOIN curso.curso c ON c.id_curso = comp.id_curso
WHERE c.fecha_eliminacion IS NULL
  AND comp.id_contexto IS NOT NULL
  AND NOT EXISTS (
      SELECT 1
      FROM usuario.usuario_rol_asignacion ura
      JOIN usuario.rol r ON r.id_rol = ura.id_rol
      WHERE ura.id_usuario = d.id_usuario
        AND ura.id_contexto = comp.id_contexto
        AND ura.esta_activo = true
        AND COALESCE(ura.fue_eliminado, false) = false
        AND ura.fecha_fin_real IS NULL
        AND r.nombre = CASE WHEN dc.es_titular
                            THEN 'Docente Componente'
                            ELSE 'Docente Componente Colegiado' END
  )
GROUP BY dc.es_titular
ORDER BY dc.es_titular DESC
SQL);
    if ($compSinRol['ok']) {
        $printTable($compSinRol['rows'], 20);
        $totalSinRol = array_sum(array_map(static fn ($r): int => (int) $r->filas_sin_rol, $compSinRol['rows']));
        $summary[] = ['chequeo' => 'docente_componente sin rol en contexto', 'valor' => (string) $totalSinRol, 'estado' => $totalSinRol === 0 ? 'OK' : 'ATENCION'];
    }

    echo "\n4b) Roles de componente asignados FUERA de contexto 'componente' (ej. global o curso):\n";
    $compMalUbicado = $safeQuery(<<<'SQL'
SELECT r.nombre AS rol,
       tc.categoria AS contexto_erroneo,
       COUNT(*) AS total,
       COUNT(DISTINCT ura.id_usuario) AS usuarios
FROM usuario.usuario_rol_asignacion ura
JOIN usuario.rol r ON r.id_rol = ura.id_rol
JOIN usuario.contexto ctx ON ctx.id_contexto = ura.id_contexto
JOIN usuario.tipo_contexto tc ON tc.id_tipo_contexto = ctx.id_tipo_contexto
WHERE r.nombre IN ('Docente Componente', 'Docente Componente Colegiado')
  AND tc.categoria <> 'componente'
  AND ura.esta_activo = true
  AND COALESCE(ura.fue_eliminado, false) = false
  AND ura.fecha_fin_real IS NULL
GROUP BY r.nombre, tc.categoria
ORDER BY total DESC
SQL);
    if ($compMalUbicado['ok']) {
        $printTable($compMalUbicado['rows'], 20);
        $totalMal = array_sum(array_map(static fn ($r): int => (int) $r->total, $compMalUbicado['rows']));
        $summary[] = ['chequeo' => 'Roles componente fuera de ctx componente', 'valor' => (string) $totalMal, 'estado' => $totalMal === 0 ? 'OK' : 'ATENCION'];
    }

    // -------------------------------------------------------------------------
    // 5. PERMISOS ESPECIALES (usuario_permiso_especial) ACTIVOS
    // -------------------------------------------------------------------------
    $section('5. PERMISOS ESPECIALES (UPE) ACTIVOS: ALLOW/DENY, SLUGS MUERTOS Y NO DOCENTES');

    $upes = $safeQuery(<<<'SQL'
SELECT p.slug,
       tc.categoria AS tipo_contexto,
       upe.esta_permitido,
       upe.puede_delegar,
       (p.slug IN (
           'cursos:eliminar', 'cursos/inscripciones:ver', 'componentes:editar',
           'componentes/inscripciones:ver', 'actividades:crear_plantilla',
           'actividades:subir_entregas', 'cursos/unidades:ver', 'cursos/unidades:crear',
           'cursos/unidades:crear_plantilla', 'cursos/unidades:editar', 'cursos/unidades:eliminar'
       )) AS es_muerto,
       COUNT(*) AS total,
       COUNT(*) FILTER (WHERE d.id_docente IS NULL) AS sin_ficha_docente
FROM usuario.usuario_permiso_especial upe
JOIN usuario.permiso p ON p.id_permiso = upe.id_permiso
JOIN usuario.contexto ctx ON ctx.id_contexto = upe.id_contexto
JOIN usuario.tipo_contexto tc ON tc.id_tipo_contexto = ctx.id_tipo_contexto
LEFT JOIN usuario.docente d ON d.id_usuario = upe.id_usuario
WHERE upe.esta_activo = true
  AND COALESCE(upe.fue_borrado, false) = false
  AND upe.fecha_fin_real IS NULL
  AND upe.fecha_inicio_planificada <= NOW()
  AND upe.fecha_fin_planificada >= NOW()
GROUP BY p.slug, tc.categoria, upe.esta_permitido, upe.puede_delegar
ORDER BY es_muerto DESC, total DESC, p.slug
SQL);
    if ($upes['ok']) {
        $printTable($upes['rows'], 100);
        $totalUpe = array_sum(array_map(static fn ($r): int => (int) $r->total, $upes['rows']));
        $totalMuertos = array_sum(array_map(static fn ($r): int => $toBool($r->es_muerto) ? (int) $r->total : 0, $upes['rows']));
        $totalNoDoc = array_sum(array_map(static fn ($r): int => (int) $r->sin_ficha_docente, $upes['rows']));
        $summary[] = ['chequeo' => 'UPE activos totales (muertos / no-docente)', 'valor' => "{$totalUpe} ({$totalMuertos} / {$totalNoDoc})", 'estado' => $totalMuertos === 0 ? 'OK' : 'REVISAR'];
    }

    // -------------------------------------------------------------------------
    // 6. CASOS SENSIBLES PARA FASE 1.1
    // -------------------------------------------------------------------------
    $section('6. CASOS SENSIBLES PARA FASE 1.1 (NOTAS, FUGA ENTRE CURSOS Y UPE EXTERNOS)');

    echo "6a) Usuarios con UPE 'actividades/grupos:editar' SIN 'actividades:evaluar' en el mismo contexto:\n";
    $gruposSinEvaluar = $safeQuery(<<<'SQL'
SELECT u.id_usuario,
       u.username,
       upe.id_contexto,
       ctx.contexto_display
FROM usuario.usuario_permiso_especial upe
JOIN usuario.permiso p ON p.id_permiso = upe.id_permiso
JOIN usuario.usuario u ON u.id_usuario = upe.id_usuario
JOIN usuario.contexto ctx ON ctx.id_contexto = upe.id_contexto
WHERE p.slug = 'actividades/grupos:editar'
  AND upe.esta_activo = true
  AND COALESCE(upe.fue_borrado, false) = false
  AND upe.fecha_fin_real IS NULL
  AND COALESCE(upe.esta_permitido, true) = true
  AND NOT EXISTS (
      SELECT 1
      FROM usuario.usuario_permiso_especial upe2
      JOIN usuario.permiso p2 ON p2.id_permiso = upe2.id_permiso
      WHERE upe2.id_usuario = upe.id_usuario
        AND upe2.id_contexto = upe.id_contexto
        AND p2.slug = 'actividades:evaluar'
        AND upe2.esta_activo = true
        AND COALESCE(upe2.fue_borrado, false) = false
        AND upe2.fecha_fin_real IS NULL
        AND COALESCE(upe2.esta_permitido, true) = true
  )
SQL);
    if ($gruposSinEvaluar['ok']) {
        $cnt = count($gruposSinEvaluar['rows']);
        $printTable($gruposSinEvaluar['rows'], 30);
        $summary[] = ['chequeo' => 'UPE grupos:editar sin evaluar', 'valor' => (string) $cnt, 'estado' => $cnt === 0 ? 'OK' : 'REVISAR'];
    }

    echo "\n6b) Docentes titulares en un curso y no-titulares en otro (expuestos al bug getDelegablePermissions):\n";
    $fugaDeleg = $safeQuery(<<<'SQL'
SELECT u.id_usuario,
       u.username,
       COUNT(DISTINCT CASE WHEN r.nombre = 'Docente Titular' THEN ura.id_contexto END) AS cursos_titular,
       COUNT(DISTINCT CASE WHEN r.nombre IN ('Docente Componente', 'Docente Componente Colegiado') THEN ura.id_contexto END) AS comps_no_titular
FROM usuario.usuario_rol_asignacion ura
JOIN usuario.rol r ON r.id_rol = ura.id_rol
JOIN usuario.usuario u ON u.id_usuario = ura.id_usuario
WHERE ura.esta_activo = true
  AND COALESCE(ura.fue_eliminado, false) = false
  AND ura.fecha_fin_real IS NULL
GROUP BY u.id_usuario, u.username
HAVING COUNT(DISTINCT CASE WHEN r.nombre = 'Docente Titular' THEN ura.id_contexto END) > 0
   AND COUNT(DISTINCT CASE WHEN r.nombre IN ('Docente Componente', 'Docente Componente Colegiado') THEN ura.id_contexto END) > 0
ORDER BY comps_no_titular DESC, cursos_titular DESC
SQL);
    if ($fugaDeleg['ok']) {
        $cnt = count($fugaDeleg['rows']);
        echo "Total docentes en esta situacion: {$cnt}\n";
        $printTable($fugaDeleg['rows'], 25);
        $summary[] = ['chequeo' => 'Docentes con doble rol (fuga delegabilidad)', 'valor' => (string) $cnt, 'estado' => $cnt === 0 ? 'OK' : 'ATENCION'];
    }

    echo "\n6c) UPE activos en curso/componente para usuarios SIN vinculacion de equipo ni rol en ese curso:\n";
    $upeExternos = $safeQuery(<<<'SQL'
SELECT u.id_usuario,
       u.username,
       p.slug,
       tc.categoria AS tipo_contexto,
       COALESCE(c1.cod_curso, c2.cod_curso) AS cod_curso,
       upe.esta_permitido
FROM usuario.usuario_permiso_especial upe
JOIN usuario.permiso p ON p.id_permiso = upe.id_permiso
JOIN usuario.usuario u ON u.id_usuario = upe.id_usuario
JOIN usuario.contexto ctx ON ctx.id_contexto = upe.id_contexto
JOIN usuario.tipo_contexto tc ON tc.id_tipo_contexto = ctx.id_tipo_contexto
LEFT JOIN curso.curso c1 ON tc.categoria = 'curso' AND c1.id_contexto = upe.id_contexto
LEFT JOIN curso.componente comp ON tc.categoria = 'componente' AND comp.id_contexto = upe.id_contexto
LEFT JOIN curso.curso c2 ON c2.id_curso = comp.id_curso
LEFT JOIN usuario.docente d ON d.id_usuario = upe.id_usuario
WHERE tc.categoria IN ('curso', 'componente')
  AND COALESCE(c1.id_curso, c2.id_curso) IS NOT NULL
  AND COALESCE(c1.fecha_eliminacion, c2.fecha_eliminacion) IS NULL
  AND upe.esta_activo = true
  AND COALESCE(upe.fue_borrado, false) = false
  AND upe.fecha_fin_real IS NULL
  AND (d.id_docente IS NULL OR d.id_docente IS DISTINCT FROM COALESCE(c1.id_docente_titular, c2.id_docente_titular))
  AND NOT EXISTS (
      SELECT 1
      FROM curso.docente_componente dc
      JOIN curso.componente comp_m ON comp_m.id_componente = dc.id_componente
      WHERE comp_m.id_curso = COALESCE(c1.id_curso, c2.id_curso)
        AND dc.id_docente = d.id_docente
  )
  AND NOT EXISTS (
      SELECT 1
      FROM usuario.usuario_rol_asignacion ura
      WHERE ura.id_usuario = upe.id_usuario
        AND ura.esta_activo = true
        AND COALESCE(ura.fue_eliminado, false) = false
        AND ura.fecha_fin_real IS NULL
        AND (
            ura.id_contexto = COALESCE(c1.id_contexto, c2.id_contexto)
            OR ura.id_contexto IN (
                SELECT comp_r.id_contexto
                FROM curso.componente comp_r
                WHERE comp_r.id_curso = COALESCE(c1.id_curso, c2.id_curso)
                  AND comp_r.id_contexto IS NOT NULL
            )
        )
  )
ORDER BY cod_curso, u.username, p.slug
SQL);
    if ($upeExternos['ok']) {
        $cnt = count($upeExternos['rows']);
        echo "Total UPE otorgados a usuarios externos al curso: {$cnt}\n";
        $printTable($upeExternos['rows'], 30);
        $summary[] = ['chequeo' => 'UPE activos a usuarios fuera del curso', 'valor' => (string) $cnt, 'estado' => $cnt === 0 ? 'OK' : 'REVISAR'];
    }

    // -------------------------------------------------------------------------
    // 7. CURSOS Y COMPONENTES SIN id_contexto
    // -------------------------------------------------------------------------
    $section('7. CURSOS Y COMPONENTES ACTIVOS SIN id_contexto (INVISIBLES PARA RELBAC)');

    $sinContexto = $safeQuery(<<<'SQL'
SELECT 'cursos_sin_contexto' AS tipo, COUNT(*) AS total
FROM curso.curso
WHERE fecha_eliminacion IS NULL AND id_contexto IS NULL
UNION ALL
SELECT 'componentes_sin_contexto' AS tipo, COUNT(*) AS total
FROM curso.componente comp
JOIN curso.curso c ON c.id_curso = comp.id_curso
WHERE c.fecha_eliminacion IS NULL AND comp.id_contexto IS NULL
SQL);
    if ($sinContexto['ok']) {
        $printTable($sinContexto['rows'], 10);
        $totalSinCtx = array_sum(array_map(static fn ($r): int => (int) $r->total, $sinContexto['rows']));
        $summary[] = ['chequeo' => 'Cursos/componentes activos sin id_contexto', 'valor' => (string) $totalSinCtx, 'estado' => $totalSinCtx === 0 ? 'OK' : 'REVISAR'];
    }

    // -------------------------------------------------------------------------
    // 8. DRIFT CONFIG VS BD (SI RolesPermissionsConfigSyncService EXISTE)
    // -------------------------------------------------------------------------
    $section('8. DIFERENCIAS ENTRE scripts/*_config.php Y BD (auditDatabaseDrift)');

    $syncClass = \App\Services\Authorization\RolesPermissionsConfigSyncService::class;
    if (class_exists($syncClass)) {
        try {
            $drift = app($syncClass)->auditDatabaseDrift();
            echo "Sincronizado (in_sync): " . ($drift['in_sync'] ? 'SI' : 'NO') . "\n";
            echo "Tipos de contexto faltantes: " . count($drift['missing_context_types']) . "\n";
            echo "Permisos faltantes en BD:    " . count($drift['missing_permissions']) . "\n";
            echo "Roles faltantes en BD:       " . count($drift['missing_roles']) . "\n";
            echo "Roles con diferencias:       " . count($drift['roles_diff']) . "\n";
            if (!empty($drift['roles_diff'])) {
                $diffRows = [];
                foreach ($drift['roles_diff'] as $roleName => $diff) {
                    $diffRows[] = [
                        'rol'                    => $roleName,
                        'faltan_en_bd'           => count($diff['missing_in_db']),
                        'sobran_en_bd'           => count($diff['extra_in_db']),
                        'delegabilidad_distinta' => count($diff['delegabilidad_mismatch']),
                    ];
                }
                $printTable($diffRows, 30);
            }
            $summary[] = ['chequeo' => 'Drift config vs BD (sync service)', 'valor' => $drift['in_sync'] ? 'EN SINCRONIA' : 'CON DIFERENCIAS', 'estado' => $drift['in_sync'] ? 'OK' : 'ATENCION'];
        } catch (\Throwable $e) {
            echo "[ERROR] auditDatabaseDrift fallo: " . $e->getMessage() . "\n";
        }
    } else {
        echo "Omitido: RolesPermissionsConfigSyncService no existe en esta rama (esperado en produccion tras revert 5a589bea).\n";
        $summary[] = ['chequeo' => 'Drift config vs BD (sync service)', 'valor' => 'no disponible en rama', 'estado' => 'INFO'];
    }

    // -------------------------------------------------------------------------
    // RESUMEN EJECUTIVO
    // -------------------------------------------------------------------------
    $section('RESUMEN EJECUTIVO');
    $printTable($summary, 30);
    echo "\nFin de la auditoria (0 escrituras realizadas).\n";
})();
