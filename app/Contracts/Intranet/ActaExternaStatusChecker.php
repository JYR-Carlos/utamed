<?php

declare(strict_types=1);

namespace App\Contracts\Intranet;

use App\DTOs\Intranet\EstadoActaExterna;
use App\Exceptions\Intranet\OracleActaUnavailableException;
use App\Models\Curso\Acta;
use App\Models\Curso\Curso;

interface ActaExternaStatusChecker
{
    /**
     * Consulta en vivo el estado oficial del acta del curso en Oracle (REG_CAB_ACTA).
     *
     * @throws OracleActaUnavailableException Si Oracle no responde, hace timeout o falla la consulta.
     */
    public function consultarEstado(Curso $curso, ?Acta $acta = null): EstadoActaExterna;
}
