<?php

declare(strict_types=1);

namespace App\Events\Curso;

use Illuminate\Foundation\Events\Dispatchable;

final class AsistenciaCursoModificada
{
    use Dispatchable;

    public function __construct(
        public readonly int $idCurso,
        public readonly ?int $idClase = null,
        public readonly ?int $idActor = null,
    ) {}
}
