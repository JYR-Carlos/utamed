<?php

namespace App\Models\Curso;

use App\Models\Base\Curso\BaseBibliografia;
use Illuminate\Database\Eloquent\Concerns\HasUuids;

/**
 * Modelo Bibliografia
 * 
 * Extiende de BaseBibliografia (auto-generado)
 * Agrega aquí tus personalizaciones, relaciones adicionales, etc.
 */
class Bibliografia extends BaseBibliografia
{
    use HasUuids;

    /**
     * Genera `uuid_bibliografia` al crear el registro para que el modelo
     * en memoria siempre tenga la PK poblada (evita `null` en sincronizaciones
     * con `programa.data_syllabus` y `ProgramaService::syncBibliografias`).
     */
    public function uniqueIds(): array
    {
        return ['uuid_bibliografia'];
    }
    /**
     * Accessor para compatibilidad con código que usa id_bibliografia.
     */
    public function getIdBibliografiaAttribute(): ?string
    {
        return $this->uuid_bibliografia;
    }

    /**
     * Filtra los recursos que pertenecen a la biblioteca oficial de la UTA.
     */
    public function scopeBibliografiasUTA($query)
    {
        return $query->where('es_bibliografia_uta', true);
    }

    /**
     * Filtra los recursos locales o externos subidos a la plataforma UTAMED.
     */
    public function scopeBibliografiasUTAMED($query)
    {
        return $query->where('es_bibliografia_uta', false);
    }
}