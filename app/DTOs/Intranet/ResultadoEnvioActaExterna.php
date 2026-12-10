<?php

declare(strict_types=1);

namespace App\DTOs\Intranet;

final readonly class ResultadoEnvioActaExterna
{
    /**
     * @param  array<string, mixed>  $cabeceraOracleSnapshot
     * @param  array<string, mixed>  $metadata
     */
    public function __construct(
        public int $cbaIdOracle,
        public bool $esCreacion,
        public array $cabeceraOracleSnapshot = [],
        public array $metadata = [],
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'cba_id_oracle'            => $this->cbaIdOracle,
            'es_creacion'              => $this->esCreacion,
            'cabecera_oracle_snapshot' => $this->cabeceraOracleSnapshot,
            'metadata'                 => $this->metadata,
        ];
    }
}
