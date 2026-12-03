<?php

namespace App\Enums\DB;

/**
 * Enum TipoActividad
 * 
 * Generado automáticamente desde PostgreSQL ENUM en schema 'agenda'
 * NO EDITAR MANUALMENTE - Se regenera en cada ejecución
 */
enum TipoActividad: string
{
  case SUMATIVA = 'SUMATIVA';
  case FORMATIVA = 'FORMATIVA';
  case EXAMEN = 'EXAMEN';

  /**
   * Indica si la actividad se evalúa con calificación numérica (1.0–7.0)
   * y admite rúbrica cuantitativa. Las actividades FORMATIVA son cualitativas.
   */
  public function esEvaluacionNumerica(): bool
  {
    return $this === self::SUMATIVA || $this === self::EXAMEN;
  }
}
