<?php

declare(strict_types=1);

namespace App\DTOs\Intranet;

final readonly class PayloadEnvioActaExterna
{
    /**
     * @param  array<int, int>  $titularesFirmantesIds
     * @param  array<int, array{
     *   id_inscripcion_curso: int,
     *   id_estudiante: int,
     *   ins_id_oracle: ?int,
     *   rut: ?string,
     *   nombre_completo: string,
     *   promedio_parcial: ?float,
     *   nota_presentacion: ?float,
     *   tiene_rojo_sumativo: bool,
     *   nota_examen: ?float,
     *   examen_anulado: bool,
     *   motivo_anulacion_examen: ?string,
     *   porcentaje_asistencia: ?float,
     *   promedio_final: float,
     *   situacion_acta: string,
     *   notas_pendientes_count: int,
     *   detalle_calculo_acta: ?array
     * }>  $alumnos
     */
    public function __construct(
        public int $idCurso,
        public int $idActa,
        public int $idComponenteActa,
        public ?int $curCodigoOracle,
        public ?int $cbaIdOracle,
        public int $version,
        public string $rutTitularPrincipal,
        public array $titularesFirmantesIds,
        public int $idUsuarioActor,
        public bool $enviadoPorAdmin,
        public string $hashContenido,
        public array $alumnos,
        public ?int $agnoReal = null,
        public ?int $semestreReal = null,
        public ?string $ipEmisor = null,
    ) {}

    public function esPrimerEnvio(): bool
    {
        return $this->cbaIdOracle === null;
    }

    /**
     * Cuerpo numérico del RUT titular (sin guion ni DV), útil para columnas
     * escalares de Oracle como REG_CAB_ACTA.CBA_USUARIO cuando esperan solo cuerpo.
     */
    public function rutTitularSinDv(): string
    {
        return explode('-', $this->rutTitularPrincipal)[0];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id_curso'                => $this->idCurso,
            'id_acta'                 => $this->idActa,
            'id_componente_acta'      => $this->idComponenteActa,
            'cur_codigo_oracle'       => $this->curCodigoOracle,
            'cba_id_oracle'           => $this->cbaIdOracle,
            'version'                 => $this->version,
            'rut_titular_principal'   => $this->rutTitularPrincipal,
            'titulares_firmantes_ids' => $this->titularesFirmantesIds,
            'id_usuario_actor'        => $this->idUsuarioActor,
            'enviado_por_admin'       => $this->enviadoPorAdmin,
            'hash_contenido'          => $this->hashContenido,
            'alumnos'                 => $this->alumnos,
            'agno_real'               => $this->agnoReal,
            'semestre_real'           => $this->semestreReal,
            'ip_emisor'               => $this->ipEmisor,
        ];
    }
}
