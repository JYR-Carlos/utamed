<?php

namespace App\Models\Base\Curso;

use App\Models\BaseModel as CustomBaseModel;
use Awobaz\Compoships\Compoships;
use App\Extensions\Compoships\BelongsTo;

/**
 * Clase Base generada automáticamente
 * NO EDITAR - Se sobrescribe al regenerar
 */
abstract class BaseActa extends CustomBaseModel
{
    use Compoships;
    public $timestamps = false;
    protected $connection = 'pgsql';
    protected $table = 'acta';
    protected $primaryKey = 'id_acta';
    public $incrementing = true;

    protected $fillable = [
        'id_curso',
        'id_componente',
        'cba_id_oracle',
        'cur_codigo_oracle',
        'estado_acta',
        'version_actual',
        'hash_preacta_actual',
        'hash_ultimo_envio',
        'fecha_primer_envio',
        'fecha_ultimo_envio',
        'fecha_ultima_preacta',
        'fecha_firma_externa',
        'fecha_envio_registraduria',
        'fecha_ultima_verificacion_externa',
        'cabecera_oracle_cache'
    ];

    protected $casts = [
        'cabecera_oracle_cache' => 'array'
    ];

    // Relaciones

    public function curso()
    {
        $instance = new \App\Models\Curso\Curso();
        return new BelongsTo($instance->newQuery(), $this, 'id_curso', 'id_curso', 'curso');
    }

    public function componente()
    {
        $instance = new \App\Models\Curso\Componente();
        return new BelongsTo($instance->newQuery(), $this, 'id_componente', 'id_componente', 'componente');
    }

    // Relaciones inversas

    public function actaEnvios()
    {
        return $this->hasMany(\App\Models\Curso\ActaEnvio::class, 'id_acta', 'id_acta');
    }

    public function actaEventoLoges()
    {
        return $this->hasMany(\App\Models\Curso\ActaEventoLog::class, 'id_acta', 'id_acta');
    }

}
