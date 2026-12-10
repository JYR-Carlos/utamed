<?php

declare(strict_types=1);

namespace App\Events\Curso;

use Illuminate\Foundation\Events\Dispatchable;

final class NotasMinimasRellenadas
{
    use Dispatchable;

    public function __construct(
        public readonly int $idCurso,
        public readonly ?int $idActor = null,
        public readonly bool $ejecutadoPorAdmin = false,
        public readonly int $totalRellenadas = 0,
    ) {}
}
