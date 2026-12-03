<?php

namespace App\Models\Curso;

use App\Models\Base\Curso\BaseActaEventoLog;
use App\Models\Usuario\Usuario;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Modelo ActaEventoLog
 *
 * Extiende de BaseActaEventoLog (auto-generado).
 * Bitácora de hitos del ciclo de vida del curso y sus actas.
 */
class ActaEventoLog extends BaseActaEventoLog
{
    protected function casts(): array
    {
        return [
            'fecha_evento' => 'datetime',
        ];
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(Usuario::class, 'id_usuario_actor', 'id_usuario');
    }
}