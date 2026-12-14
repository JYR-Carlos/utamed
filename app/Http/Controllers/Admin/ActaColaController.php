<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Curso\ActaColaQueryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * Monitor HTTP de la cola de Actas (`jobs` y `failed_jobs`) para Administración (`FEAT-05.3`).
 *
 * Permite listar trabajos pendientes/en proceso y fallidos (filtrando solo jobs de actas
 * por defecto con `?solo_actas=1`, y opcionalmente `?solo_actas=0` para ver toda la cola),
 * además de reintentar o descartar trabajos fallidos por `uuid`.
 */
class ActaColaController extends Controller
{
    public function __construct(
        private readonly ActaColaQueryService $colaQueryService,
    ) {}

    /**
     * Lista trabajos pendientes/procesando y fallidos de la cola.
     */
    public function index(Request $request): JsonResponse
    {
        $soloActas = $request->boolean('solo_actas', true);
        $limite = min(max((int) $request->integer('limite', 50), 1), 200);

        return response()->json($this->colaQueryService->listarColaGlobal($soloActas, $limite));
    }

    /**
     * Reencola un trabajo fallido identificado por su `uuid`.
     */
    public function reintentar(string $uuid): JsonResponse
    {
        if (! $this->existeFallido($uuid)) {
            return response()->json([
                'message' => "No se encontró el trabajo fallido con UUID {$uuid}.",
                'uuid'    => $uuid,
            ], 404);
        }

        Artisan::call('queue:retry', ['id' => [$uuid]]);

        return response()->json([
            'message'    => 'Trabajo fallido reencolado correctamente.',
            'uuid'       => $uuid,
            'reencolado' => true,
        ]);
    }

    /**
     * Descarta definitivamente un trabajo fallido identificado por su `uuid`.
     */
    public function descartar(string $uuid): JsonResponse
    {
        if (! $this->existeFallido($uuid)) {
            return response()->json([
                'message' => "No se encontró el trabajo fallido con UUID {$uuid}.",
                'uuid'    => $uuid,
            ], 404);
        }

        Artisan::call('queue:forget', ['id' => $uuid]);

        return response()->json([
            'message'    => 'Trabajo fallido descartado correctamente.',
            'uuid'       => $uuid,
            'descartado' => true,
        ]);
    }

    private function existeFallido(string $uuid): bool
    {
        $table = (string) config('queue.failed.table', 'failed_jobs');

        return DB::table($table)->where('uuid', $uuid)->exists();
    }
}
