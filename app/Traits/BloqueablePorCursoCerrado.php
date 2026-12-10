<?php

namespace App\Traits;

use App\Models\Curso\Curso;
use Illuminate\Support\Facades\DB;

/**
 * Impide cualquier escritura (save/update/delete/restore) en modelos operativos
 * pertenecientes a un curso cerrado (`estado_interno = CERRADO` o
 * `estado_acta = FIRMADO_INTRANET`), actuando como defensa en profundidad
 * independiente de la capa HTTP/Policies (incluye SuperAdmin, consola y cola).
 */
trait BloqueablePorCursoCerrado
{
    protected static function bootBloqueablePorCursoCerrado(): void
    {
        $verificar = function (self $model, bool $chequearOriginal = false): void {
            $ids = [];

            if (($idActual = $model->resolverIdCursoParaBloqueo(false)) !== null) {
                $ids[$idActual] = $idActual;
            }

            if ($chequearOriginal && $model->exists) {
                $hayFkModificada = collect(array_keys($model->getDirty()))
                    ->contains(fn (string $col) => str_starts_with($col, 'id_'));

                if ($hayFkModificada && ($idOriginal = $model->resolverIdCursoParaBloqueo(true)) !== null) {
                    $ids[$idOriginal] = $idOriginal;
                }
            }

            foreach ($ids as $idCurso) {
                Curso::asegurarAbiertoPorId($idCurso);
            }
        };

        static::saving(fn (self $model) => $verificar($model, true));
        static::deleting(fn (self $model) => $verificar($model, false));

        if (method_exists(static::class, 'restoring')) {
            static::restoring(fn (self $model) => $verificar($model, false));
        }
    }

    public function idCursoParaBloqueo(): ?int
    {
        return $this->resolverIdCursoParaBloqueo(false);
    }

    /**
     * Resuelve el `id_curso` dueño del registro. Los modelos sin columna directa
     * `id_curso` sobrescriben este método usando los helpers del trait.
     */
    protected function resolverIdCursoParaBloqueo(bool $usarOriginal = false): ?int
    {
        $idCurso = $this->valorAtributoBloqueo('id_curso', $usarOriginal);
        if (is_numeric($idCurso)) {
            return (int) $idCurso;
        }

        if (!$usarOriginal && $this->relationLoaded('curso') && $this->curso) {
            return (int) $this->curso->id_curso;
        }

        return null;
    }

    protected function valorAtributoBloqueo(string $columna, bool $usarOriginal = false): mixed
    {
        return $usarOriginal
            ? $this->getOriginal($columna)
            : $this->getAttribute($columna);
    }

    protected function resolverIdCursoDesdeComponente(mixed $idComponente): ?int
    {
        if (!is_numeric($idComponente)) {
            return null;
        }

        $idCurso = DB::table('curso.componente')
            ->where('id_componente', (int) $idComponente)
            ->value('id_curso');

        return is_numeric($idCurso) ? (int) $idCurso : null;
    }

    protected function resolverIdCursoDesdeActividad(mixed $idActividad): ?int
    {
        if (!is_numeric($idActividad)) {
            return null;
        }

        $idCurso = DB::table('agenda.actividad as a')
            ->join('curso.componente as c', 'c.id_componente', '=', 'a.id_componente')
            ->where('a.id_actividad', (int) $idActividad)
            ->value('c.id_curso');

        return is_numeric($idCurso) ? (int) $idCurso : null;
    }

    protected function resolverIdCursoDesdeGrupo(mixed $idGrupo): ?int
    {
        if (!is_numeric($idGrupo)) {
            return null;
        }

        $idCurso = DB::table('agenda.actividad_asignada_grupo as g')
            ->join('agenda.actividad as a', 'a.id_actividad', '=', 'g.id_actividad')
            ->join('curso.componente as c', 'c.id_componente', '=', 'a.id_componente')
            ->where('g.id_actividad_asignada_grupo', (int) $idGrupo)
            ->value('c.id_curso');

        return is_numeric($idCurso) ? (int) $idCurso : null;
    }
}
