<?php

namespace App\Console\Commands;

use App\Models\Curso\Curso;
use App\Services\Curso\ExamenActividadService;
use Illuminate\Console\Command;

class BackfillExamenesCommand extends Command
{
    protected $signature = 'actas:backfill-examenes {--curso= : ID específico de curso (opcional)}';

    protected $description = 'Crea de forma idempotente la actividad especial EXAMEN (oculta, sin grupos) en cursos existentes sin examen.';

    public function handle(ExamenActividadService $service): int
    {
        $query = Curso::query()
            ->where('es_plantilla', false)
            ->whereNull('fecha_eliminacion');

        if ($idCurso = $this->option('curso')) {
            $query->where('id_curso', (int) $idCurso);
        }

        $cursos = $query->orderBy('id_curso')->get();
        $creados = 0;

        foreach ($cursos as $curso) {
            $antes = $curso->componentes()
                ->whereHas('actividades', fn ($q) => $q->where('tipo_actividad', 'EXAMEN'))
                ->count();

            $service->asegurarExamenesParaCurso($curso);

            $despues = $curso->componentes()
                ->whereHas('actividades', fn ($q) => $q->where('tipo_actividad', 'EXAMEN'))
                ->count();

            if ($despues > $antes) {
                $creados += ($despues - $antes);
            }
        }

        $this->info("Cursos revisados: {$cursos->count()}. Actividades EXAMEN creadas: {$creados}.");

        return self::SUCCESS;
    }
}
