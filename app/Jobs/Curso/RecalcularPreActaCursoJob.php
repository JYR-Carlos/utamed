<?php

declare(strict_types=1);

namespace App\Jobs\Curso;

use App\Events\Curso\PreActaRecalculada;
use App\Models\Curso\Curso;
use App\Models\Usuario\Usuario;
use App\Services\Curso\CalculoActaCursoService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Throwable;

class RecalcularPreActaCursoJob implements ShouldQueueAfterCommit, ShouldBeUniqueUntilProcessing
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $uniqueFor = 120;

    public int $tries = 3;

    public int $timeout = 60;

    /**
     * @var array<int, int>
     */
    public array $backoff = [5, 15, 30];

    public function __construct(
        public readonly int $idCurso,
        public readonly ?int $idActor = null,
    ) {}

    public function uniqueId(): string
    {
        return "preacta-curso-{$this->idCurso}";
    }

    public function handle(CalculoActaCursoService $calculoService): void
    {
        $curso = Curso::find($this->idCurso);
        if (! $curso || $curso->estaCerrado()) {
            return;
        }

        $actor = $this->idActor ? Usuario::find($this->idActor) : null;

        $resultado = $calculoService->recalcularParaCurso($curso, $actor);

        if ($resultado->omitidoPorCursoCerrado) {
            return;
        }

        PreActaRecalculada::dispatch(
            idCurso: $this->idCurso,
            hashPreacta: $resultado->hashActual,
            estadoAnterior: $resultado->estadoAnterior?->value,
            estadoNuevo: $resultado->estadoNuevo->value,
            incompletosCount: $resultado->incompletosCount,
        );
    }

    public function failed(Throwable $exception): void
    {
        Log::error('[PreActa] Falló el recálculo asíncrono de pre-acta', [
            'id_curso' => $this->idCurso,
            'id_actor' => $this->idActor,
            'exception' => $exception::class,
            'message' => $exception->getMessage(),
        ]);
    }
}
