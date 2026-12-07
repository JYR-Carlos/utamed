<?php

namespace App\Models\Agenda;

use App\Models\Base\Agenda\BaseHistorialNota;
use App\Models\Usuario\Usuario;
use App\Traits\BloqueablePorCursoCerrado;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Modelo HistorialNota
 *
 * Extiende de BaseHistorialNota (auto-generado).
 * Auditoría inmutable de cambios de nota (sumativas, exámenes, décimas y rellenos con 1.0).
 */
class HistorialNota extends BaseHistorialNota
{
    use BloqueablePorCursoCerrado;
    protected function casts(): array
    {
        return [
            'nota_anterior'      => 'float',
            'nota_nueva'         => 'float',
            'decimas_anteriores' => 'float',
            'decimas_nuevas'     => 'float',
            'fecha_cambio'       => 'datetime',
        ];
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(Usuario::class, 'id_usuario_actor', 'id_usuario');
    }
}