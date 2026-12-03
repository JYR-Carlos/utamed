<?php

namespace App\Models\Base\Curso;

use App\Models\BaseModel as CustomBaseModel;
use Awobaz\Compoships\Compoships;
use App\Extensions\Compoships\BelongsTo;

/**
 * Clase Base generada automáticamente
 * NO EDITAR - Se sobrescribe al regenerar
 */
abstract class BaseActaEventoLog extends CustomBaseModel
{
    use Compoships;
    public $timestamps = false;
    protected $connection = 'pgsql';
    protected $table = 'acta_evento_log';
    protected $primaryKey = 'id_acta_evento_log';
    public $incrementing = true;

    protected $fillable = [
        'id_curso',
        'id_acta',
        'tipo_evento',
        'estado_anterior',
        'estado_nuevo',
        'id_usuario_actor',
        'titulares_firmantes_ids',
        'ejecutado_por_admin',
        'mensaje',
        'payload',
        'fecha_evento'
    ];

    protected $casts = [
        'titulares_firmantes_ids' => 'array',
        'ejecutado_por_admin' => 'boolean',
        'payload' => 'array'
    ];

    // Relaciones

    public function curso()
    {
        $instance = new \App\Models\Curso\Curso();
        return new BelongsTo($instance->newQuery(), $this, 'id_curso', 'id_curso', 'curso');
    }

    public function acta()
    {
        $instance = new \App\Models\Curso\Acta();
        return new BelongsTo($instance->newQuery(), $this, 'id_acta', 'id_acta', 'acta');
    }

    public function usuario()
    {
        $instance = new \App\Models\Usuario\Usuario();
        return new BelongsTo($instance->newQuery(), $this, 'id_usuario_actor', 'id_usuario', 'usuario');
    }

}
