<?php

namespace App\Models\Base\Curso;

use App\Models\BaseModel as CustomBaseModel;
use Awobaz\Compoships\Compoships;
use App\Extensions\Compoships\BelongsTo;

/**
 * Clase Base generada automáticamente
 * NO EDITAR - Se sobrescribe al regenerar
 */
abstract class BaseActaEnvio extends CustomBaseModel
{
    use Compoships;
    public $timestamps = false;
    protected $connection = 'pgsql';
    protected $table = 'acta_envio';
    protected $primaryKey = 'id_acta_envio';
    public $incrementing = true;

    protected $fillable = [
        'id_acta',
        'id_curso',
        'version',
        'cba_id_oracle',
        'hash_contenido',
        'estado_envio',
        'titulares_firmantes_ids',
        'id_usuario_actor',
        'enviado_por_admin',
        'ip_emisor',
        'fecha_envio',
        'snapshot_alumnos',
        'cabecera_oracle_snapshot',
        'error_detalle'
    ];

    protected $casts = [
        'titulares_firmantes_ids' => 'array',
        'enviado_por_admin' => 'boolean',
        'snapshot_alumnos' => 'array',
        'cabecera_oracle_snapshot' => 'array'
    ];

    // Relaciones

    public function acta()
    {
        $instance = new \App\Models\Curso\Acta();
        return new BelongsTo($instance->newQuery(), $this, 'id_acta', 'id_acta', 'acta');
    }

    public function curso()
    {
        $instance = new \App\Models\Curso\Curso();
        return new BelongsTo($instance->newQuery(), $this, 'id_curso', 'id_curso', 'curso');
    }

    public function usuario()
    {
        $instance = new \App\Models\Usuario\Usuario();
        return new BelongsTo($instance->newQuery(), $this, 'id_usuario_actor', 'id_usuario', 'usuario');
    }

}
