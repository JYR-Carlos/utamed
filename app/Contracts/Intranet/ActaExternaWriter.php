<?php

declare(strict_types=1);

namespace App\Contracts\Intranet;

use App\DTOs\Intranet\PayloadEnvioActaExterna;
use App\DTOs\Intranet\ResultadoEnvioActaExterna;

interface ActaExternaWriter
{
    /**
     * Transmite el acta hacia el sistema externo (Oracle/Intranet).
     *
     * - Si $payload->cbaIdOracle es null (v1): crea la cabecera abierta
     *   (CBA_FECHA_CIERRE = NULL) y retorna el nuevo cbaIdOracle con esCreacion = true.
     * - Si $payload->cbaIdOracle es entero (v2+): actualiza esa misma acta
     *   y confirma el mismo cbaIdOracle con esCreacion = false.
     */
    public function enviar(PayloadEnvioActaExterna $payload): ResultadoEnvioActaExterna;
}
