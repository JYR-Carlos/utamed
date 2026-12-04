<?php

namespace App\Http\Controllers;

use App\Exceptions\Archive\CompressionException;
use App\Exceptions\Archive\FileValidationException;
use App\Exceptions\Archive\StorageException;
use App\Exceptions\Archive\VirusDetectedException;
use App\Http\Requests\Archive\BibliografiaFileRequest;
use App\Models\Curso\Bibliografia;
use App\Models\Curso\Curso;
use App\Models\Curso\Programa;
use App\Models\Curso\Unidad;
use App\Models\Usuario\Usuario;
use App\Services\Archive\Handlers\SyllabusArchiveHandler;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class BibliografiaController extends Controller
{
    /**
     * Muestra la información de la bibliografía en formato JSON.
     */
    public function show(string $id_bibliografia)
    {
        $bibliografia = $this->resolverBibliografiaAutorizada($id_bibliografia, ['programa.curso']);

        return response()->json([
            'success' => true,
            'data' => [
                'id_bibliografia' => $bibliografia->uuid_bibliografia,
                'uuid_bibliografia' => $bibliografia->uuid_bibliografia,
                'id_programa' => $bibliografia->id_programa,
                'id_unidad' => $bibliografia->id_unidad,
                'titulo' => $bibliografia->titulo,
                'autor' => $bibliografia->autor,
                'cita' => $bibliografia->cita,
                'anio' => $bibliografia->agno,
                'es_bibliografia_uta' => $bibliografia->es_bibliografia_uta,
                'url' => $bibliografia->url,
                'uuid_archivo' => $bibliografia->uuid_archivo,
                'tiene_archivo' => $bibliografia->uuid_archivo !== null,
            ],
        ]);
    }

    /**
     * Sube un archivo físico asociado a un curso y syllabus mediante SyllabusArchiveHandler.
     * POST /api/bibliografias/archivo
     */
    public function uploadArchivo(BibliografiaFileRequest $request)
    {
        $curso = Curso::findOrFail($request->getCursoId());
        // Sube quien puede agregar a la Biblioteca, no quien sólo la ve: un
        // alumno inscrito ve el programa y no debe dejar archivos en el disco.
        $this->authorize('editarBibliografia', $curso);

        $unidad = null;
        if ($request->getUnidadId()) {
            $numUnidad = (int) $request->getUnidadId();

            $unidad = Unidad::where('id_curso', $curso->id_curso)
                ->where('num_unidad', $numUnidad)
                ->first();

            if (!$unidad) {
                $unidad = new Unidad([
                    'num_unidad' => $numUnidad,
                    'nombre' => 'unidad',
                ]);
            }
        }

        $programa = null;
        if ($request->getProgramaId()) {
            $programa = Programa::where('id_curso', $curso->id_curso)
                ->where('id_programa', $request->getProgramaId())
                ->first();
        }

        try {
            $result = SyllabusArchiveHandler::storeBibliografia(
                curso: $curso,
                file: $request->file('archivo'),
                unidad: $unidad,
                programa: $programa,
                fileName: $request->getFileName()
            );

            return response()->json([
                'success' => true,
                'uuid_archivo' => $result->uuidArchivo,
                'nombre_original' => $result->originalName,
                'file_name' => $result->fileName,
                'size_bytes' => $result->sizeBytes,
                'mime_type' => $result->mimeType,
            ]);
        } catch (FileValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => 'El archivo no es válido: ' . $e->getMessage(),
                'error_type' => $e->errorType->value,
            ], 422);
        } catch (VirusDetectedException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Alerta de seguridad: se detectó un virus en el archivo.',
            ], 422);
        } catch (CompressionException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error al procesar el archivo: ' . $e->getMessage(),
            ], 422);
        } catch (StorageException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error de almacenamiento: ' . $e->getMessage(),
            ], 500);
        } catch (\Throwable $e) {
            Log::error('[BibliografiaController::uploadArchivo] Error inesperado', [
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Error inesperado al almacenar el archivo.',
            ], 500);
        }
    }

    /**
     * Visualiza el archivo físico en el navegador (ej: PDF) mediante BinaryFileResponse,
     * o fuerza descarga segura si el MIME no es visualizable en navegador (.docx, .pptx).
     */
    public function showArchivo(string $id_bibliografia)
    {
        $bibliografia = $this->resolverBibliografiaAutorizada($id_bibliografia, ['archivo', 'programa.curso']);

        if ($bibliografia->es_bibliografia_uta || !$bibliografia->uuid_archivo) {
            abort(404, 'Esta bibliografía no tiene un archivo físico asociado.');
        }

        $archivo = $bibliografia->archivo;
        if (!$archivo) {
            abort(404, 'Registro de archivo no encontrado.');
        }

        $disk = config('files.storage.disk', 'local_archives');
        $rutaArchivo = Storage::disk($disk)->path($archivo->ruta_fisica);

        if (!is_file($rutaArchivo)) {
            Log::warning('[BibliografiaController::showArchivo] Archivo físico no encontrado', [
                'uuid_bibliografia' => $bibliografia->uuid_bibliografia,
                'uuid_archivo' => $archivo->uuid_archivo,
                'ruta_fisica' => $archivo->ruta_fisica,
                'disk' => $disk,
            ]);
            abort(404, 'El archivo físico no fue encontrado en el disco de almacenamiento.');
        }

        $extension = $archivo->extension ?: 'pdf';
        $nombreVisible = $archivo->nombre_original ?: (Str::slug($bibliografia->titulo) . '.' . $extension);

        return $archivo->respuestaHttp($rutaArchivo, enLinea: true, nombreDescarga: $nombreVisible);
    }

    /**
     * Descarga el archivo físico forzadamente.
     */
    public function downloadArchivo(string $id_bibliografia)
    {
        $bibliografia = $this->resolverBibliografiaAutorizada($id_bibliografia, ['archivo', 'programa.curso']);

        if ($bibliografia->es_bibliografia_uta || !$bibliografia->uuid_archivo) {
            abort(404, 'Esta bibliografía no tiene un archivo físico asociado para descargar.');
        }

        $archivo = $bibliografia->archivo;
        if (!$archivo) {
            abort(404, 'Registro de archivo no encontrado.');
        }

        $disk = config('files.storage.disk', 'local_archives');
        $rutaArchivo = Storage::disk($disk)->path($archivo->ruta_fisica);

        if (!is_file($rutaArchivo)) {
            Log::warning('[BibliografiaController::downloadArchivo] Archivo físico no encontrado', [
                'uuid_bibliografia' => $bibliografia->uuid_bibliografia,
                'uuid_archivo' => $archivo->uuid_archivo,
                'ruta_fisica' => $archivo->ruta_fisica,
                'disk' => $disk,
            ]);
            abort(404, 'El archivo físico no fue encontrado en el disco de almacenamiento.');
        }

        $extension = $archivo->extension ?: 'pdf';
        $downloadName = $archivo->nombre_original ?: (Str::slug($bibliografia->titulo) . '.' . $extension);

        return $archivo->respuestaHttp($rutaArchivo, enLinea: false, nombreDescarga: $downloadName);
    }

    /**
     * Resuelve la bibliografía por `uuid_bibliografia` o `uuid_archivo` y
     * autoriza al usuario. Si un mismo archivo es referenciado por múltiples
     * versiones o paralelos (copia de syllabus), elige la coincidencia a cuyo
     * curso el usuario tiene acceso antes de denegar con 403.
     *
     * @param  array<int, string>  $relations
     */
    private function resolverBibliografiaAutorizada(string $id_bibliografia, array $relations = []): Bibliografia
    {
        if (!Str::isUuid($id_bibliografia)) {
            abort(404, 'Bibliografía no encontrada.');
        }

        $candidatas = Bibliografia::with($relations)
            ->where(function ($query) use ($id_bibliografia) {
                $query->where('uuid_bibliografia', $id_bibliografia)
                    ->orWhere('uuid_archivo', $id_bibliografia);
            })
            ->orderByDesc(
                Programa::select('es_actual')
                    ->whereColumn('programa.id_programa', 'bibliografia.id_programa')
                    ->limit(1)
            )
            ->get();

        if ($candidatas->isEmpty()) {
            abort(404, 'Bibliografía no encontrada.');
        }

        foreach ($candidatas as $candidata) {
            $curso = $candidata->programa?->curso;
            if (!$curso || $this->puedeLeerCurso($curso)) {
                return $candidata;
            }
        }

        $this->authorize('verArchivosBiblioteca', $candidatas->first()->programa->curso);

        return $candidatas->first();
    }

    /**
     * Evalúa lectura de bibliografía del curso delegando en `CursoPolicy::verArchivosBiblioteca`
     * (alumno del curso, o quien tiene abierta la sección Biblioteca: equipo docente,
     * delegados y administración; un alumno de otro curso sólo si colabora en éste).
     */
    private function puedeLeerCurso(Curso $curso): bool
    {
        $user = Auth::user();

        return $user instanceof Usuario && $user->can('verArchivosBiblioteca', $curso);
    }
}
