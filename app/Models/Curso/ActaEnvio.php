<?php

namespace App\Models\Curso;

use App\Models\Base\Curso\BaseActaEnvio;
use App\Models\Usuario\Usuario;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Modelo ActaEnvio
 *
 * Extiende de BaseActaEnvio (auto-generado).
 * Snapshot histórico de cada transmisión del acta hacia Intranet/Oracle.
 */
class ActaEnvio extends BaseActaEnvio
{
    public const ESTADO_ENVIADO = 'ENVIADO';
    public const ESTADO_FALLIDO = 'FALLIDO';

    protected function casts(): array
    {
        return [
            'version'       => 'integer',
            'cba_id_oracle' => 'integer',
            'fecha_envio'   => 'datetime',
        ];
    }

    public function scopeExitosos(Builder $query): Builder
    {
        return $query->where('estado_envio', self::ESTADO_ENVIADO);
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(Usuario::class, 'id_usuario_actor', 'id_usuario');
    }
}