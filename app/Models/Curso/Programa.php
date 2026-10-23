<?php

namespace App\Models\Curso;

use App\Models\Base\Curso\BasePrograma;
use App\Services\ProgramaService;
use App\Syllabus\SyllabusSecciones;
use App\Traits\BloqueablePorCursoCerrado;
use Illuminate\Validation\ValidationException;

/**
 * Modelo Programa
 * 
 * Extiende de BasePrograma (auto-generado)
 * Agrega aquí tus personalizaciones, relaciones adicionales, etc.
 */
class Programa extends BasePrograma
{
    use BloqueablePorCursoCerrado;

    /** Estados que sellan el documento (mismo criterio que `estaSellado()` en syllabusEstado.ts). */
    public const ESTADOS_SELLADOS = ['APROBADO', 'PUBLICADO'];

    public const MENSAJE_SELLADO = 'El syllabus aprobado es inmutable y no admite modificaciones.';

    protected $casts = [
        'data_syllabus' => 'array',
    ];

    /**
     * La aprobación es el acto oficial terminal del programa: sellado, no se
     * edita, no se versiona, no se rechaza ni se elimina, sea cual sea el rol
     * (decisión 2026-10-21, SEC-01).
     */
    public function estaSellado(): bool
    {
        return in_array($this->estado, self::ESTADOS_SELLADOS, true);
    }

    /**
     * Candado para las escrituras sobre el programa vigente.
     *
     * @throws ValidationException 422 en JSON; en Inertia vuelve con `errors.programa`.
     */
    public function asegurarEditable(): void
    {
        if ($this->estaSellado()) {
            throw ValidationException::withMessages(['programa' => self::MENSAJE_SELLADO]);
        }
    }

    /**
     * Devuelve el tipo de syllabus: 'BASICO', 'COMPLETO', o null si no está definido.
     */
    public function getTipoSyllabus(): ?string
    {
        return $this->data_syllabus['metadata']['tipo_syllabus'] ?? null;
    }

    /**
     * Devuelve el porcentaje de completitud del programa (0-100).
     */
    public function getCompletenessPercentage(): int
    {
        return ProgramaService::calculateCompletenessPercentage($this);
    }

    /**
     * Devuelve true si el programa tiene todas las secciones requeridas completas.
     */
    public function isCompleteWithAllSections(): bool
    {
        return ProgramaService::isComplete($this);
    }

    /**
     * Devuelve las secciones requeridas según el tipo de syllabus.
     */
    public function getRequiredSecciones(): array
    {
        return ProgramaService::getRequiredSecciones($this);
    }

    /**
     * Devuelve las secciones del data_syllabus.
     */
    public function getSecciones(): SyllabusSecciones
    {
        return ProgramaService::getSecciones($this);
    }

    /**
     * True si el estado es BASICO_COMPLETO.
     */
    public function isBasicoCompleto(): bool
    {
        return $this->estado === 'BASICO_COMPLETO';
    }

    /**
     * True si el tipo de syllabus es BASICO.
     */
    public function isBasico(): bool
    {
        return $this->getTipoSyllabus() === 'BASICO';
    }

    /**
     * True si el estado es COMPLETO.
     */
    public function isCompletoState(): bool
    {
        return $this->estado === 'COMPLETO';
    }
}