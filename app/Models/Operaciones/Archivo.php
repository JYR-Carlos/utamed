<?php

namespace App\Models\Operaciones;

use App\Models\Base\Operaciones\BaseArchivo;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;

/**
 * Modelo Archivo
 * 
 * Extiende de BaseArchivo (auto-generado)
 * Agrega aquí tus personalizaciones, relaciones adicionales, etc.
 */
class Archivo extends BaseArchivo
{
    use HasUuids;

    /**
     * Le indica a Laravel qué columnas deben recibir un UUID automáticamente.
     */
    public function uniqueIds(): array
    {
        return ['uuid_archivo'];
    }

    /**
     * Fuerza a Laravel a generar un UUID versión 7 en lugar de la versión 4 por defecto.
     */
    public function newUniqueId(): string
    {
        return (string) \Illuminate\Support\Str::uuid7();
    }

    /**
     * Tipos que el navegador puede mostrar sin riesgo. Queda fuera todo lo que
     * pueda ejecutar código en nuestro origen (HTML, SVG, XML…): esos archivos
     * los sube un estudiante y sólo se entregan como descarga.
     */
    public const MIME_VISUALIZABLES = [
        'application/pdf',
        'image/png',
        'image/jpeg',
        'image/gif',
        'image/webp',
    ];

    public function esVisualizableEnNavegador(): bool
    {
        return in_array(strtolower((string) $this->mime_type), self::MIME_VISUALIZABLES, true);
    }

    /**
     * Respuesta HTTP con el archivo: en línea si se pidió y el tipo lo permite,
     * como descarga en cualquier otro caso. Usa BinaryFileResponse (Range,
     * X-Sendfile) y codificación RFC 6266 en Content-Disposition para soportar
     * nombres con tildes, ñ o espacios sin romper cabeceras HTTP.
     */
    public function respuestaHttp(string $rutaAbsoluta, bool $enLinea = false, ?string $nombreDescarga = null): BinaryFileResponse
    {
        $nombre = $nombreDescarga ?: ($this->nombre_original ?: basename($rutaAbsoluta));
        $mime = $this->mime_type ?: 'application/octet-stream';
        $fallback = Str::ascii($nombre);
        $fallback = preg_replace('/[\/\\\\"%]/', '_', $fallback) ?: 'archivo';

        if ($enLinea && $this->esVisualizableEnNavegador()) {
            $response = response()->file($rutaAbsoluta, [
                'Content-Type' => $mime,
                'X-Content-Type-Options' => 'nosniff',
            ]);
            $response->setContentDisposition(
                ResponseHeaderBag::DISPOSITION_INLINE,
                $nombre,
                $fallback,
            );

            return $response;
        }

        $response = response()->download($rutaAbsoluta, $nombre, [
            'Content-Type' => $mime,
            'X-Content-Type-Options' => 'nosniff',
        ]);
        $response->setContentDisposition(
            ResponseHeaderBag::DISPOSITION_ATTACHMENT,
            $nombre,
            $fallback,
        );

        return $response;
    }
}