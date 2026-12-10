<?php

declare(strict_types=1);

namespace App\Services\Intranet;

use App\Contracts\Intranet\ActaExternaWriter;
use App\DTOs\Intranet\PayloadEnvioActaExterna;
use App\DTOs\Intranet\ResultadoEnvioActaExterna;
use RuntimeException;

class UnconfiguredActaExternaWriter implements ActaExternaWriter
{
    public function enviar(PayloadEnvioActaExterna $payload): ResultadoEnvioActaExterna
    {
        throw new RuntimeException(
            'El adaptador de escritura de actas hacia Oracle/Intranet (ActaExternaWriter) '
            . 'aún no está configurado. Implemente y registre el adaptador definitivo de FEAT-05 Sub-bloques 2–4.'
        );
    }
}
