<?php

namespace App\Models\Curso;

use App\Enums\Curso\EstadoActa;
use App\Models\Base\Curso\BaseActa;

/**
 * Modelo Acta
 *
 * Extiende de BaseActa (auto-generado).
 * Representa el estado consolidado del acta del curso y su vínculo con Oracle.
 */
class Acta extends BaseActa
{
    protected function casts(): array
    {
        return [
            'version_actual'                    => 'integer',
            'cba_id_oracle'                     => 'integer',
            'cur_codigo_oracle'                 => 'integer',
            'fecha_primer_envio'                => 'datetime',
            'fecha_ultimo_envio'                => 'datetime',
            'fecha_ultima_preacta'              => 'datetime',
            'fecha_firma_externa'               => 'datetime',
            'fecha_envio_registraduria'         => 'datetime',
            'fecha_ultima_verificacion_externa' => 'datetime',
        ];
    }

    public function estadoActaEnum(): EstadoActa
    {
        return EstadoActa::fromRaw($this->estado_acta);
    }

    public function idCursoParaBloqueo(): ?int
    {
        return is_numeric($this->id_curso) ? (int) $this->id_curso : null;
    }
}