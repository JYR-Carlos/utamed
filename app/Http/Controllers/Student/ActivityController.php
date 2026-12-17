<?php

namespace App\Http\Controllers\Student;

use App\Enums\DB\TipoActividad;
use App\Enums\DB\TipoMensaje;
use App\Http\Controllers\Controller;
use App\Models\Agenda\Actividad;
use App\Models\Agenda\Agenda;
use App\Models\Agenda\IntegranteGrupo;
use App\Models\Agenda\Rubrica;
use App\Models\Curso\Curso;
use App\Models\Usuario\Estudiante;
use App\Models\Usuario\Usuario;
use App\Services\Agenda\LecturaAgendaService;
use App\Services\Student\ResumenActividadesEstudiante;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;

/**
 * Controlador para que el estudiante vea sus actividades en un curso.
 * 
 * Tablas involucradas:
 * - agenda.actividad: Definición de la actividad (visible, fecha_límite, tipo, etc.)
 * - agenda.actividad_asignada: Grupo asignado (nota grupal, estado)
 * - agenda.asignado_actividad: Nota individual del estudiante
 * - curso.inscripcion_componente: Para saber a qué componentes pertenece el alumno
 * - curso.componente: Componente al que pertenece la actividad
 */
class ActivityController extends Controller
{

    public function show(Curso $curso, Actividad $actividad)
    {
        /** @var Usuario $user */
        $user = Auth::user();

        if (!$user->estudiante) {
            return redirect('/dashboard');
        }

        $estudiante = $user->estudiante;

        // Verificar inscripción al curso
        $inscrito = $estudiante->inscripcionCursos()
            ->where('id_curso', $curso->id_curso)
            ->where('estado_inscripcion', 'INSCRITO')
            ->first();

        if (!$inscrito) {
            abort(403, 'No estás inscrito en este curso.');
        }

        // La actividad debe pertenecer al curso de la URL. Sin este guard, estar
        // inscrito en un curso bastaba para abrir actividades de cursos ajenos y,
        // peor, para que asegurarGrupo() auto-inscribiera al estudiante en ellas.
        $actividad->loadMissing('componente');

        if ($actividad->componente?->id_curso !== $curso->id_curso) {
            abort(404, 'Actividad no encontrada en este curso.');
        }

        if (!$actividad->visible) {
            abort(403, 'Esta actividad no está disponible.');
        }

        $actividad->load(['componente.tipoComponente', 'componente.docenteComponentes.docente.usuario', 'unidad', 'archivo']);

        // Equipo docente del componente de la actividad: a quién le escribe el
        // alumno en la agenda (titular primero, luego colegiados).
        $equipoDocente = ($actividad->componente?->docenteComponentes ?? collect())
            ->filter(fn($dc) => $dc->docente?->usuario !== null)
            ->sortBy(fn($dc) => !$dc->es_titular)
            ->map(fn($dc) => [
                'nombre' => trim("{$dc->docente->usuario->nombre1} {$dc->docente->usuario->apellido1}"),
                'es_titular' => (bool) $dc->es_titular,
            ])
            ->values();

        // Aquí se creaba el grupo individual del estudiante de forma perezosa: un
        // GET que escribía en la base (C-13), y la vía por la que un estudiante
        // acababa inscrito en actividades de cursos ajenos (C-1). Los grupos los
        // crea ahora la escritura —alta de la actividad y de la inscripción—, y
        // `agenda:backfill-grupos-individuales` cubre lo anterior. Si aun así
        // falta, más abajo el grupo queda en null y la vista lo soporta.

        // Buscar el grupo del estudiante para esta actividad
        $integranteGrupo = IntegranteGrupo::where('id_estudiante', $estudiante->id_estudiante)
            ->whereHas('actividadAsignadaGrupo', fn($q) => $q->where('id_actividad', $actividad->id_actividad))
            ->with('actividadAsignadaGrupo')
            ->first();

        $grupo = $integranteGrupo?->actividadAsignadaGrupo;

        $restoIntegrantes = $grupo
            ? IntegranteGrupo::where('id_actividad_asignada_grupo', $grupo->id_actividad_asignada_grupo)
                ->where('id_estudiante', '!=', $estudiante->id_estudiante)
                ->get()
                ->map(function (IntegranteGrupo $i) {
                    return [
                        'id_estudiante' => $i->estudiante->id_estudiante,
                        'nombre1' => $i->estudiante->usuario->nombre1,
                        'nombre2' => $i->estudiante->usuario->nombre2,
                        'apellido1' => $i->estudiante->usuario->apellido1,
                        'apellido2' => $i->estudiante->usuario->apellido2,
                        'email' => $i->estudiante->usuario->email,
                    ];
                })
            : collect();

        
        $ultimaNota = $integranteGrupo?->nota_individual ?? $grupo?->nota;

        // El docente puede ajustar la nota de cada integrante en décimas sobre
        // la del grupo: sin esto el alumno veía 6,5 al lado de una rúbrica que
        // da 7,0 y no había cómo entender la diferencia.
        $ajusteDecimas = (float) ($integranteGrupo?->diferencia_decimas ?? 0);
        $notaGrupo = $grupo?->nota !== null ? (float) $grupo->nota : null;
        
        $interacciones = [];
        $ultimaEntrega = null;
        $ultimaEvaluacion = null;
        $rubricaUltimaEvaluacion = null;

        if ($grupo) {
            $agendas = Agenda::where('id_actividad_asignada_grupo', $grupo->id_actividad_asignada_grupo)
                ->with(['usuario', 'evaluacion.rubrica', 'archivo'])
                ->orderBy('fecha_envio', 'asc')
                ->get();

            // Una evaluación repite el archivo de la entrega que califica
            // (DocenteActivityController::storeEvaluacion); así se sabe a cuál
            // se refiere cada una.
            $entregasPorArchivo = $agendas
                ->filter(fn (Agenda $a) => $a->tipo_mensaje === TipoMensaje::ENTREGA_DE_ARCHIVO && $a->uuid_archivo_subido)
                ->keyBy('uuid_archivo_subido');

            $interacciones = $agendas->map(function (Agenda $agenda) use ($user, $entregasPorArchivo) {
                $evaluacion = $agenda->evaluacion;
                $rubricaData = $evaluacion?->rubrica?->rubrica;

                $nombreEmisor = trim(
                    ($agenda->usuario?->nombre1 ?? '') . ' ' .
                    ($agenda->usuario?->apellido1 ?? '') . ' ' .
                    ($agenda->usuario?->apellido2 ?? '')
                );
                if (empty($nombreEmisor)) {
                    $nombreEmisor = 'Sistema';
                }

                return [
                    'id_interaccion'     => $agenda->id_agenda,
                    'fecha_emision'      => (string) $agenda->fecha_envio,
                    'tipo_interaccion'   => $agenda->tipo_mensaje->value,
                    'emisor'             => $nombreEmisor,
                    'mensaje'            => $agenda->mensaje ?? '',
                    'es_de_docente'      => Agenda::esTipoDeDocente($agenda->tipo_mensaje),
                    'es_propio'          => (int) $agenda->id_usuario_emisor === (int) $user->id_usuario,
                    'uuid_archivo'       => $agenda->uuid_archivo_subido,
                    'es_retroalimentacion' => $agenda->tipo_mensaje === TipoMensaje::FEEDBACK,
                    'adjunta_rubrica'    => $rubricaData !== null,
                    'rubrica'            => $rubricaData,
                    'puntaje_obtenido'   => $evaluacion?->puntaje_obtenido,
                    'evaluacion_obtenida' => $evaluacion?->evaluacion_obtenida,
                    'resultado'          => $evaluacion?->resultado,
                    'archivo'            => $agenda->tipo_mensaje === TipoMensaje::ENTREGA_DE_ARCHIVO
                        ? $agenda->getArchivoInfo()
                        : null,
                    'entrega_evaluada'   => $this->entregaEvaluada($agenda, $entregasPorArchivo),
                ];
            })->values()->toArray();

            // El «Visto» (T07) se registra al ABRIR la agenda, no al cargar la
            // actividad (AgendaController::marcarLeida). Aquí sólo se trae quiénes
            // vieron el último mensaje.
            $lectura = new LecturaAgendaService;
            $interacciones = $lectura->leerHilo($user->id_usuario, $interacciones, registrar: false);

            // «Nuevo» en el resumen de la agenda: lo que el alumno recibió y
            // aún no abrió. Se apaga cuando abre la agenda.
            $sinLeer = array_flip($lectura->sinLeer($user->id_usuario, array_column($interacciones, 'id_interaccion')));
            $interacciones = array_map(
                fn (array $i) => [...$i, 'nuevo' => isset($sinLeer[$i['id_interaccion']])],
                $interacciones
            );

            // Rúbrica usada en la evaluación más reciente (no la última rúbrica creada)
            $ultimaEvaluacionAgenda = $agendas->reverse()->first(fn (Agenda $a) => $a->evaluacion !== null);
            $rubricaUltimaEvaluacion = $ultimaEvaluacionAgenda?->evaluacion?->rubrica;

            if ($ultimaEvaluacionAgenda?->evaluacion) {
                $ev = $ultimaEvaluacionAgenda->evaluacion;
                $nombreEmisorEv = trim(
                    ($ultimaEvaluacionAgenda->usuario?->nombre1 ?? '') . ' ' .
                    ($ultimaEvaluacionAgenda->usuario?->apellido1 ?? '') . ' ' .
                    ($ultimaEvaluacionAgenda->usuario?->apellido2 ?? '')
                );
                if (empty($nombreEmisorEv)) {
                    $nombreEmisorEv = 'Docente';
                }

                $ultimaEvaluacion = [
                    'id_evaluacion'       => $ev->id_evaluacion,
                    'fecha_emision'       => (string) $ultimaEvaluacionAgenda->fecha_envio,
                    'emisor'              => $nombreEmisorEv,
                    'puntaje_obtenido'    => $ev->puntaje_obtenido,
                    'evaluacion_obtenida' => $ev->evaluacion_obtenida,
                    'resultado'           => $ev->resultado,
                    'retroalimentacion'   => $ultimaEvaluacionAgenda->mensaje,
                    'rubrica'             => $ev->rubrica?->rubrica,
                ];
            }

            // Última entrega del estudiante: las anteriores quedaron reemplazadas.
            // Si esa última entrega fue cancelada, el grupo está sin entrega activa.
            // La cancelación se cruza por el archivo, no por su posición en el hilo.
            $uuidsCancelados = $this->uuidsCancelados($interacciones);
            foreach (array_reverse($interacciones) as $item) {
                if ($item['tipo_interaccion'] === TipoMensaje::ENTREGA_DE_ARCHIVO->value) {
                    if (!in_array($item['uuid_archivo'], $uuidsCancelados, true)) {
                        $ultimaEntrega = $item;
                    }
                    break;
                }
            }

        }
        // Si ya hay una evaluación, se muestra la rúbrica que efectivamente se usó en ella;
        // si aún no hay evaluación, se muestra sólo la cabecera de la rúbrica vigente.
        $rubrica = $rubricaUltimaEvaluacion
            ?? Rubrica::where('id_actividad', '=', $actividad->id_actividad)
                ->orderByDesc('id_rubrica')->first();

        // Derivar estado de la actividad según visibilidad y holguras (base + personal del grupo si existe)
        $estado = $grupo ? $grupo->calcularEstadoGrupo($actividad) : $actividad->calcularEstadoBase();

        // Entregas del estudiante (archivos enviados)
        $uuidsCancelados = $this->uuidsCancelados($interacciones);
        $entradas = collect($interacciones)
            ->filter(fn($i) => $i['tipo_interaccion'] === TipoMensaje::ENTREGA_DE_ARCHIVO->value
                && !in_array($i['uuid_archivo'], $uuidsCancelados, true))
            ->map(fn($i) => ['id' => $i['id_interaccion']])
            ->values()
            ->toArray();

        $curso->load(['asignacionPlan.asignatura']);
        


        return Inertia::render('student/Activities/Index', [
            'id_curso'              => $curso->id_curso,
            'cod_curso'             => $curso->cod_curso,
            'cod_asignatura'        => $curso->asignacionPlan?->asignatura?->cod_asignatura,
            'nombre_curso'          => $curso->etiqueta(),
            'esta_cerrado'          => $curso->estaCerrado(),
            'fecha_cierre'          => $curso->fecha_cierre?->toIso8601String(),
            'componente_tipo'       => $actividad->componente?->tipoComponente?->tipo,
            // «Lo que sigue en el curso»: la vista elige la próxima por entregar.
            'actividades_curso'     => fn () => app(ResumenActividadesEstudiante::class)->delCurso($estudiante, $curso),
            'cod_actividad'         => (string) $actividad->id_actividad,
            'nombre_actividad'      => $actividad->nombre ?? '',
            'descripcion'           => '', 
            'fecha_limite'          => $actividad->fecha_limite?->format('Y-m-d') ?? '',
            'es_sumativa'           => $actividad->esEvaluacionNumerica(),
            'es_examen'             => $actividad->esExamen(),
            // Porcentaje del puntaje que da el 4,0 (la columna trae 60 por defecto).
            'exigencia'             => (int) ($actividad->exigencia ?? 60),
            'es_grupal'             => (bool) $actividad->es_grupal,
            'trae_archivo'          => $actividad->uuid_archivo !== null,
            'entrega_obligatoria'   => strtolower($actividad->tipo_entrega ?? '') !== 'sin entrega',
            'ultima_nota'           => $ultimaNota !== null ? (float) $ultimaNota : null,
            'ajuste_decimas'        => $ajusteDecimas,
            'nota_grupo'            => $notaGrupo,
            'ultima_evaluacion'     => $ultimaEvaluacion,
            'ultima_entrega'        => $ultimaEntrega,
            'estado'                => $estado,
            'entradas'              => $entradas,
            'listado_interacciones' => $interacciones,
            'rubrica'               => $rubrica,
            'id_actividad_asignada_grupo' => $grupo?->id_actividad_asignada_grupo,
            'resto_integrantes'     => $restoIntegrantes,
            'equipo_docente'        => $equipoDocente,
            'archivo_enunciado'     => $actividad->archivo ? [
                'nombre_original' => $actividad->archivo->nombre_original,
                'mime_type' => $actividad->archivo->mime_type,
                'peso_bytes' => $actividad->archivo->peso_bytes,
            ] : null,
        ]);
    }

    /**
     * La rúbrica de una actividad, para la ventana que se abre al lado de su
     * nombre. Evaluada, la que usó el docente con lo que marcó; si no, la
     * vigente: el mismo criterio de show().
     */
    public function rubrica(Curso $curso, Actividad $actividad): JsonResponse
    {
        $estudiante = $this->estudianteInscrito($curso, $actividad);

        if (!$actividad->visible) {
            abort(403, 'Esta actividad no está disponible.');
        }

        // La rúbrica es cosa de las evaluaciones numéricas (sumativas y examen).
        if (!$actividad->esEvaluacionNumerica()) {
            abort(404, 'Esta actividad no tiene rúbrica.');
        }

        $integrante = IntegranteGrupo::where('id_estudiante', $estudiante->id_estudiante)
            ->whereHas('actividadAsignadaGrupo', fn ($q) => $q->where('id_actividad', $actividad->id_actividad))
            ->with('actividadAsignadaGrupo')
            ->first();
        $grupo = $integrante?->actividadAsignadaGrupo;

        $agenda = $grupo
            ? Agenda::where('id_actividad_asignada_grupo', $grupo->id_actividad_asignada_grupo)
                ->whereHas('evaluacion')
                ->with(['usuario', 'evaluacion.rubrica'])
                ->orderByDesc('fecha_envio')
                ->first()
            : null;
        $evaluacion = $agenda?->evaluacion;

        $rubrica = $evaluacion?->rubrica
            ?? Rubrica::where('id_actividad', $actividad->id_actividad)->orderByDesc('id_rubrica')->first();

        if (!$rubrica) {
            abort(404, 'Esta actividad no tiene rúbrica.');
        }

        $nota = $integrante?->nota_individual ?? $grupo?->nota;

        return response()->json([
            'rubrica'           => $rubrica->rubrica,
            'resultado'         => $evaluacion?->resultado,
            'puntaje_obtenido'  => $evaluacion?->puntaje_obtenido,
            'nota'              => $evaluacion && $nota !== null ? (float) $nota : null,
            'exigencia'         => (int) ($actividad->exigencia ?? 60),
            'evaluador'         => $agenda?->usuario
                ? trim("{$agenda->usuario->nombre1} {$agenda->usuario->apellido1}")
                : null,
            'fecha'             => $agenda ? (string) $agenda->fecha_envio : null,
            'retroalimentacion' => $agenda?->mensaje,
        ]);
    }

    /**
     * El estudiante que pide, inscrito en el curso; la actividad tiene que ser
     * de ese curso.
     */
    private function estudianteInscrito(Curso $curso, Actividad $actividad): Estudiante
    {
        /** @var Usuario $user */
        $user = Auth::user();

        if (!$user->estudiante) {
            abort(403, 'Solo los estudiantes pueden acceder a este recurso.');
        }

        $inscrito = $user->estudiante->inscripcionCursos()
            ->where('id_curso', $curso->id_curso)
            ->where('estado_inscripcion', 'INSCRITO')
            ->exists();

        if (!$inscrito) {
            abort(403, 'No estás inscrito en este curso.');
        }

        $actividad->loadMissing('componente');

        if ($actividad->componente?->id_curso !== $curso->id_curso) {
            abort(404, 'Actividad no encontrada en este curso.');
        }

        return $user->estudiante;
    }

    /**
     * Descarga el archivo de enunciado de una actividad.
     *
     * Verifica que el estudiante esté inscrito en el curso y que la actividad
     * pertenezca al mismo antes de servir el archivo.
     */
    public function descargarEnunciado(Curso $curso, Actividad $actividad)
    {
        $this->estudianteInscrito($curso, $actividad);

        $actividad->load('archivo');

        if (!$actividad->uuid_archivo_enunciado || !$actividad->archivo) {
            abort(404, 'Esta actividad no tiene enunciado asociado.');
        }

        $disk = config('files.storage.disk', 'local_archives');
        $rutaArchivo = Storage::disk($disk)->path($actividad->archivo->ruta_fisica);

        if (!file_exists($rutaArchivo)) {
            abort(404, 'El archivo de enunciado no existe en el servidor.');
        }

        $headers = [
            'Content-Type' => $actividad->archivo->mime_type,
            'Content-Disposition' => 'inline; filename="' . $actividad->archivo->nombre_original . '"',
        ];

        return response()->file($rutaArchivo, $headers);
    }

    /**
     * Descarga un archivo que el propio estudiante entregó como agenda de la
     * actividad (mensaje tipo "Entrega de archivo"). Espejo de
     * Docente\DocenteActivityController::descargarEntrega, pero acotado a que
     * el usuario autenticado pertenezca al grupo dueño de esa entrega.
     */
    public function descargarEntrega(Curso $curso, Actividad $actividad, Agenda $agenda)
    {
        /** @var Usuario $user */
        $user = Auth::user();

        if (!$user->estudiante) {
            abort(403, 'Solo los estudiantes pueden acceder a este recurso.');
        }

        $estudiante = $user->estudiante;

        $inscrito = $estudiante->inscripcionCursos()
            ->where('id_curso', $curso->id_curso)
            ->where('estado_inscripcion', 'INSCRITO')
            ->first();

        if (!$inscrito) {
            abort(403, 'No estás inscrito en este curso.');
        }

        $actividad->loadMissing('componente');

        if ($actividad->componente?->id_curso !== $curso->id_curso) {
            abort(404, 'Actividad no encontrada en este curso.');
        }

        $agenda->loadMissing('actividadAsignadaGrupo');
        $grupo = $agenda->actividadAsignadaGrupo;

        if (!$grupo || $grupo->id_actividad !== $actividad->id_actividad) {
            abort(404, 'Entrega no encontrada en esta actividad.');
        }

        $esIntegrante = IntegranteGrupo::where('id_estudiante', $estudiante->id_estudiante)
            ->where('id_actividad_asignada_grupo', $grupo->id_actividad_asignada_grupo)
            ->exists();

        if (!$esIntegrante) {
            abort(403, 'Esta entrega no te pertenece.');
        }

        $agenda->loadMissing('archivo');

        if (!$agenda->uuid_archivo_subido || !$agenda->archivo) {
            abort(404, 'No hay archivo asociado a esta entrega.');
        }

        $disk = config('files.storage.disk', 'local_archives');
        $rutaArchivo = Storage::disk($disk)->path($agenda->archivo->ruta_fisica);

        if (!file_exists($rutaArchivo)) {
            abort(404, 'El archivo no existe en el servidor.');
        }

        return $agenda->archivo->respuestaHttp($rutaArchivo, request()->boolean('ver'));
    }

    /**
     * Archivos de entregas canceladas en el hilo: cada «Cancelación de entrega»
     * repite el `uuid_archivo_subido` de la entrega que cancela.
     *
     * @param  array<int, array<string, mixed>>  $interacciones
     * @return array<int, string>
     */
    private function uuidsCancelados(array $interacciones): array
    {
        return collect($interacciones)
            ->filter(fn ($i) => $i['tipo_interaccion'] === TipoMensaje::CANCELACIÓN_DE_ENTREGA->value && $i['uuid_archivo'])
            ->pluck('uuid_archivo')
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Entrega a la que se refiere una fila «Evaluación», o null si no es una
     * evaluación o si se registró sin elegir entrega (evaluación general).
     *
     * @param  \Illuminate\Support\Collection<string, Agenda>  $entregasPorArchivo
     */
    private function entregaEvaluada(Agenda $agenda, $entregasPorArchivo): ?array
    {
        if ($agenda->tipo_mensaje !== TipoMensaje::EVALUACIÓN || !$agenda->uuid_archivo_subido) {
            return null;
        }

        $entrega = $entregasPorArchivo->get($agenda->uuid_archivo_subido);

        return $entrega ? [
            'id_agenda'       => $entrega->id_agenda,
            'fecha_envio'     => (string) $entrega->fecha_envio,
            'nombre_original' => $entrega->archivo?->nombre_original,
        ] : null;
    }
}


