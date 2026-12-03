<?php

namespace App\Enums\Curso;

enum SituacionActa: string
{
    case INCOMPLETO = 'INCOMPLETO';
    case EXIMIDO = 'EXIMIDO';
    case A_EXAMEN = 'A_EXAMEN';
    case APROBADO_EXAMEN = 'APROBADO_EXAMEN';
    case REPROBADO_EXAMEN = 'REPROBADO_EXAMEN';
    case REPROBADO_NOTA = 'REPROBADO_NOTA';
    case REPROBADO_INASISTENCIA = 'REPROBADO_INASISTENCIA';
}
