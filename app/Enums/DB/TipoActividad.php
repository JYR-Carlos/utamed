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
}
