<?php

declare(strict_types=1);

namespace App\Listeners\Curso;

use App\Events\Curso\AsistenciaCursoModificada;
use App\Events\Curso\EstructuraEvaluativaModificada;
use App\Events\Curso\NotaCursoModificada;
use App\Events\Curso\NotasMinimasRellenadas;
use App\Jobs\Curso\RecalcularPreActaCursoJob;
use Illuminate\Contracts\Events\ShouldHandleEventsAfterCommit;

class RecalcularPreActaCursoListener implements ShouldHandleEventsAfterCommit
{
    public function handle(
        NotaCursoModificada|NotasMinimasRellenadas|AsistenciaCursoModificada|EstructuraEvaluativaModificada $event
    ): void {
        RecalcularPreActaCursoJob::dispatch($event->idCurso, $event->idActor);
    }
}
