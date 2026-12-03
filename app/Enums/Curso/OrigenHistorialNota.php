<?php

namespace App\Enums\Curso;

enum OrigenHistorialNota: string
{
    case EVALUACION_DOCENTE = 'EVALUACION_DOCENTE';
    case AJUSTE_DECIMAS = 'AJUSTE_DECIMAS';
    case RECALCULO_INDIVIDUAL = 'RECALCULO_INDIVIDUAL';
    case RELLENO_MINIMA = 'RELLENO_MINIMA';
}
