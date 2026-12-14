<?php

declare(strict_types=1);

namespace App\Services\Curso;

use App\Contracts\Intranet\ActaExternaWriter;
use App\DTOs\Intranet\PayloadEnvioActaExterna;
use App\Enums\Curso\EstadoActa;
use App\Enums\Curso\SituacionActa;
use App\Enums\DB\TipoActividad;
use App\Exceptions\ActaNoEnviableException;
use App\Exceptions\CursoCerradoException;
use App\Models\Agenda\Actividad;
use App\Models\Curso\Acta;
use App\Models\Curso\ActaEnvio;
use App\Models\Curso\Componente;
use App\Models\Curso\Curso;
use App\Models\Curso\InscripcionCurso;
use App\Models\Curso\TipoComponente;
use App\Models\Usuario\Docente;
use App\Models\Usuario\Usuario;
use App\Services\Intranet\OracleActaStatusService;
use App\Support\Rut;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

class ActaEnvioService
{
    private const TOLERANCIA_PONDERACION = 0.01;

    public function __construct(
        private readonly OracleActaStatusService $oracleStatusService,
        private readonly CalculoActaCursoService $calculoActaService,
        private readonly ActaExternaWriter $actaExternaWriter,
    ) {}

    /**
     * Evalúa las precondiciones locales en PostgreSQL sin realizar escrituras ni
     * consultar Oracle. Útil tanto dentro de enviar() como para pre-checks en UI/API.
     *
     * @return array{
     *   enviable: bool,
     *   sugiere_relleno_minimas: bool,
     *   componente_acta_id: ?int,
     *   cur_codigo_oracle: ?int,
     *   rut_titular_principal: ?string,
     *   titulares_firmantes_ids: array<int, int>,
     *   componentes_evaluables: array<int, array{
     *     id_componente: int,
     *     tipo_componente: string,
     *     suma_ponderaciones: float,
     *     valido: bool,
     *     actividades_visibles_count: int
     *   }>,
     *   total_inscritos: int,
     *   errores: array<string, mixed>
     * }
     */
    public function validarPrecondiciones(Curso $curso): array
    {
        $errores = [];

        // 1. Componente que genera acta (único)
        $componentesActa = Componente::where('id_curso', $curso->id_curso)
            ->where('genera_acta', true)
            ->orderBy('id_componente')
            ->get();

        $componenteActa = null;
        if ($componentesActa->isEmpty()) {
            $errores['componente_acta'] = [
                'mensaje' => 'El curso no tiene ningún componente marcado con genera_acta = true.',
            ];
        } elseif ($componentesActa->count() > 1) {
            $errores['componente_acta'] = [
                'mensaje' => 'El curso tiene más de un componente marcado con genera_acta = true.',
                'ids'     => $componentesActa->pluck('id_componente')->map(fn ($id): int => (int) $id)->values()->all(),
            ];
        } else {
            $componenteActa = $componentesActa->first();
        }

        // 2. Titulares firmantes y RUT del titular principal
        $titularesIds = $curso->titularesFirmantesIds();
        $resolucionTitulares = $this->resolverTitularesFirmantes($curso, $componenteActa, $titularesIds);
        $rutTitularPrincipal = $resolucionTitulares['rut_principal'];
        $titularesFirmantes = $resolucionTitulares['firmantes'];
        if ($rutTitularPrincipal === null) {
            $errores['titular_firmante'] = [
                'mensaje' => 'No se encontró un docente titular firmante con RUT válido para emitir el acta.',
            ];
        }

        // 3. Componentes evaluables y sumativas visibles = 100% (±0.01)
        $componentesEvaluables = $this->resolverComponentesEvaluables($curso, $componenteActa);
        foreach ($componentesEvaluables as $compEval) {
            if (! $compEval['valido']) {
                $errores['sumativas_ponderacion'][] = [
                    'id_componente'              => $compEval['id_componente'],
                    'tipo_componente'            => $compEval['tipo_componente'],
                    'suma_actual'                => $compEval['suma_ponderaciones'],
                    'esperado'                   => 100.0,
                    'actividades_sumativas_visibles_count' => $compEval['actividades_visibles_count'],
                ];
            }
        }

        // 4. Alumnos inscritos, notas sumativas faltantes y alumnos A_EXAMEN sin nota
        $inscritos = InscripcionCurso::with(['estudiante.usuario'])
            ->where('id_curso', $curso->id_curso)
            ->where('estado_inscripcion', 'INSCRITO')
            ->orderBy('id_estudiante')
            ->get();

        if ($inscritos->isEmpty()) {
            $errores['sin_inscritos'] = [
                'mensaje' => 'El curso no posee estudiantes en estado INSCRITO.',
            ];
        } else {
            foreach ($inscritos as $inscripcion) {
                $nombreCompleto = (string) ($inscripcion->estudiante?->usuario?->nombre_completo ?? "Estudiante #{$inscripcion->id_estudiante}");
                $notasPendientes = (int) ($inscripcion->notas_pendientes_count ?? 0);

                if ($notasPendientes > 0 || $inscripcion->situacion_acta === SituacionActa::INCOMPLETO->value) {
                    $errores['notas_sumativas_faltantes'][] = [
                        'id_estudiante'          => (int) $inscripcion->id_estudiante,
                        'nombre_completo'        => $nombreCompleto,
                        'notas_pendientes_count' => $notasPendientes,
                        'actividades_faltantes'  => $this->extraerActividadesFaltantes($inscripcion->detalle_calculo_acta),
                    ];
                }

                if ($inscripcion->situacion_acta === SituacionActa::A_EXAMEN->value) {
                    $errores['examenes_pendientes'][] = [
                        'id_estudiante'     => (int) $inscripcion->id_estudiante,
                        'nombre_completo'   => $nombreCompleto,
                        'nota_presentacion' => $inscripcion->nota_presentacion !== null
                            ? round((float) $inscripcion->nota_presentacion, 1)
                            : null,
                    ];
                }
            }
        }

        $acta = $curso->relationLoaded('acta')
            ? $curso->getRelation('acta')
            : $curso->acta()->first();

        $curCodigoOracle = $acta?->cur_codigo_oracle !== null
            ? (int) $acta->cur_codigo_oracle
            : ($componenteActa?->intranet_cur_codigo !== null ? (int) $componenteActa->intranet_cur_codigo : null);

        $sugiereRellenoMinimas = ! empty($errores['notas_sumativas_faltantes'])
            || ! empty($errores['examenes_pendientes']);

        return [
            'enviable'                => $errores === [],
            'sugiere_relleno_minimas' => $sugiereRellenoMinimas,
            'componente_acta_id'      => $componenteActa !== null ? (int) $componenteActa->id_componente : null,
            'cur_codigo_oracle'       => $curCodigoOracle,
            'rut_titular_principal'   => $rutTitularPrincipal,
            'titulares_firmantes_ids' => $titularesIds,
            'titulares_firmantes'     => $titularesFirmantes,
            'componentes_evaluables'  => $componentesEvaluables,
            'total_inscritos'         => $inscritos->count(),
            'errores'                 => $errores,
        ];
    }

    /**
     * Orquesta la verificación externa en vivo, recálculo síncrono, validación
     * estricta, transmisión al writer externo y persistencia atómica del snapshot.
     *
     * @throws CursoCerradoException
     * @throws ActaNoEnviableException
     */
    public function enviar(Curso $curso, Usuario $actor, ?string $ipEmisor = null): ActaEnvio
    {
        // 1. Chequeo local rápido de curso cerrado (sin llamadas innecesarias a Oracle)
        $curso->refresh();
        if ($curso->estaCerrado()) {
            throw new CursoCerradoException($curso);
        }

        // 2. Verificación externa en vivo (Fase B, actúa también como healthcheck previo a escritura)
        $estadoAnterior = $curso->estado_acta;
        $estadoExterno = $this->oracleStatusService->sincronizarEstadoExterno($curso, $actor);

        if ($estadoExterno->estaCerradaOficialmente()) {
            $curso->refresh();
            if (! $curso->estaCerrado()) {
                $curso->cerrarPorFirmaExterna($actor);
            }

            $curso->registrarEventoActa(
                tipoEvento: 'RECHAZADO_FIRMADA',
                actor: $actor,
                estadoAnterior: $estadoAnterior,
                estadoNuevo: EstadoActa::FIRMADO_INTRANET->value,
                mensaje: 'Envío rechazado: el acta ya se encuentra firmada o cerrada oficialmente en Intranet/Oracle.',
                payload: [
                    'cba_id_oracle'             => $estadoExterno->cbaIdOracle,
                    'cur_codigo_oracle'         => $estadoExterno->curCodigoOracle,
                    'firmada_en_intranet'       => $estadoExterno->firmadaEnIntranet,
                    'enviada_a_registraduria'   => $estadoExterno->enviadaARegistraduria,
                    'fecha_firma_externa'       => $estadoExterno->fechaFirmaExterna?->toIso8601String(),
                    'fecha_envio_registraduria' => $estadoExterno->fechaEnvioRegistraduria?->toIso8601String(),
                    'ip_emisor'                 => $ipEmisor,
                ],
            );

            throw new CursoCerradoException(
                $curso,
                'No es posible enviar el acta porque ya fue firmada oficialmente en Intranet/Oracle.',
            );
        }

        // 3. Recálculo síncrono garantizado (Fase A)
        $resultadoCalculo = $this->calculoActaService->recalcularParaCurso($curso, $actor);
        if ($resultadoCalculo->omitidoPorCursoCerrado) {
            $curso->refresh();
            throw new CursoCerradoException($curso);
        }

        // 4. Sección crítica transaccional con locks ordenados (curso -> acta)
        $contextoFallo = null;

        try {
            return DB::transaction(function () use ($curso, $actor, $ipEmisor, &$contextoFallo): ActaEnvio {
                /** @var Curso $cursoLocked */
                $cursoLocked = Curso::whereKey($curso->id_curso)
                    ->lockForUpdate()
                    ->firstOrFail();

                $cursoLocked->asegurarAbierto();

                /** @var Acta|null $acta */
                $acta = Acta::where('id_curso', $cursoLocked->id_curso)
                    ->lockForUpdate()
                    ->first();

                $validacion = $this->validarPrecondiciones($cursoLocked);
                $errores = $validacion['errores'];

                if ($acta === null || strlen((string) $acta->hash_preacta_actual) !== 64) {
                    $errores['preacta_inconsistente'] = [
                        'mensaje' => 'No existe una pre-acta calculada con hash válido para el curso.',
                    ];
                }

                $snapshotAlumnos = $this->construirSnapshotAlumnos($cursoLocked);
                foreach ($snapshotAlumnos as $filaAlumno) {
                    if ($filaAlumno['promedio_final'] === null) {
                        $errores['preacta_inconsistente'] = [
                            'mensaje' => 'Uno o más estudiantes inscritos no poseen promedio_final calculado.',
                        ];
                        break;
                    }
                }

                if ($errores !== []) {
                    throw new ActaNoEnviableException($cursoLocked, $errores);
                }

                /** @var Acta $acta */
                $titularesIds = $validacion['titulares_firmantes_ids'];
                $rutTitularPrincipal = (string) $validacion['rut_titular_principal'];
                $enviadoPorAdmin = $cursoLocked->esEjecutadoPorAdmin($actor);
                $nuevaVersion = ((int) $acta->version_actual) + 1;
                $hashContenido = (string) $acta->hash_preacta_actual;
                $curCodigoOracle = $acta->cur_codigo_oracle !== null
                    ? (int) $acta->cur_codigo_oracle
                    : $validacion['cur_codigo_oracle'];
                $cbaIdPrevio = $acta->cba_id_oracle !== null ? (int) $acta->cba_id_oracle : null;

                $payload = new PayloadEnvioActaExterna(
                    idCurso: (int) $cursoLocked->id_curso,
                    idActa: (int) $acta->id_acta,
                    idComponenteActa: (int) $validacion['componente_acta_id'],
                    curCodigoOracle: $curCodigoOracle,
                    cbaIdOracle: $cbaIdPrevio,
                    version: $nuevaVersion,
                    rutTitularPrincipal: $rutTitularPrincipal,
                    titularesFirmantesIds: $titularesIds,
                    idUsuarioActor: (int) $actor->id_usuario,
                    enviadoPorAdmin: $enviadoPorAdmin,
                    hashContenido: $hashContenido,
                    alumnos: $snapshotAlumnos,
                    agnoReal: $cursoLocked->agno_real !== null ? (int) $cursoLocked->agno_real : null,
                    semestreReal: $cursoLocked->semestre_real !== null ? (int) $cursoLocked->semestre_real : null,
                    ipEmisor: $ipEmisor,
                );

                $contextoFallo = [
                    'id_acta'                 => (int) $acta->id_acta,
                    'id_curso'                => (int) $cursoLocked->id_curso,
                    'version'                 => $nuevaVersion,
                    'cba_id_oracle'           => $cbaIdPrevio,
                    'hash_contenido'          => $hashContenido,
                    'titulares_firmantes_ids' => $titularesIds,
                    'enviado_por_admin'       => $enviadoPorAdmin,
                    'snapshot_alumnos'        => $snapshotAlumnos,
                    'estado_acta_actual'      => $acta->estado_acta,
                ];

                $resultadoExterno = $this->actaExternaWriter->enviar($payload);

                if ($resultadoExterno->cbaIdOracle <= 0) {
                    throw new RuntimeException('ActaExternaWriter retornó un cbaIdOracle inválido.');
                }

                if ($cbaIdPrevio !== null && $resultadoExterno->cbaIdOracle !== $cbaIdPrevio) {
                    throw new RuntimeException(
                        "Inconsistencia crítica en reenvío v{$nuevaVersion}: se esperaba cba_id_oracle={$cbaIdPrevio}, recibido {$resultadoExterno->cbaIdOracle}."
                    );
                }

                $ahora = now();
                $estadoAnteriorActa = $acta->estado_acta;

                $acta->cba_id_oracle = $resultadoExterno->cbaIdOracle;
                $acta->cur_codigo_oracle = $curCodigoOracle;
                $acta->estado_acta = EstadoActa::ENVIADO->value;
                $acta->version_actual = $nuevaVersion;
                $acta->hash_ultimo_envio = $hashContenido;
                $acta->fecha_primer_envio = $acta->fecha_primer_envio ?? $ahora;
                $acta->fecha_ultimo_envio = $ahora;
                if (! empty($resultadoExterno->cabeceraOracleSnapshot)) {
                    $acta->cabecera_oracle_cache = $resultadoExterno->cabeceraOracleSnapshot;
                }
                $acta->save();

                $cursoLocked->estado_acta = EstadoActa::ENVIADO->value;
                $cursoLocked->save();

                $actaEnvio = ActaEnvio::updateOrCreate(
                    [
                        'id_acta' => $acta->id_acta,
                        'version' => $nuevaVersion,
                    ],
                    [
                        'id_curso'                 => $cursoLocked->id_curso,
                        'cba_id_oracle'            => $resultadoExterno->cbaIdOracle,
                        'hash_contenido'           => $hashContenido,
                        'estado_envio'             => ActaEnvio::ESTADO_ENVIADO,
                        'titulares_firmantes_ids'  => $titularesIds,
                        'id_usuario_actor'         => $actor->id_usuario,
                        'enviado_por_admin'        => $enviadoPorAdmin,
                        'ip_emisor'                => $ipEmisor,
                        'fecha_envio'              => $ahora,
                        'snapshot_alumnos'         => $snapshotAlumnos,
                        'cabecera_oracle_snapshot' => ! empty($resultadoExterno->cabeceraOracleSnapshot)
                            ? $resultadoExterno->cabeceraOracleSnapshot
                            : null,
                        'error_detalle'            => null,
                    ],
                );

                $tipoEvento = $nuevaVersion === 1 ? 'ACTA_ENVIADA' : 'ACTA_REENVIADA';
                $mensajeEvento = $nuevaVersion === 1
                    ? "Acta enviada a Intranet (v1, CBA_ID {$resultadoExterno->cbaIdOracle})."
                    : "Acta reenviada a Intranet (v{$nuevaVersion}, CBA_ID {$resultadoExterno->cbaIdOracle}).";

                $cursoLocked->registrarEventoActa(
                    tipoEvento: $tipoEvento,
                    actor: $actor,
                    estadoAnterior: $estadoAnteriorActa,
                    estadoNuevo: EstadoActa::ENVIADO->value,
                    mensaje: $mensajeEvento,
                    payload: [
                        'version'        => $nuevaVersion,
                        'cba_id_oracle'  => $resultadoExterno->cbaIdOracle,
                        'es_creacion'    => $resultadoExterno->esCreacion,
                        'hash_contenido' => $hashContenido,
                        'total_alumnos'  => count($snapshotAlumnos),
                        'ip_emisor'      => $ipEmisor,
                        'metadata'       => $resultadoExterno->metadata,
                    ],
                    idActa: (int) $acta->id_acta,
                );

                return $actaEnvio;
            });
        } catch (Throwable $e) {
            if ($e instanceof CursoCerradoException || $e instanceof ActaNoEnviableException) {
                throw $e;
            }

            if ($contextoFallo !== null) {
                $this->registrarFalloEnvioExterno($curso, $actor, $contextoFallo, $ipEmisor, $e);
            }

            throw $e;
        }
    }

    /**
     * Determina el listado de componentes evaluables del curso y valida que sus
     * actividades SUMATIVAS visibles sumen 100% (±0.01).
     *
     * @return array<int, array{
     *   id_componente: int,
     *   tipo_componente: string,
     *   suma_ponderaciones: float,
     *   valido: bool,
     *   actividades_visibles_count: int
     * }>
     */
    private function resolverComponentesEvaluables(Curso $curso, ?Componente $componenteActa): array
    {
        $componentes = TipoComponente::ordenarCTL(
            Componente::with('tipoComponente')
                ->where('id_curso', $curso->id_curso)
                ->get()
        );

        if ($componentes->isEmpty()) {
            return [];
        }

        $pesosSeccionIX = $this->calculoActaService->cargarPesosSeccionIX((int) $curso->id_curso);
        $sumativasPorComponente = Actividad::whereIn('id_componente', $componentes->pluck('id_componente')->all())
            ->where('tipo_actividad', TipoActividad::SUMATIVA->value)
            ->where('visible', true)
            ->get()
            ->groupBy('id_componente');

        $evaluables = [];

        foreach ($componentes as $componente) {
            $idComp = (int) $componente->id_componente;
            $nombreTipo = (string) ($componente->tipoComponente?->tipo ?? "Componente #{$idComp}");
            $claveTipo = $this->calculoActaService->normalizarTipoComponente($nombreTipo);
            $pesoSyllabus = (float) ($pesosSeccionIX[$claveTipo] ?? 0.0);

            /** @var Collection<int, Actividad> $sumativas */
            $sumativas = $sumativasPorComponente->get($idComp, collect());

            if ($pesoSyllabus > 0.0 || $sumativas->isNotEmpty()) {
                $suma = (float) $sumativas->sum(fn (Actividad $a): float => (float) $a->ponderacion);
                $evaluables[] = [
                    'id_componente'              => $idComp,
                    'tipo_componente'            => $nombreTipo,
                    'suma_ponderaciones'         => round($suma, 4),
                    'valido'                     => abs($suma - 100.0) < self::TOLERANCIA_PONDERACION,
                    'actividades_visibles_count' => $sumativas->count(),
                ];
            }
        }

        // Caso borde: si ningún componente tuvo peso > 0 en syllabus ni sumativas visibles,
        // el componente que genera acta falla con suma 0.0.
        if ($evaluables === [] && $componenteActa !== null) {
            $componenteActa->loadMissing('tipoComponente');
            $evaluables[] = [
                'id_componente'              => (int) $componenteActa->id_componente,
                'tipo_componente'            => (string) ($componenteActa->tipoComponente?->tipo ?? "Componente #{$componenteActa->id_componente}"),
                'suma_ponderaciones'         => 0.0,
                'valido'                     => false,
                'actividades_visibles_count' => 0,
            ];
        }

        return $evaluables;
    }

    /**
     * Resuelve el RUT canónico del docente titular principal y el detalle completo de todos
     * los titulares firmantes del curso en orden determinístico:
     * 1) curso.id_docente_titular
     * 2) titular de componente genera_acta = true
     * 3) primer titular en titularesFirmantesIds()
     *
     * @param  array<int, int>  $titularesIds
     * @return array{
     *   rut_principal: ?string,
     *   firmantes: array<int, array{
     *     id_usuario: int,
     *     id_docente: ?int,
     *     nombre_completo: string,
     *     rut: ?string,
     *     es_principal: bool
     *   }>
     * }
     */
    private function resolverTitularesFirmantes(Curso $curso, ?Componente $componenteActa, array $titularesIds): array
    {
        if ($titularesIds === []) {
            return ['rut_principal' => null, 'firmantes' => []];
        }

        $usuarios = Usuario::whereIn('id_usuario', $titularesIds)
            ->get()
            ->keyBy('id_usuario');

        $docentesPorUsuario = Docente::whereIn('id_usuario', $titularesIds)
            ->orderBy('id_docente')
            ->get()
            ->keyBy('id_usuario');

        $rutPrincipal = null;
        $idUsuarioPrincipal = null;

        // Prioridad 1: docente titular directo del curso
        if ($curso->id_docente_titular) {
            $docenteTitular = Docente::with('usuario')->find($curso->id_docente_titular);
            $valido = Rut::normalizarSiValido($docenteTitular?->usuario?->rut);
            if ($valido !== null && $docenteTitular?->id_usuario) {
                $rutPrincipal = $valido;
                $idUsuarioPrincipal = (int) $docenteTitular->id_usuario;
            }
        }

        // Prioridad 2: titular del componente genera_acta = true
        if ($rutPrincipal === null && $componenteActa !== null) {
            $filaComp = DB::table('curso.docente_componente as dc')
                ->join('usuario.docente as d', 'd.id_docente', '=', 'dc.id_docente')
                ->join('usuario.usuario as u', 'u.id_usuario', '=', 'd.id_usuario')
                ->where('dc.id_componente', $componenteActa->id_componente)
                ->where('dc.es_titular', true)
                ->whereNotNull('u.rut')
                ->whereRaw("TRIM(u.rut) <> ''")
                ->orderBy('dc.id_docente_componente')
                ->first(['u.id_usuario', 'u.rut']);

            $valido = Rut::normalizarSiValido($filaComp?->rut);
            if ($valido !== null && $filaComp?->id_usuario) {
                $rutPrincipal = $valido;
                $idUsuarioPrincipal = (int) $filaComp->id_usuario;
            }
        }

        // Prioridad 3: primer titular en titularesFirmantesIds() con RUT válido
        if ($rutPrincipal === null) {
            foreach ($titularesIds as $idUsuario) {
                $valido = Rut::normalizarSiValido($usuarios->get($idUsuario)?->rut);
                if ($valido !== null) {
                    $rutPrincipal = $valido;
                    $idUsuarioPrincipal = (int) $idUsuario;
                    break;
                }
            }
        }

        $firmantes = [];
        foreach ($titularesIds as $idUsuario) {
            /** @var Usuario|null $usuario */
            $usuario = $usuarios->get($idUsuario);
            if (! $usuario) {
                continue;
            }

            /** @var Docente|null $docente */
            $docente = $docentesPorUsuario->get($idUsuario);
            $rutNormalizado = Rut::normalizarSiValido($usuario->rut);
            $rutBruto = trim((string) ($usuario->rut ?? ''));

            $firmantes[] = [
                'id_usuario'      => (int) $usuario->id_usuario,
                'id_docente'      => $docente?->id_docente !== null ? (int) $docente->id_docente : null,
                'nombre_completo' => (string) $usuario->nombre_completo,
                'rut'             => $rutNormalizado ?? ($rutBruto !== '' ? $rutBruto : null),
                'es_principal'    => $idUsuarioPrincipal !== null && (int) $usuario->id_usuario === $idUsuarioPrincipal,
            ];
        }

        usort(
            $firmantes,
            static fn (array $a, array $b): int => ($b['es_principal'] <=> $a['es_principal'])
                ?: strcmp($a['nombre_completo'], $b['nombre_completo'])
        );

        return [
            'rut_principal' => $rutPrincipal,
            'firmantes'     => $firmantes,
        ];
    }

    /**
     * @return array<int, string>
     */
    private function extraerActividadesFaltantes(mixed $detalleCalculo): array
    {
        if (! is_array($detalleCalculo)) {
            return [];
        }

        $faltantes = [];
        foreach ($detalleCalculo['componentes'] ?? [] as $comp) {
            foreach ($comp['actividades'] ?? [] as $act) {
                if (($act['nota'] ?? null) === null && isset($act['nombre'])) {
                    $faltantes[] = (string) $act['nombre'];
                }
            }
        }

        return $faltantes;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function construirSnapshotAlumnos(Curso $curso): array
    {
        $inscripciones = InscripcionCurso::with([
            'estudiante.usuario',
            'estudiante.inscripcionComponentes.componente',
        ])
            ->where('id_curso', $curso->id_curso)
            ->where('estado_inscripcion', 'INSCRITO')
            ->orderBy('id_estudiante')
            ->get();

        return $inscripciones->map(function (InscripcionCurso $inscripcion): array {
            $usuario = $inscripcion->estudiante?->usuario;

            return [
                'id_inscripcion_curso'    => (int) $inscripcion->id_inscripcion_curso,
                'id_estudiante'           => (int) $inscripcion->id_estudiante,
                'ins_id_oracle'           => $inscripcion->ins_id,
                'rut'                     => $usuario?->rut,
                'nombre_completo'         => (string) ($usuario?->nombre_completo ?? "Estudiante #{$inscripcion->id_estudiante}"),
                'promedio_parcial'        => $inscripcion->promedio_parcial !== null
                    ? round((float) $inscripcion->promedio_parcial, 1)
                    : null,
                'nota_presentacion'       => $inscripcion->nota_presentacion !== null
                    ? round((float) $inscripcion->nota_presentacion, 1)
                    : null,
                'tiene_rojo_sumativo'     => (bool) $inscripcion->tiene_rojo_sumativo,
                'nota_examen'             => $inscripcion->nota_examen !== null
                    ? round((float) $inscripcion->nota_examen, 1)
                    : null,
                'examen_anulado'          => (bool) $inscripcion->examen_anulado,
                'motivo_anulacion_examen' => $inscripcion->motivo_anulacion_examen,
                'porcentaje_asistencia'   => $inscripcion->porcentaje_asistencia !== null
                    ? round((float) $inscripcion->porcentaje_asistencia, 2)
                    : null,
                'promedio_final'          => $inscripcion->promedio_final !== null
                    ? round((float) $inscripcion->promedio_final, 1)
                    : null,
                'situacion_acta'          => (string) $inscripcion->situacion_acta,
                'notas_pendientes_count'  => (int) ($inscripcion->notas_pendientes_count ?? 0),
                'detalle_calculo_acta'    => $inscripcion->detalle_calculo_acta,
            ];
        })->values()->all();
    }

    /**
     * Persiste la auditoría de fallo externo en una transacción independiente tras
     * el rollback de la transacción principal, evitando colisiones con uq_acta_envio_version.
     *
     * @param  array<string, mixed>  $contextoFallo
     */
    private function registrarFalloEnvioExterno(
        Curso $curso,
        Usuario $actor,
        array $contextoFallo,
        ?string $ipEmisor,
        Throwable $e,
    ): void {
        $errorDetalle = mb_substr($e->getMessage(), 0, 2000);

        DB::transaction(function () use ($curso, $actor, $contextoFallo, $ipEmisor, $e, $errorDetalle): void {
            ActaEnvio::updateOrCreate(
                [
                    'id_acta' => $contextoFallo['id_acta'],
                    'version' => $contextoFallo['version'],
                ],
                [
                    'id_curso'                 => $contextoFallo['id_curso'],
                    'cba_id_oracle'            => $contextoFallo['cba_id_oracle'],
                    'hash_contenido'           => $contextoFallo['hash_contenido'],
                    'estado_envio'             => ActaEnvio::ESTADO_FALLIDO,
                    'titulares_firmantes_ids'  => $contextoFallo['titulares_firmantes_ids'],
                    'id_usuario_actor'         => $actor->id_usuario,
                    'enviado_por_admin'        => $contextoFallo['enviado_por_admin'],
                    'ip_emisor'                => $ipEmisor,
                    'fecha_envio'              => now(),
                    'snapshot_alumnos'         => $contextoFallo['snapshot_alumnos'],
                    'cabecera_oracle_snapshot' => null,
                    'error_detalle'            => $errorDetalle,
                ],
            );

            $curso->registrarEventoActa(
                tipoEvento: 'ACTA_ENVIO_FALLIDO',
                actor: $actor,
                estadoAnterior: $contextoFallo['estado_acta_actual'],
                estadoNuevo: $contextoFallo['estado_acta_actual'],
                mensaje: "Fallo al enviar acta v{$contextoFallo['version']} a Intranet: {$errorDetalle}",
                payload: [
                    'version_intentada' => $contextoFallo['version'],
                    'cba_id_oracle'     => $contextoFallo['cba_id_oracle'],
                    'hash_contenido'    => $contextoFallo['hash_contenido'],
                    'exception_class'   => $e::class,
                    'error_detalle'     => $errorDetalle,
                    'ip_emisor'         => $ipEmisor,
                ],
                idActa: $contextoFallo['id_acta'],
            );
        });
    }
}
