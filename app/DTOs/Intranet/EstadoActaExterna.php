<?php

declare(strict_types=1);

namespace App\DTOs\Intranet;

use Carbon\CarbonInterface;

final readonly class EstadoActaExterna
{
    /**
     * @param array<string, mixed> $cabeceraRaw Fila cruda normalizada (claves en MAYÚSCULAS) de REG_CAB_ACTA
     */
    public function __construct(
        public bool $existeEnOracle,
        public ?int $cbaIdOracle,
        public ?int $curCodigoOracle,
        public bool $firmadaEnIntranet,
        public bool $enviadaARegistraduria,
        public ?CarbonInterface $fechaFirmaExterna,
        public ?CarbonInterface $fechaEnvioRegistraduria,
        public array $cabeceraRaw = [],
    ) {}

    public static function noEncontrada(?int $curCodigoOracle = null, ?int $cbaIdOracle = null): self
    {
        return new self(
            existeEnOracle: false,
            cbaIdOracle: $cbaIdOracle,
            curCodigoOracle: $curCodigoOracle,
            firmadaEnIntranet: false,
            enviadaARegistraduria: false,
            fechaFirmaExterna: null,
            fechaEnvioRegistraduria: null,
            cabeceraRaw: [],
        );
    }

    /**
     * Indica si el acta ya se encuentra oficialmente cerrada en el sistema externo
     * (por firma en Intranet o por envío confirmado a Registraduría).
     */
    public function estaCerradaOficialmente(): bool
    {
        return $this->firmadaEnIntranet || $this->enviadaARegistraduria;
    }

    /**
     * Serialización normalizada y determinista para persistir en
     * `curso.acta.cabecera_oracle_cache` (columna jsonb).
     *
     * @return array<string, mixed>
     */
    public function toCacheArray(): array
    {
        return [
            'existe_en_oracle'          => $this->existeEnOracle,
            'cba_id_oracle'             => $this->cbaIdOracle,
            'cur_codigo_oracle'         => $this->curCodigoOracle,
            'firmada_en_intranet'       => $this->firmadaEnIntranet,
            'enviada_a_registraduria'   => $this->enviadaARegistraduria,
            'cerrada_oficialmente'      => $this->estaCerradaOficialmente(),
            'fecha_firma_externa'       => $this->fechaFirmaExterna?->toIso8601String(),
            'fecha_envio_registraduria' => $this->fechaEnvioRegistraduria?->toIso8601String(),
            'cabecera_raw'              => $this->normalizarValoresRaw($this->cabeceraRaw),
        ];
    }

    /**
     * Garantiza que cualquier valor en cabeceraRaw sea JSON-safe (UTF-8 limpio, fechas ISO-8601).
     *
     * @param array<string, mixed> $raw
     * @return array<string, mixed>
     */
    private function normalizarValoresRaw(array $raw): array
    {
        $normalizado = [];

        foreach ($raw as $key => $value) {
            if ($value instanceof \DateTimeInterface) {
                $normalizado[(string) $key] = $value->format(\DateTimeInterface::ATOM);
            } elseif (is_string($value)) {
                $normalizado[(string) $key] = trim($value);
            } elseif (is_scalar($value) || $value === null) {
                $normalizado[(string) $key] = $value;
            } elseif (is_array($value)) {
                $normalizado[(string) $key] = $this->normalizarValoresRaw($value);
            } else {
                $normalizado[(string) $key] = (string) $value;
            }
        }

        return $normalizado;
    }
}
