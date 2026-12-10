<?php

declare(strict_types=1);

namespace App\Events\Curso;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class ActaFirmaExternaDetectada
{
    use Dispatchable;
    use SerializesModels;

    public function __construct(
        public readonly int $idCurso,
        public readonly ?int $cbaIdOracle,
        public readonly ?string $fechaFirmaExterna,
        public readonly ?string $fechaEnvioRegistraduria,
        public readonly ?int $idUsuarioActor,
    ) {}
}
