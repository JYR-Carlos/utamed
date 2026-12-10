<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\Models\Curso\Curso;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Se lanza cuando un curso aún no cumple las precondiciones obligatorias
 * para emitir o reenviar su acta hacia Oracle/Intranet.
 *
 * Código HTTP 422 (Unprocessable Entity).
 */
class ActaNoEnviableException extends HttpException
{
    /**
     * @param  array<string, mixed>  $errores
     */
    public function __construct(
        public readonly Curso $curso,
        public readonly array $errores,
        ?string $message = null,
    ) {
        parent::__construct(422, $message ?? $this->construirMensajeResumen($errores));
    }

    public function sugiereRellenoMinimas(): bool
    {
        return !empty($this->errores['notas_sumativas_faltantes'])
            || !empty($this->errores['examenes_pendientes']);
    }

    /**
     * @return array{
     *   code: string,
     *   id_curso: int,
     *   message: string,
     *   sugiere_relleno_minimas: bool,
     *   errores: array<string, mixed>
     * }
     */
    public function toArray(): array
    {
        return [
            'code'                    => 'ACTA_NO_ENVIABLE',
            'id_curso'                => (int) $this->curso->id_curso,
            'message'                 => $this->getMessage(),
            'sugiere_relleno_minimas' => $this->sugiereRellenoMinimas(),
            'errores'                 => $this->errores,
        ];
    }

    /**
     * @param  array<string, mixed>  $errores
     */
    private function construirMensajeResumen(array $errores): string
    {
        $motivos = [];

        if (!empty($errores['componente_acta'])) {
            $motivos[] = (string) ($errores['componente_acta']['mensaje'] ?? 'No existe un único componente que genere acta.');
        }

        if (!empty($errores['sin_inscritos'])) {
            $motivos[] = (string) ($errores['sin_inscritos']['mensaje'] ?? 'El curso no tiene estudiantes inscritos.');
        }

        if (!empty($errores['titular_firmante'])) {
            $motivos[] = (string) ($errores['titular_firmante']['mensaje'] ?? 'No existe un docente titular firmante con RUT válido.');
        }

        if (!empty($errores['sumativas_ponderacion'])) {
            $componentes = collect($errores['sumativas_ponderacion'])
                ->map(fn (array $c): string => "{$c['tipo_componente']} ({$c['suma_actual']}%/{$c['esperado']}%)")
                ->implode(', ');
            $motivos[] = "Las evaluaciones sumativas visibles deben sumar 100%: {$componentes}.";
        }

        if (!empty($errores['notas_sumativas_faltantes'])) {
            $count = count($errores['notas_sumativas_faltantes']);
            $motivos[] = "Existen {$count} estudiante(s) con calificaciones sumativas pendientes.";
        }

        if (!empty($errores['examenes_pendientes'])) {
            $count = count($errores['examenes_pendientes']);
            $motivos[] = "Existen {$count} estudiante(s) en situación A_EXAMEN sin nota de examen registrada.";
        }

        if (!empty($errores['preacta_inconsistente'])) {
            $motivos[] = (string) ($errores['preacta_inconsistente']['mensaje'] ?? 'El cálculo de pre-acta se encuentra incompleto o inconsistente.');
        }

        $resumen = $motivos !== []
            ? 'No es posible enviar el acta: ' . implode(' ', $motivos)
            : 'El curso no cumple las condiciones mínimas para enviar el acta.';

        if (!empty($errores['notas_sumativas_faltantes']) || !empty($errores['examenes_pendientes'])) {
            $resumen .= ' Complete las calificaciones pendientes manualmente o ejecute la acción de relleno con nota mínima 1.0 (rellenarNotasFaltantesConMinima) antes de enviar el acta.';
        }

        return $resumen;
    }
}
