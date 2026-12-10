<?php

declare(strict_types=1);

namespace App\Events\Curso;

use Illuminate\Foundation\Events\Dispatchable;

final class PreActaRecalculada
{
    use Dispatchable;

    public function __construct(
        public readonly int $idCurso,
        public readonly ?string $hashPreacta,
        public readonly ?string $estadoAnterior,
        public readonly string $estadoNuevo,
        public readonly int $incompletosCount,
    ) {}
}
