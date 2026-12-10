<?php

declare(strict_types=1);

namespace App\Exceptions\Intranet;

use RuntimeException;
use Throwable;

class OracleActaUnavailableException extends RuntimeException
{
    public function __construct(
        public readonly int $idCurso,
        public readonly ?int $cbaIdOracle = null,
        public readonly ?int $curCodigoOracle = null,
        string $message = 'No fue posible verificar el estado oficial del acta en Intranet (Oracle).',
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 503, $previous);
    }
}
