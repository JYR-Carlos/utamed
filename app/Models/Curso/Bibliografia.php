<?php

namespace App\Models\Curso;

use App\Models\Base\Curso\BaseBibliografia;
use App\Traits\BloqueablePorCursoCerrado;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Support\Facades\DB;

/**
 * Modelo Bibliografia
 * 
 * Extiende de BaseBibliografia (auto-generado)
 * Agrega aquí tus personalizaciones, relaciones adicionales, etc.
 */
class Bibliografia extends BaseBibliografia
{
    use HasUuids;
    use BloqueablePorCursoCerrado;

    protected function resolverIdCursoParaBloqueo(bool $usarOriginal = false): ?int
    {
        $idPrograma = $this->valorAtributoBloqueo('id_programa', $usarOriginal);
        if (!is_numeric($idPrograma)) {
            return null;
        }

        $idCurso = DB::table('curso.programa')
            ->where('id_programa', (int) $idPrograma)
            ->value('id_curso');

        return is_numeric($idCurso) ? (int) $idCurso : null;
    }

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