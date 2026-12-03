<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Crea la infraestructura de auditoría de notas, histórico de actas enviadas,
 * bitácora de hitos y columnas de pre-acta en PostgreSQL (FEAT-05.1 / FEAT-05.2).
 *
 * Totalmente idempotente (IF NOT EXISTS) siguiendo la convención de migraciones 21-26.
 */
return new class extends Migration
{
    public function up(): void
    {
        // 1. Columnas de cierre externo confirmado en curso.curso
        DB::statement('ALTER TABLE curso.curso ADD COLUMN IF NOT EXISTS fecha_cierre timestamp');
        DB::statement('ALTER TABLE curso.curso ADD COLUMN IF NOT EXISTS cerrado_por integer');

        DB::statement(<<<'SQL'
            DO $$
            BEGIN
                IF NOT EXISTS (
                    SELECT 1 FROM pg_constraint
                    WHERE conname = 'fk_curso_cerrado_por'
                      AND conrelid = 'curso.curso'::regclass
                ) THEN
                    ALTER TABLE curso.curso
                        ADD CONSTRAINT fk_curso_cerrado_por
                        FOREIGN KEY (cerrado_por) REFERENCES usuario.usuario (id_usuario)
                        ON DELETE SET NULL;
                END IF;
            END $$;
        SQL);

        // 2. Columnas de pre-acta en curso.inscripcion_curso
        DB::statement('ALTER TABLE curso.inscripcion_curso ADD COLUMN IF NOT EXISTS nota_presentacion numeric(2,1)');
        DB::statement('ALTER TABLE curso.inscripcion_curso ADD COLUMN IF NOT EXISTS nota_examen numeric(2,1)');
        DB::statement('ALTER TABLE curso.inscripcion_curso ADD COLUMN IF NOT EXISTS examen_anulado boolean NOT NULL DEFAULT FALSE');
        DB::statement('ALTER TABLE curso.inscripcion_curso ADD COLUMN IF NOT EXISTS motivo_anulacion_examen varchar(120)');
        DB::statement('ALTER TABLE curso.inscripcion_curso ADD COLUMN IF NOT EXISTS porcentaje_asistencia numeric(5,2)');
        DB::statement('ALTER TABLE curso.inscripcion_curso ADD COLUMN IF NOT EXISTS promedio_final numeric(2,1)');
        DB::statement('ALTER TABLE curso.inscripcion_curso ADD COLUMN IF NOT EXISTS situacion_acta varchar(40)');
        DB::statement('ALTER TABLE curso.inscripcion_curso ADD COLUMN IF NOT EXISTS tiene_rojo_sumativo boolean NOT NULL DEFAULT FALSE');
        DB::statement('ALTER TABLE curso.inscripcion_curso ADD COLUMN IF NOT EXISTS notas_pendientes_count smallint NOT NULL DEFAULT 0');
        DB::statement('ALTER TABLE curso.inscripcion_curso ADD COLUMN IF NOT EXISTS detalle_calculo_acta jsonb');
        DB::statement('ALTER TABLE curso.inscripcion_curso ADD COLUMN IF NOT EXISTS fecha_calculo_preacta timestamp');

        // 3. Trazabilidad de nota mínima automática (1.0) en agenda.integrante_grupo
        DB::statement('ALTER TABLE agenda.integrante_grupo ADD COLUMN IF NOT EXISTS nota_cierre_automatica boolean NOT NULL DEFAULT FALSE');

        // 4. Tabla de historial de cambios de notas (sumativas y examen)
        DB::statement(<<<'SQL'
            CREATE TABLE IF NOT EXISTS agenda.historial_nota (
                id_historial_nota integer NOT NULL GENERATED ALWAYS AS IDENTITY,
                id_curso integer NOT NULL,
                id_actividad integer NOT NULL,
                id_asignado_actividad integer,
                id_estudiante integer NOT NULL,
                tipo_actividad varchar(20) NOT NULL,
                nota_anterior numeric(2,1),
                nota_nueva numeric(2,1),
                decimas_anteriores numeric(2,1),
                decimas_nuevas numeric(2,1),
                origen varchar(40) NOT NULL,
                motivo text,
                id_usuario_actor integer,
                titulares_firmantes_ids jsonb NOT NULL DEFAULT '[]'::jsonb,
                ejecutado_por_admin boolean NOT NULL DEFAULT FALSE,
                fecha_cambio timestamp NOT NULL DEFAULT now(),
                CONSTRAINT pk_historial_nota PRIMARY KEY (id_historial_nota),
                CONSTRAINT fk_historial_nota_curso FOREIGN KEY (id_curso)
                    REFERENCES curso.curso (id_curso) ON DELETE CASCADE,
                CONSTRAINT fk_historial_nota_actividad FOREIGN KEY (id_actividad)
                    REFERENCES agenda.actividad (id_actividad) ON DELETE CASCADE,
                CONSTRAINT fk_historial_nota_integrante FOREIGN KEY (id_asignado_actividad)
                    REFERENCES agenda.integrante_grupo (id_asignado_actividad) ON DELETE SET NULL,
                CONSTRAINT fk_historial_nota_estudiante FOREIGN KEY (id_estudiante)
                    REFERENCES usuario.estudiante (id_estudiante) ON DELETE CASCADE,
                CONSTRAINT fk_historial_nota_actor FOREIGN KEY (id_usuario_actor)
                    REFERENCES usuario.usuario (id_usuario) ON DELETE SET NULL
            )
        SQL);
        DB::statement('CREATE INDEX IF NOT EXISTS idx_historial_nota_curso_fecha ON agenda.historial_nota (id_curso, fecha_cambio DESC)');
        DB::statement('CREATE INDEX IF NOT EXISTS idx_historial_nota_actividad_est ON agenda.historial_nota (id_actividad, id_estudiante)');

        // 5. Tabla curso.acta (1 registro único por curso / componente genera_acta = true)
        DB::statement(<<<'SQL'
            CREATE TABLE IF NOT EXISTS curso.acta (
                id_acta integer NOT NULL GENERATED ALWAYS AS IDENTITY,
                id_curso integer NOT NULL,
                id_componente integer NOT NULL,
                cba_id_oracle bigint,
                cur_codigo_oracle bigint,
                estado_acta varchar(30) NOT NULL DEFAULT 'NO_ENVIADO',
                version_actual integer NOT NULL DEFAULT 0,
                hash_preacta_actual varchar(64),
                hash_ultimo_envio varchar(64),
                fecha_primer_envio timestamp,
                fecha_ultimo_envio timestamp,
                fecha_ultima_preacta timestamp,
                fecha_firma_externa timestamp,
                fecha_envio_registraduria timestamp,
                fecha_ultima_verificacion_externa timestamp,
                cabecera_oracle_cache jsonb,
                CONSTRAINT pk_acta PRIMARY KEY (id_acta),
                CONSTRAINT uq_acta_curso UNIQUE (id_curso),
                CONSTRAINT fk_acta_curso FOREIGN KEY (id_curso)
                    REFERENCES curso.curso (id_curso) ON DELETE CASCADE,
                CONSTRAINT fk_acta_componente FOREIGN KEY (id_componente)
                    REFERENCES curso.componente (id_componente) ON DELETE RESTRICT
            )
        SQL);

        // 6. Tabla curso.acta_envio (snapshots versionados v1, v2, ... de actas enviadas)
        DB::statement(<<<'SQL'
            CREATE TABLE IF NOT EXISTS curso.acta_envio (
                id_acta_envio integer NOT NULL GENERATED ALWAYS AS IDENTITY,
                id_acta integer NOT NULL,
                id_curso integer NOT NULL,
                version integer NOT NULL,
                cba_id_oracle bigint,
                hash_contenido varchar(64) NOT NULL,
                estado_envio varchar(30) NOT NULL,
                titulares_firmantes_ids jsonb NOT NULL DEFAULT '[]'::jsonb,
                id_usuario_actor integer,
                enviado_por_admin boolean NOT NULL DEFAULT FALSE,
                ip_emisor varchar(45),
                fecha_envio timestamp NOT NULL DEFAULT now(),
                snapshot_alumnos jsonb NOT NULL DEFAULT '[]'::jsonb,
                cabecera_oracle_snapshot jsonb,
                error_detalle text,
                CONSTRAINT pk_acta_envio PRIMARY KEY (id_acta_envio),
                CONSTRAINT uq_acta_envio_version UNIQUE (id_acta, version),
                CONSTRAINT fk_acta_envio_acta FOREIGN KEY (id_acta)
                    REFERENCES curso.acta (id_acta) ON DELETE CASCADE,
                CONSTRAINT fk_acta_envio_curso FOREIGN KEY (id_curso)
                    REFERENCES curso.curso (id_curso) ON DELETE CASCADE,
                CONSTRAINT fk_acta_envio_actor FOREIGN KEY (id_usuario_actor)
                    REFERENCES usuario.usuario (id_usuario) ON DELETE SET NULL
            )
        SQL);
        DB::statement('CREATE INDEX IF NOT EXISTS idx_acta_envio_curso_fecha ON curso.acta_envio (id_curso, fecha_envio DESC)');

        // 7. Tabla curso.acta_evento_log (bitácora cronológica de hitos y cambios de estado)
        DB::statement(<<<'SQL'
            CREATE TABLE IF NOT EXISTS curso.acta_evento_log (
                id_acta_evento_log integer NOT NULL GENERATED ALWAYS AS IDENTITY,
                id_curso integer NOT NULL,
                id_acta integer,
                tipo_evento varchar(50) NOT NULL,
                estado_anterior varchar(40),
                estado_nuevo varchar(40),
                id_usuario_actor integer,
                titulares_firmantes_ids jsonb NOT NULL DEFAULT '[]'::jsonb,
                ejecutado_por_admin boolean NOT NULL DEFAULT FALSE,
                mensaje text,
                payload jsonb,
                fecha_evento timestamp NOT NULL DEFAULT now(),
                CONSTRAINT pk_acta_evento_log PRIMARY KEY (id_acta_evento_log),
                CONSTRAINT fk_acta_evento_log_curso FOREIGN KEY (id_curso)
                    REFERENCES curso.curso (id_curso) ON DELETE CASCADE,
                CONSTRAINT fk_acta_evento_log_acta FOREIGN KEY (id_acta)
                    REFERENCES curso.acta (id_acta) ON DELETE SET NULL,
                CONSTRAINT fk_acta_evento_log_actor FOREIGN KEY (id_usuario_actor)
                    REFERENCES usuario.usuario (id_usuario) ON DELETE SET NULL
            )
        SQL);
        DB::statement('CREATE INDEX IF NOT EXISTS idx_acta_evento_log_curso_fecha ON curso.acta_evento_log (id_curso, fecha_evento DESC)');
    }

    public function down(): void
    {
        DB::statement('DROP TABLE IF EXISTS curso.acta_evento_log');
        DB::statement('DROP TABLE IF EXISTS curso.acta_envio');
        DB::statement('DROP TABLE IF EXISTS curso.acta');
        DB::statement('DROP TABLE IF EXISTS agenda.historial_nota');

        DB::statement('ALTER TABLE agenda.integrante_grupo DROP COLUMN IF EXISTS nota_cierre_automatica');

        DB::statement('ALTER TABLE curso.inscripcion_curso DROP COLUMN IF EXISTS fecha_calculo_preacta');
        DB::statement('ALTER TABLE curso.inscripcion_curso DROP COLUMN IF EXISTS detalle_calculo_acta');
        DB::statement('ALTER TABLE curso.inscripcion_curso DROP COLUMN IF EXISTS notas_pendientes_count');
        DB::statement('ALTER TABLE curso.inscripcion_curso DROP COLUMN IF EXISTS tiene_rojo_sumativo');
        DB::statement('ALTER TABLE curso.inscripcion_curso DROP COLUMN IF EXISTS situacion_acta');
        DB::statement('ALTER TABLE curso.inscripcion_curso DROP COLUMN IF EXISTS promedio_final');
        DB::statement('ALTER TABLE curso.inscripcion_curso DROP COLUMN IF EXISTS porcentaje_asistencia');
        DB::statement('ALTER TABLE curso.inscripcion_curso DROP COLUMN IF EXISTS motivo_anulacion_examen');
        DB::statement('ALTER TABLE curso.inscripcion_curso DROP COLUMN IF EXISTS examen_anulado');
        DB::statement('ALTER TABLE curso.inscripcion_curso DROP COLUMN IF EXISTS nota_examen');
        DB::statement('ALTER TABLE curso.inscripcion_curso DROP COLUMN IF EXISTS nota_presentacion');

        DB::statement('ALTER TABLE curso.curso DROP CONSTRAINT IF EXISTS fk_curso_cerrado_por');
        DB::statement('ALTER TABLE curso.curso DROP COLUMN IF EXISTS cerrado_por');
        DB::statement('ALTER TABLE curso.curso DROP COLUMN IF EXISTS fecha_cierre');
    }
};
