<?php

namespace App\DTOs\Curso;

use App\Enums\Curso\EstadoActa;
use App\Models\Curso\Acta;

/**
 * Contrato inmutable retornado por CalculoActaCursoService::recalcularParaCurso().
 * Consumido por el pipeline reactivo (Fase C) y el servicio de envío (Fase D).
 */
final readonly class ResultadoCalculoPreActa
{
    /**
     * @param  array<int, string>  $advertencias
     */
    public function __construct(
        public ?Acta $acta,
        public ?string $hashActual,
        public ?EstadoActa $estadoAnterior,
        public EstadoActa $estadoNuevo,
        public int $totalInscritos,
        public int $incompletosCount,
        public int $aExamenSinNotaCount,
        public int $examenesAnulados,
        public int $examenesRehabilitados,
        public bool $omitidoPorCursoCerrado,
        public bool $cambioEstadoActa,
        public array $advertencias = [],
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id_acta' => $this->acta?->id_acta,
            'hash_actual' => $this->hashActual,
            'estado_anterior' => $this->estadoAnterior?->value,
            'estado_nuevo' => $this->estadoNuevo->value,
            'total_inscritos' => $this->totalInscritos,
            'incompletos_count' => $this->incompletosCount,
            'a_examen_sin_nota_count' => $this->aExamenSinNotaCount,
            'examenes_anulados' => $this->examenesAnulados,
            'examenes_rehabilitados' => $this->examenesRehabilitados,
            'omitido_por_curso_cerrado' => $this->omitidoPorCursoCerrado,
            'cambio_estado_acta' => $this->cambioEstadoActa,
            'advertencias' => $this->advertencias,
        ];
    }
}
