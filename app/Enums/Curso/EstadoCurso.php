<?php

namespace App\Enums\Curso;

enum EstadoCurso: string
{
    case ABIERTO = 'ABIERTO';
    case CERRADO = 'CERRADO';

    /**
     * Normaliza valores históricos ('activo', 'abierto', 'cerrado') de BD.
     */
    public static function fromRaw(?string $value): self
    {
        return match (mb_strtoupper(trim((string) $value))) {
            'CERRADO' => self::CERRADO,
            default   => self::ABIERTO,
        };
    }
}
