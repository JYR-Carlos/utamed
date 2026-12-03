<?php

namespace App\Enums\Curso;

enum EstadoActa: string
{
    case NO_ENVIADO = 'NO_ENVIADO';
    case PREACTA_CALCULADA = 'PREACTA_CALCULADA';
    case ENVIADO = 'ENVIADO';
    case DESACTUALIZADO = 'DESACTUALIZADO';
    case FIRMADO_INTRANET = 'FIRMADO_INTRANET';

    public static function fromRaw(?string $value): self
    {
        return match (mb_strtoupper(trim((string) $value))) {
            'PREACTA_CALCULADA' => self::PREACTA_CALCULADA,
            'ENVIADO', 'ENVIADA' => self::ENVIADO,
            'DESACTUALIZADO' => self::DESACTUALIZADO,
            'FIRMADO_INTRANET' => self::FIRMADO_INTRANET,
            default => self::NO_ENVIADO,
        };
    }
}
