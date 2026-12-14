<?php

declare(strict_types=1);

namespace App\Services\Curso;

use App\Jobs\Curso\RecalcularPreActaCursoJob;
use App\Models\Curso\Curso;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Servicio de solo lectura para inspeccionar el estado de la cola (`jobs` y `failed_jobs`)
 * tanto a nivel de un curso específico como en el monitor global de administración.
 */
class ActaColaQueryService
{
    /**
     * Clases de jobs asociadas al dominio de Actas y Pre-Actas.
     *
     * @var array<int, class-string>
     */
    private const ACTA_JOB_CLASSES = [
        RecalcularPreActaCursoJob::class,
    ];

    /**
     * Retorna el estado actual de los jobs de actas (pendientes/en proceso y fallidos)
     * filtrados exclusivamente para un curso específico.
     *
     * @return array{
     *   tiene_pendientes: bool,
     *   en_proceso: bool,
     *   pendientes_count: int,
     *   fallidos_count: int,
     *   pendientes: array<int, array<string, mixed>>,
     *   fallidos: array<int, array<string, mixed>>
     * }
     */
    public function estadoColaParaCurso(int $idCurso, int $limiteFallidos = 10): array
    {
        $pendientes = [];
        $enProceso = false;

        foreach (DB::table($this->jobsTable())->orderBy('id')->get() as $row) {
            $meta = $this->extraerMetadatosPayload((string) $row->payload);
            if (! $meta['es_acta'] || $meta['id_curso'] !== $idCurso) {
                continue;
            }

            $procesando = $row->reserved_at !== null;
            if ($procesando) {
                $enProceso = true;
            }

            $pendientes[] = $this->formatearPendiente($row, $meta, null);
        }

        $fallidos = [];
        foreach (DB::table($this->failedJobsTable())->orderByDesc('failed_at')->orderByDesc('id')->get() as $row) {
            $meta = $this->extraerMetadatosPayload((string) $row->payload);
            if (! $meta['es_acta'] || $meta['id_curso'] !== $idCurso) {
                continue;
            }

            $fallidos[] = $this->formatearFallido($row, $meta, null);
            if (count($fallidos) >= $limiteFallidos) {
                break;
            }
        }

        return [
            'tiene_pendientes' => $pendientes !== [],
            'en_proceso'       => $enProceso,
            'pendientes_count' => count($pendientes),
            'fallidos_count'   => count($fallidos),
            'pendientes'       => $pendientes,
            'fallidos'         => $fallidos,
        ];
    }

    /**
     * Lista los trabajos pendientes/procesando (`jobs`) y fallidos (`failed_jobs`).
     *
     * @param  bool  $soloActas  Por defecto true: muestra únicamente jobs de actas.
     * @param  int   $limite     Máximo de filas por bloque (pendientes y fallidos).
     * @return array{
     *   solo_actas: bool,
     *   resumen: array{pendientes: int, procesando: int, fallidos: int},
     *   pendientes: array<int, array<string, mixed>>,
     *   fallidos: array<int, array<string, mixed>>
     * }
     */
    public function listarColaGlobal(bool $soloActas = true, int $limite = 50): array
    {
        $pendientesRaw = [];
        $fallidosRaw = [];
        $cursoIds = [];

        foreach (DB::table($this->jobsTable())->orderBy('id')->get() as $row) {
            $meta = $this->extraerMetadatosPayload((string) $row->payload);
            if ($soloActas && ! $meta['es_acta']) {
                continue;
            }

            $pendientesRaw[] = ['row' => $row, 'meta' => $meta];
            if ($meta['id_curso'] !== null) {
                $cursoIds[$meta['id_curso']] = true;
            }

            if (count($pendientesRaw) >= $limite) {
                break;
            }
        }

        foreach (DB::table($this->failedJobsTable())->orderByDesc('failed_at')->orderByDesc('id')->get() as $row) {
            $meta = $this->extraerMetadatosPayload((string) $row->payload);
            if ($soloActas && ! $meta['es_acta']) {
                continue;
            }

            $fallidosRaw[] = ['row' => $row, 'meta' => $meta];
            if ($meta['id_curso'] !== null) {
                $cursoIds[$meta['id_curso']] = true;
            }

            if (count($fallidosRaw) >= $limite) {
                break;
            }
        }

        $cursosPorId = $this->cargarResumenCursos(array_keys($cursoIds));

        $pendientes = [];
        $procesandoCount = 0;

        foreach ($pendientesRaw as $item) {
            $cursoInfo = $item['meta']['id_curso'] !== null
                ? ($cursosPorId[$item['meta']['id_curso']] ?? null)
                : null;

            $fila = $this->formatearPendiente($item['row'], $item['meta'], $cursoInfo);
            if ($fila['estado'] === 'procesando') {
                $procesandoCount++;
            }
            $pendientes[] = $fila;
        }

        $fallidos = [];
        foreach ($fallidosRaw as $item) {
            $cursoInfo = $item['meta']['id_curso'] !== null
                ? ($cursosPorId[$item['meta']['id_curso']] ?? null)
                : null;

            $fallidos[] = $this->formatearFallido($item['row'], $item['meta'], $cursoInfo);
        }

        return [
            'solo_actas' => $soloActas,
            'resumen'    => [
                'pendientes' => count($pendientes),
                'procesando' => $procesandoCount,
                'fallidos'   => count($fallidos),
            ],
            'pendientes' => $pendientes,
            'fallidos'   => $fallidos,
        ];
    }

    /**
     * Extrae de forma segura (sin `unserialize()`) el tipo de job, si pertenece a Actas
     * y el `id_curso` objetivo cuando corresponde.
     *
     * @return array{job: string, es_acta: bool, id_curso: ?int, uuid: ?string}
     */
    public function extraerMetadatosPayload(string $payloadJson): array
    {
        $decoded = json_decode($payloadJson, true);
        if (! is_array($decoded)) {
            return [
                'job'      => 'Desconocido',
                'es_acta'  => false,
                'id_curso' => null,
                'uuid'     => null,
            ];
        }

        $commandName = (string) ($decoded['data']['commandName'] ?? $decoded['displayName'] ?? $decoded['job'] ?? 'Desconocido');
        $esActa = in_array($commandName, self::ACTA_JOB_CLASSES, true);
        $uuid = isset($decoded['uuid']) && is_string($decoded['uuid']) ? $decoded['uuid'] : null;

        $idCurso = null;
        if (isset($decoded['data']['command']) && is_string($decoded['data']['command'])) {
            if (preg_match('/s:\d+:"(?:\x00[^\x00]+\x00)?idCurso";i:(\d+);/', $decoded['data']['command'], $matches) === 1) {
                $idCurso = (int) $matches[1];
            }
        }

        if ($idCurso === null) {
            $candidato = $decoded['id_curso']
                ?? $decoded['data']['idCurso']
                ?? $decoded['data']['id_curso']
                ?? null;

            if (is_numeric($candidato)) {
                $idCurso = (int) $candidato;
            }
        }

        return [
            'job'      => $commandName,
            'es_acta'  => $esActa,
            'id_curso' => $idCurso,
            'uuid'     => $uuid,
        ];
    }

    /**
     * @param  array{job: string, es_acta: bool, id_curso: ?int, uuid: ?string}  $meta
     * @param  array<string, mixed>|null  $cursoInfo
     * @return array<string, mixed>
     */
    private function formatearPendiente(stdClass $row, array $meta, ?array $cursoInfo): array
    {
        $procesando = $row->reserved_at !== null;

        return [
            'id'           => (int) $row->id,
            'uuid'         => $meta['uuid'],
            'queue'        => (string) $row->queue,
            'job'          => $meta['job'],
            'es_acta'      => $meta['es_acta'],
            'id_curso'     => $meta['id_curso'],
            'curso'        => $cursoInfo,
            'estado'       => $procesando ? 'procesando' : 'pendiente',
            'attempts'     => (int) $row->attempts,
            'reserved_at'  => $row->reserved_at !== null ? Carbon::createFromTimestamp((int) $row->reserved_at)->toIso8601String() : null,
            'available_at' => Carbon::createFromTimestamp((int) $row->available_at)->toIso8601String(),
            'created_at'   => Carbon::createFromTimestamp((int) $row->created_at)->toIso8601String(),
        ];
    }

    /**
     * @param  array{job: string, es_acta: bool, id_curso: ?int, uuid: ?string}  $meta
     * @param  array<string, mixed>|null  $cursoInfo
     * @return array<string, mixed>
     */
    private function formatearFallido(stdClass $row, array $meta, ?array $cursoInfo): array
    {
        $exceptionText = (string) ($row->exception ?? '');
        $primeraLinea = trim((string) strtok($exceptionText, "\r\n"));

        return [
            'id'            => (int) $row->id,
            'uuid'          => (string) $row->uuid,
            'connection'    => (string) $row->connection,
            'queue'         => (string) $row->queue,
            'job'           => $meta['job'],
            'es_acta'       => $meta['es_acta'],
            'id_curso'      => $meta['id_curso'],
            'curso'         => $cursoInfo,
            'error_resumen' => $primeraLinea !== '' ? $primeraLinea : 'Error sin detalle registrado.',
            'failed_at'     => $row->failed_at !== null ? Carbon::parse((string) $row->failed_at)->toIso8601String() : null,
        ];
    }

    /**
     * @param  array<int, int>  $cursoIds
     * @return array<int, array<string, mixed>>
     */
    private function cargarResumenCursos(array $cursoIds): array
    {
        if ($cursoIds === []) {
            return [];
        }

        return Curso::with(['asignacionPlan.asignatura'])
            ->whereIn('id_curso', $cursoIds)
            ->get()
            ->mapWithKeys(static function (Curso $curso): array {
                $asignatura = $curso->asignacionPlan?->asignatura;

                return [
                    (int) $curso->id_curso => [
                        'id_curso'          => (int) $curso->id_curso,
                        'cod_curso'         => $curso->cod_curso,
                        'nombre'            => $curso->nombre,
                        'letra_grupo'       => $curso->letra_grupo,
                        'cod_asignatura'    => $asignatura?->cod_asignatura,
                        'nombre_asignatura' => $asignatura?->nombre,
                        'estado_acta'       => $curso->estado_acta,
                        'estado_interno'    => $curso->estado_interno,
                    ],
                ];
            })
            ->all();
    }

    private function jobsTable(): string
    {
        return (string) config('queue.connections.database.table', 'jobs');
    }

    private function failedJobsTable(): string
    {
        return (string) config('queue.failed.table', 'failed_jobs');
    }
}
