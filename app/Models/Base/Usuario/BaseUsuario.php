<?php

namespace App\Models\Base\Usuario;

use App\Models\BaseModel as CustomBaseModel;
use Awobaz\Compoships\Compoships;
use App\Extensions\Compoships\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use App\Contracts\HasContext;
use App\Traits\GlobalContextAware;
use App\Traits\QueryScopes\FiltersContextScope;

/**
 * Clase Base generada automáticamente
 * NO EDITAR - Se sobrescribe al regenerar
 */
abstract class BaseUsuario extends CustomBaseModel implements HasContext
{
    use SoftDeletes;
    use Compoships;
    use GlobalContextAware;
    use FiltersContextScope;
    const DELETED_AT = 'fecha_eliminacion';
    const CREATED_AT = 'fecha_creacion';
    const UPDATED_AT = null;
    protected $connection = 'pgsql';
    protected $table = 'usuario';
    protected $primaryKey = 'id_usuario';
    public $incrementing = true;

    protected $fillable = [
        'username',
        'passhash',
        'email',
        'rut',
        'nombre1',
        'nombre2',
        'apellido1',
        'apellido2',
        'esta_activo',
        'fecha_verificacion_email',
        'token_recuerdame_sesion',
        'fecha_cambio_passhash',
        'foto_url'
    ];

    protected $hidden = [
        'passhash',
        'token_recuerdame_sesion'
    ];

    protected $casts = [
        'esta_activo' => 'boolean'
    ];

    // Relaciones

    // Relaciones inversas

    public function agendas()
    {
        return $this->hasMany(\App\Models\Agenda\Agenda::class, 'id_usuario_emisor', 'id_usuario');
    }

    public function evaluaciones()
    {
        return $this->hasMany(\App\Models\Agenda\Evaluacion::class, 'id_usuario_evaluador', 'id_usuario');
    }

    public function historialNotas()
    {
        return $this->hasMany(\App\Models\Agenda\HistorialNota::class, 'id_usuario_actor', 'id_usuario');
    }

    public function lecturaAgendas()
    {
        return $this->hasMany(\App\Models\Agenda\LecturaAgenda::class, 'id_usuario_lector', 'id_usuario');
    }

    public function accionesAuditoria()
    {
        return $this->hasMany(\App\Models\Auditoria\ProgramaHistorial::class, 'id_usuario', 'id_usuario');
    }

    public function actaEnvios()
    {
        return $this->hasMany(\App\Models\Curso\ActaEnvio::class, 'id_usuario_actor', 'id_usuario');
    }

    public function actaEventoLoges()
    {
        return $this->hasMany(\App\Models\Curso\ActaEventoLog::class, 'id_usuario_actor', 'id_usuario');
    }

    public function bibliografias()
    {
        return $this->hasMany(\App\Models\Curso\Bibliografia::class, 'agregado_por', 'id_usuario');
    }

    public function cursos()
    {
        return $this->hasMany(\App\Models\Curso\Curso::class, 'cerrado_por', 'id_usuario');
    }

    public function interaccionMensajes()
    {
        return $this->hasMany(\App\Models\Curso\InteraccionMensaje::class, 'id_usuario_lector', 'id_usuario');
    }

    public function intranetSincronizacionLogs()
    {
        return $this->hasMany(\App\Models\Curso\IntranetSincronizacionLog::class, 'id_usuario', 'id_usuario');
    }

    public function intranetSincronizacionLogsRevertidos()
    {
        return $this->hasMany(\App\Models\Curso\IntranetSincronizacionLog::class, 'id_usuario_reversion', 'id_usuario');
    }

    public function mensajesEnviados()
    {
        return $this->hasMany(\App\Models\Curso\Mensaje::class, 'id_usuario_emisor', 'id_usuario');
    }

    public function mensajesRecibidos()
    {
        return $this->hasMany(\App\Models\Curso\Mensaje::class, 'id_usuario_receptor', 'id_usuario');
    }

    public function programasCreados()
    {
        return $this->hasMany(\App\Models\Curso\Programa::class, 'creado_por', 'id_usuario');
    }

    public function programasRevisados()
    {
        return $this->hasMany(\App\Models\Curso\Programa::class, 'revisado_por', 'id_usuario');
    }

    public function docente()
    {
        return $this->hasOne(\App\Models\Usuario\Docente::class, 'id_usuario', 'id_usuario');
    }

    public function estudiante()
    {
        return $this->hasOne(\App\Models\Usuario\Estudiante::class, 'id_usuario', 'id_usuario');
    }

    public function rolesCreados()
    {
        return $this->hasMany(\App\Models\Usuario\Rol::class, 'creado_por', 'id_usuario');
    }

    public function permisosEspecialesRecibidos()
    {
        return $this->hasMany(\App\Models\Usuario\UsuarioPermisoEspecial::class, 'id_usuario', 'id_usuario');
    }

    public function permisosEspecialesAsignados()
    {
        return $this->hasMany(\App\Models\Usuario\UsuarioPermisoEspecial::class, 'creado_por', 'id_usuario');
    }

    public function permisosEspecialesEliminados()
    {
        return $this->hasMany(\App\Models\Usuario\UsuarioPermisoEspecial::class, 'eliminado_por', 'id_usuario');
    }

    public function asignacionesRolRecibidas()
    {
        return $this->hasMany(\App\Models\Usuario\UsuarioRolAsignacion::class, 'id_usuario', 'id_usuario');
    }

    public function asignacionesRolRealizadas()
    {
        return $this->hasMany(\App\Models\Usuario\UsuarioRolAsignacion::class, 'creado_por', 'id_usuario');
    }

    public function asignacionesRolEliminadas()
    {
        return $this->hasMany(\App\Models\Usuario\UsuarioRolAsignacion::class, 'eliminado_por', 'id_usuario');
    }

    // Relaciones muchos-a-muchos

    public function permisosEspeciales()
    {
        return $this->belongsToMany(
            \App\Models\Usuario\Permiso::class,
            'usuario_permiso_especial',
            'id_usuario',
            'id_permiso'
        )
            ->withPivot('id_upe', 'fecha_inicio_planificada', 'fecha_fin_planificada', 'esta_permitido', 'puede_delegar', 'fecha_fin_real', 'fue_borrado', 'id_permiso', 'id_contexto', 'id_usuario', 'esta_activo', 'creado_por', 'eliminado_por');
    }

    public function contextosConPermisoEspecial()
    {
        return $this->belongsToMany(
            \App\Models\Usuario\Contexto::class,
            'usuario_permiso_especial',
            'id_usuario',
            'id_contexto'
        )
            ->withPivot('id_upe', 'fecha_inicio_planificada', 'fecha_fin_planificada', 'esta_permitido', 'puede_delegar', 'fecha_fin_real', 'fue_borrado', 'id_permiso', 'id_contexto', 'id_usuario', 'esta_activo', 'creado_por', 'eliminado_por');
    }

    public function usuariosQueAsignanMisPermisos()
    {
        return $this->belongsToMany(
            \App\Models\Usuario\Usuario::class,
            'usuario_permiso_especial',
            'id_usuario',
            'creado_por'
        )
            ->withPivot('id_upe', 'fecha_inicio_planificada', 'fecha_fin_planificada', 'esta_permitido', 'puede_delegar', 'fecha_fin_real', 'fue_borrado', 'id_permiso', 'id_contexto', 'id_usuario', 'esta_activo', 'creado_por', 'eliminado_por');
    }

    public function usuariosQueBorranMisPermisos()
    {
        return $this->belongsToMany(
            \App\Models\Usuario\Usuario::class,
            'usuario_permiso_especial',
            'id_usuario',
            'eliminado_por'
        )
            ->withPivot('id_upe', 'fecha_inicio_planificada', 'fecha_fin_planificada', 'esta_permitido', 'puede_delegar', 'fecha_fin_real', 'fue_borrado', 'id_permiso', 'id_contexto', 'id_usuario', 'esta_activo', 'creado_por', 'eliminado_por');
    }

    public function usuariosQueRecibenMisPermisos()
    {
        return $this->belongsToMany(
            \App\Models\Usuario\Usuario::class,
            'usuario_permiso_especial',
            'creado_por',
            'id_usuario'
        )
            ->withPivot('id_upe', 'fecha_inicio_planificada', 'fecha_fin_planificada', 'esta_permitido', 'puede_delegar', 'fecha_fin_real', 'fue_borrado', 'id_permiso', 'id_contexto', 'id_usuario', 'esta_activo', 'creado_por', 'eliminado_por');
    }

    public function usuariosQueBorranMisPermisosAsignados()
    {
        return $this->belongsToMany(
            \App\Models\Usuario\Usuario::class,
            'usuario_permiso_especial',
            'creado_por',
            'eliminado_por'
        )
            ->withPivot('id_upe', 'fecha_inicio_planificada', 'fecha_fin_planificada', 'esta_permitido', 'puede_delegar', 'fecha_fin_real', 'fue_borrado', 'id_permiso', 'id_contexto', 'id_usuario', 'esta_activo', 'creado_por', 'eliminado_por');
    }

    public function usuariosQueBorranMisPermisosRecibidos()
    {
        return $this->belongsToMany(
            \App\Models\Usuario\Usuario::class,
            'usuario_permiso_especial',
            'eliminado_por',
            'id_usuario'
        )
            ->withPivot('id_upe', 'fecha_inicio_planificada', 'fecha_fin_planificada', 'esta_permitido', 'puede_delegar', 'fecha_fin_real', 'fue_borrado', 'id_permiso', 'id_contexto', 'id_usuario', 'esta_activo', 'creado_por', 'eliminado_por');
    }

    public function usuariosALosQueBorroSusPermisos()
    {
        return $this->belongsToMany(
            \App\Models\Usuario\Usuario::class,
            'usuario_permiso_especial',
            'eliminado_por',
            'creado_por'
        )
            ->withPivot('id_upe', 'fecha_inicio_planificada', 'fecha_fin_planificada', 'esta_permitido', 'puede_delegar', 'fecha_fin_real', 'fue_borrado', 'id_permiso', 'id_contexto', 'id_usuario', 'esta_activo', 'creado_por', 'eliminado_por');
    }

    public function contextosConRolAsignado()
    {
        return $this->belongsToMany(
            \App\Models\Usuario\Contexto::class,
            'usuario_rol_asignacion',
            'id_usuario',
            'id_contexto'
        )
            ->withPivot('id_ura', 'asignado_por', 'fecha_inicio_planificada', 'fecha_fin_planificada', 'fecha_fin_real', 'fue_eliminado', 'id_contexto', 'id_rol', 'id_usuario', 'esta_activo', 'creado_por', 'eliminado_por');
    }

    public function rolesAsignados()
    {
        return $this->belongsToMany(
            \App\Models\Usuario\Rol::class,
            'usuario_rol_asignacion',
            'id_usuario',
            'id_rol'
        )
            ->withPivot('id_ura', 'asignado_por', 'fecha_inicio_planificada', 'fecha_fin_planificada', 'fecha_fin_real', 'fue_eliminado', 'id_contexto', 'id_rol', 'id_usuario', 'esta_activo', 'creado_por', 'eliminado_por');
    }

    public function usuariosQueAsignanMisRoles()
    {
        return $this->belongsToMany(
            \App\Models\Usuario\Usuario::class,
            'usuario_rol_asignacion',
            'id_usuario',
            'creado_por'
        )
            ->withPivot('id_ura', 'asignado_por', 'fecha_inicio_planificada', 'fecha_fin_planificada', 'fecha_fin_real', 'fue_eliminado', 'id_contexto', 'id_rol', 'id_usuario', 'esta_activo', 'creado_por', 'eliminado_por');
    }

    public function usuariosQueBorranMisRoles()
    {
        return $this->belongsToMany(
            \App\Models\Usuario\Usuario::class,
            'usuario_rol_asignacion',
            'id_usuario',
            'eliminado_por'
        )
            ->withPivot('id_ura', 'asignado_por', 'fecha_inicio_planificada', 'fecha_fin_planificada', 'fecha_fin_real', 'fue_eliminado', 'id_contexto', 'id_rol', 'id_usuario', 'esta_activo', 'creado_por', 'eliminado_por');
    }

    public function usuariosQueRecibenMisRoles()
    {
        return $this->belongsToMany(
            \App\Models\Usuario\Usuario::class,
            'usuario_rol_asignacion',
            'creado_por',
            'id_usuario'
        )
            ->withPivot('id_ura', 'asignado_por', 'fecha_inicio_planificada', 'fecha_fin_planificada', 'fecha_fin_real', 'fue_eliminado', 'id_contexto', 'id_rol', 'id_usuario', 'esta_activo', 'creado_por', 'eliminado_por');
    }

    public function usuariosQueBorranMisRolesAsignados()
    {
        return $this->belongsToMany(
            \App\Models\Usuario\Usuario::class,
            'usuario_rol_asignacion',
            'creado_por',
            'eliminado_por'
        )
            ->withPivot('id_ura', 'asignado_por', 'fecha_inicio_planificada', 'fecha_fin_planificada', 'fecha_fin_real', 'fue_eliminado', 'id_contexto', 'id_rol', 'id_usuario', 'esta_activo', 'creado_por', 'eliminado_por');
    }

    public function usuariosQueBorranMisRolesRecibidos()
    {
        return $this->belongsToMany(
            \App\Models\Usuario\Usuario::class,
            'usuario_rol_asignacion',
            'eliminado_por',
            'id_usuario'
        )
            ->withPivot('id_ura', 'asignado_por', 'fecha_inicio_planificada', 'fecha_fin_planificada', 'fecha_fin_real', 'fue_eliminado', 'id_contexto', 'id_rol', 'id_usuario', 'esta_activo', 'creado_por', 'eliminado_por');
    }

    public function usuariosALosQueBorroSusRoles()
    {
        return $this->belongsToMany(
            \App\Models\Usuario\Usuario::class,
            'usuario_rol_asignacion',
            'eliminado_por',
            'creado_por'
        )
            ->withPivot('id_ura', 'asignado_por', 'fecha_inicio_planificada', 'fecha_fin_planificada', 'fecha_fin_real', 'fue_eliminado', 'id_contexto', 'id_rol', 'id_usuario', 'esta_activo', 'creado_por', 'eliminado_por');
    }

}
