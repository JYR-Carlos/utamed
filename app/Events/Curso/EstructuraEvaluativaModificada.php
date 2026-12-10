<?php

declare(strict_types=1);

namespace App\Events\Curso;

use Illuminate\Foundation\Events\Dispatchable;

final class EstructuraEvaluativaModificada
{
    use Dispatchable;

    public function __construct(
        public readonly int $idCurso,
        public readonly string $motivo,
        public readonly ?int $idActor = null,
    ) {}
}
