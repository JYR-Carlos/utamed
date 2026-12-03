<?php

namespace App\Models\Base\Agenda;

use App\Models\BaseModel as CustomBaseModel;
use Awobaz\Compoships\Compoships;
use App\Extensions\Compoships\BelongsTo;

/**
 * Clase Base generada automáticamente
 * NO EDITAR - Se sobrescribe al regenerar
 */
abstract class BaseHistorialNota extends CustomBaseModel
{
    use Compoships;
    public $timestamps = false;
    protected $connection = 'pgsql';
    protected $table = 'historial_nota';
    protected $primaryKey = 'id_historial_nota';
    public $incrementing = true;

    protected $fillable = [
        'id_curso',
        'id_actividad',
        'id_asignado_actividad',
        'id_estudiante',
        'tipo_actividad',
        'nota_anterior',
        'nota_nueva',
        'decimas_anteriores',
        'decimas_nuevas',
        'origen',
        'motivo',
        'id_usuario_actor',
        'titulares_firmantes_ids',
        'ejecutado_por_admin',
        'fecha_cambio'
    ];

    protected $casts = [
        'titulares_firmantes_ids' => 'array',
        'ejecutado_por_admin' => 'boolean'
    ];

    // Relaciones

    public function curso()
    {
        $instance = new \App\Models\Curso\Curso();
        return new BelongsTo($instance->newQuery(), $this, 'id_curso', 'id_curso', 'curso');
    }

    public function actividad()
    {
        $instance = new \App\Models\Agenda\Actividad();
        return new BelongsTo($instance->newQuery(), $this, 'id_actividad', 'id_actividad', 'actividad');
    }

    public function integranteGrupo()
    {
        $instance = new \App\Models\Agenda\IntegranteGrupo();
        return new BelongsTo($instance->newQuery(), $this, 'id_asignado_actividad', 'id_asignado_actividad', 'integranteGrupo');
    }

    public function estudiante()
    {
        $instance = new \App\Models\Usuario\Estudiante();
        return new BelongsTo($instance->newQuery(), $this, 'id_estudiante', 'id_estudiante', 'estudiante');
    }

    public function usuario()
    {
        $instance = new \App\Models\Usuario\Usuario();
        return new BelongsTo($instance->newQuery(), $this, 'id_usuario_actor', 'id_usuario', 'usuario');
    }

}
