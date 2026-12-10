<?php

namespace App\Services\Curso;

use App\Enums\Curso\SituacionActa;
use App\Models\Curso\InscripcionCurso;

/**
 * Generador puro y determinístico de la huella digital SHA-256 de una pre-acta.
 */
class ActaDigestBuilder
{
    /**
     * Construye el vector canónico normalizado y ordenado por `id_estudiante` ASC,
     * filtrando únicamente registros con `estado_inscripcion = 'INSCRITO'` (cuando se informa).
     *
     * @param  iterable<int, InscripcionCurso|array<string, mixed>>  $registros
     * @param  array<int, ?int>  $insIdsPorEstudiante  Mapa pre-cargado [id_estudiante => ?int] para evitar N+1.
     * @return list<array{
     *   id_estudiante: int,
     *   ins_id: ?int,
     *   pp: ?string,
     *   np: ?string,
     *   nota_examen_efectiva: ?string,
     *   examen_anulado: bool,
     *   asistencia: ?string,
     *   pf: ?string,
     *   situacion: ?string,
     *   pendientes: int
     * }>
     */
    public function construirVectorCanonico(iterable $registros, array $insIdsPorEstudiante = []): array
    {
        $vector = [];

        foreach ($registros as $registro) {
            if (! $this->esInscrito($registro)) {
                continue;
            }

            $idEstudiante = $this->extraerIdEstudiante($registro);
            $insId = $this->resolverInsId($registro, $idEstudiante, $insIdsPorEstudiante);

            $pp = $this->leerCampo($registro, ['pp', 'promedio_parcial']);
            $np = $this->leerCampo($registro, ['np', 'nota_presentacion']);
            $notaExamen = $this->leerCampo($registro, ['nota_examen']);
            $examenAnulado = (bool) $this->leerCampo($registro, ['examen_anulado'], false);
            $asistencia = $this->leerCampo($registro, ['asistencia', 'porcentaje_asistencia']);
            $pf = $this->leerCampo($registro, ['pf', 'promedio_final']);
            $situacion = $this->leerCampo($registro, ['situacion', 'situacion_acta']);
            $pendientes = (int) $this->leerCampo($registro, ['pendientes', 'notas_pendientes_count'], 0);

            $vector[] = [
                'id_estudiante' => $idEstudiante,
                'ins_id' => $insId,
                'pp' => $this->formatearDecimal($pp, 1),
                'np' => $this->formatearDecimal($np, 1),
                'nota_examen_efectiva' => ($examenAnulado || $notaExamen === null)
                    ? null
                    : $this->formatearDecimal($notaExamen, 1),
                'examen_anulado' => $examenAnulado,
                'asistencia' => $this->formatearDecimal($asistencia, 2),
                'pf' => $this->formatearDecimal($pf, 1),
                'situacion' => $situacion instanceof SituacionActa
                    ? $situacion->value
                    : ($situacion !== null ? (string) $situacion : null),
                'pendientes' => $pendientes,
            ];
        }

        usort($vector, static fn (array $a, array $b): int => $a['id_estudiante'] <=> $b['id_estudiante']);

        return $vector;
    }

    /**
     * Serializa el vector canónico con JSON determinístico y retorna su SHA-256 hexadecimal (64 chars).
     *
     * @param  iterable<int, InscripcionCurso|array<string, mixed>>  $registros
     * @param  array<int, ?int>  $insIdsPorEstudiante
     */
    public function calcularHash(iterable $registros, array $insIdsPorEstudiante = []): string
    {
        $vector = $this->construirVectorCanonico($registros, $insIdsPorEstudiante);

        $json = json_encode(
            $vector,
            JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR
        );

        return hash('sha256', $json);
    }

    /**
     * @param  InscripcionCurso|array<string, mixed>  $registro
     */
    private function esInscrito(InscripcionCurso|array $registro): bool
    {
        if ($registro instanceof InscripcionCurso) {
            return mb_strtoupper(trim((string) $registro->estado_inscripcion), 'UTF-8') === 'INSCRITO';
        }

        if (! array_key_exists('estado_inscripcion', $registro)) {
            return true;
        }

        return mb_strtoupper(trim((string) $registro['estado_inscripcion']), 'UTF-8') === 'INSCRITO';
    }

    /**
     * @param  InscripcionCurso|array<string, mixed>  $registro
     */
    private function extraerIdEstudiante(InscripcionCurso|array $registro): int
    {
        return $registro instanceof InscripcionCurso
            ? (int) $registro->id_estudiante
            : (int) ($registro['id_estudiante'] ?? 0);
    }

    /**
     * @param  InscripcionCurso|array<string, mixed>  $registro
     * @param  array<int, ?int>  $insIdsPorEstudiante
     */
    private function resolverInsId(InscripcionCurso|array $registro, int $idEstudiante, array $insIdsPorEstudiante): ?int
    {
        if (array_key_exists($idEstudiante, $insIdsPorEstudiante)) {
            return $this->normalizarEnteroPositivo($insIdsPorEstudiante[$idEstudiante]);
        }

        if ($registro instanceof InscripcionCurso) {
            return $this->normalizarEnteroPositivo($registro->ins_id);
        }

        if (array_key_exists('ins_id', $registro)) {
            return $this->normalizarEnteroPositivo($registro['ins_id']);
        }

        return $this->normalizarEnteroPositivo($registro['cod_inscripcion_uta'] ?? null);
    }

    /**
     * @param  InscripcionCurso|array<string, mixed>  $registro
     * @param  list<string>  $claves
     */
    private function leerCampo(InscripcionCurso|array $registro, array $claves, mixed $default = null): mixed
    {
        foreach ($claves as $clave) {
            if ($registro instanceof InscripcionCurso) {
                if (isset($registro->{$clave}) || $registro->{$clave} !== null) {
                    return $registro->{$clave};
                }
            } elseif (array_key_exists($clave, $registro)) {
                return $registro[$clave];
            }
        }

        return $default;
    }

    private function normalizarEnteroPositivo(mixed $valor): ?int
    {
        if ($valor === null || $valor === '' || ! is_numeric($valor)) {
            return null;
        }

        $entero = (int) $valor;

        return $entero > 0 ? $entero : null;
    }

    private function formatearDecimal(mixed $valor, int $decimales): ?string
    {
        if ($valor === null || $valor === '') {
            return null;
        }

        $redondeado = round((float) $valor, $decimales, PHP_ROUND_HALF_UP);

        return number_format($redondeado, $decimales, '.', '');
    }
}
