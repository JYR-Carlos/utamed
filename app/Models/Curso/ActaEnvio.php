<?php

namespace App\Models\Curso;

use App\Models\Base\Curso\BaseActaEnvio;
use App\Models\Usuario\Usuario;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Modelo ActaEnvio
 *
 * Extiende de BaseActaEnvio (auto-generado).
 * Snapshot histórico de cada transmisión del acta hacia Intranet/Oracle.
 */
class ActaEnvio extends BaseActaEnvio
{
    protected function casts(): array
    {
        return [
            'version'       => 'integer',
            'cba_id_oracle' => 'integer',
            'fecha_envio'   => 'datetime',
        ];
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(Usuario::class, 'id_usuario_actor', 'id_usuario');
    }
}