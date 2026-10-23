<?php

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind a different classes or traits.
|
*/

pest()->extend(Tests\TestCase::class)
    ->in('Feature');

// Unit tests don't need database
pest()->extend(Tests\TestCase::class)
    ->in('Unit');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

function something()
{
    // ..
}

// ─── Syllabus (tests/Feature/Syllabus) ──────────────────────────────────────

/**
 * @return object{id_curso:int, id_usuario:int, asignatura:string}|null
 */
function fixtureTitularSinPrograma(): ?object
{
    return \Illuminate\Support\Facades\DB::selectOne("
        SELECT c.id_curso, d.id_usuario, a.nombre AS asignatura
        FROM curso.curso c
        JOIN usuario.docente d ON d.id_docente = c.id_docente_titular
        JOIN administrativo.asignacion_plan ap ON ap.id_asignacion_plan = c.id_asignacion_plan
        JOIN administrativo.asignatura a ON a.id_asignatura = ap.id_asignatura
        WHERE c.es_plantilla = false AND c.fecha_eliminacion IS NULL
          AND NOT EXISTS (SELECT 1 FROM curso.programa p WHERE p.id_curso = c.id_curso)
          AND EXISTS (
                SELECT 1 FROM usuario.usuario_rol_asignacion ura
                JOIN usuario.rol r ON r.id_rol = ura.id_rol
                WHERE ura.id_usuario = d.id_usuario AND ura.id_contexto = c.id_contexto
                  AND r.nombre = 'Docente Titular'
                  AND ura.esta_activo AND NOT ura.fue_eliminado
          )
        ORDER BY c.id_curso
        LIMIT 1
    ");
}

/**
 * Secciones mínimas que acepta `SyllabusRules` para cada tipo.
 *
 * @return array<string, array{contenido: array<string, mixed>}>
 */
function seccionesMinimas(string $tipo, string $asignatura): array
{
    $secciones = [
        'I' => ['contenido' => [
            'nombre_asignatura' => $asignatura,
            'codigo' => 'FIX11',
            'creditos_sct' => 5,
            'horas' => ['catedra' => 2, 'taller' => 2, 'laboratorio' => 0],
            'categoria' => 'Obligatorio',
        ]],
        'II' => ['contenido' => ['texto' => 'Presentación a medio escribir']],
        'VI' => ['contenido' => ['unidades' => []]],
        'VIII' => ['contenido' => ['bibliografias' => []]],
    ];

    if ($tipo === 'BASICO') {
        return $secciones + ['VII' => ['contenido' => ['actividades' => []]]];
    }

    return $secciones + [
        'IV' => ['contenido' => [
            'competencias_especificas' => [['titulo' => 'Competencia específica']],
            'competencias_genericas' => [['titulo' => 'Competencia genérica']],
        ]],
        'V' => ['contenido' => ['items' => [['titulo' => 'Diagnóstico inicial']]]],
        'VII' => ['contenido' => [
            'resultados_aprendizaje' => ['titulo' => 'Resultados', 'items' => [['resultado' => 'RA1']]],
            'metodologia' => ['titulo' => 'Metodología', 'tipo_estrategia' => 'Aprendizaje basado en proyectos'],
            'evaluacion' => ['titulo' => 'Evaluación', 'tipo_evaluacion' => 'Formativa y sumativa'],
        ]],
        'IX' => ['contenido' => [
            'descripcion' => 'Aspectos administrativos',
            'ponderacion_optativa' => ['porcentaje' => 0],
            'tabla_componentes' => [['componente' => 'Cátedra', 'porcentaje' => 100, 'genera_acta' => true]],
        ]],
    ];
}

function programaVigente(int $idCurso): ?\App\Models\Curso\Programa
{
    return \App\Models\Curso\Programa::where('id_curso', $idCurso)->where('es_actual', true)->first();
}
