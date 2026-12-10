<?php

declare(strict_types=1);

namespace App\Events\Curso;

use Illuminate\Foundation\Events\Dispatchable;

final class NotaCursoModificada
{
    use Dispatchable;

    public function __construct(
        public readonly int $idCurso,
        public readonly int $idActividad,
        public readonly ?int $idEstudiante,
        public readonly ?int $idActor = null,
    ) {}
}
