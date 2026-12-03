<?php

namespace App\Exceptions;

use App\Models\Curso\Curso;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Se lanza al intentar modificar un curso cuyo estado interno es CERRADO
 * (o cuya acta ya fue firmada/cerrada oficialmente en Intranet/Oracle).
 *
 * Código HTTP 423 (Locked).
 */
class CursoCerradoException extends HttpException
{
    public const DEFAULT_MESSAGE = 'El curso está cerrado porque su acta oficial ya fue firmada en Intranet y se encuentra en modo solo lectura.';

    public function __construct(
        public readonly Curso $curso,
        ?string $message = null,
    ) {
        parent::__construct(423, $message ?? self::DEFAULT_MESSAGE);
    }
}
