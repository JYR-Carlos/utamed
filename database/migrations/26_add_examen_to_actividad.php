<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Habilita el tipo de actividad especial 'EXAMEN' en PostgreSQL:
 *  - Agrega el valor 'EXAMEN' a agenda.en_tipo_actividad.
 *  - Permite id_unidad = NULL únicamente para actividades de tipo 'EXAMEN'
 *    (al crear un curso aún no existen unidades y el examen abarca todo el ramo).
 *  - Garantiza mediante índice único parcial máximo 1 actividad EXAMEN por
 *    componente (en la carrera actual corresponde al componente con genera_acta = true).
 *
 * PostgreSQL no permite usar un valor nuevo de ENUM dentro de la misma
 * transacción que lo crea (ALTER TYPE ... ADD VALUE), por lo que esta migración
 * se ejecuta fuera de una transacción envolvente ($withinTransaction = false).
 */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        DB::statement("ALTER TYPE agenda.en_tipo_actividad ADD VALUE IF NOT EXISTS 'EXAMEN'");

        DB::statement('ALTER TABLE agenda.actividad ALTER COLUMN id_unidad DROP NOT NULL');

        DB::statement(<<<'SQL'
            DO $$
            BEGIN
                IF NOT EXISTS (
                    SELECT 1
                    FROM pg_constraint
                    WHERE conname = 'chk_actividad_unidad_requerida_salvo_examen'
                      AND conrelid = 'agenda.actividad'::regclass
                ) THEN
                    ALTER TABLE agenda.actividad
                        ADD CONSTRAINT chk_actividad_unidad_requerida_salvo_examen
                        CHECK (tipo_actividad = 'EXAMEN'::agenda.en_tipo_actividad OR id_unidad IS NOT NULL);
                END IF;
            END $$;
        SQL);

        DB::statement(<<<'SQL'
            CREATE UNIQUE INDEX IF NOT EXISTS uq_actividad_examen_por_componente
                ON agenda.actividad (id_componente)
                WHERE tipo_actividad = 'EXAMEN'::agenda.en_tipo_actividad
        SQL);
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS agenda.uq_actividad_examen_por_componente');

        DB::statement(<<<'SQL'
            ALTER TABLE agenda.actividad
                DROP CONSTRAINT IF EXISTS chk_actividad_unidad_requerida_salvo_examen
        SQL);

        // Solo restaura NOT NULL si no existen filas con id_unidad IS NULL.
        DB::statement(<<<'SQL'
            DO $$
            BEGIN
                IF NOT EXISTS (SELECT 1 FROM agenda.actividad WHERE id_unidad IS NULL) THEN
                    ALTER TABLE agenda.actividad ALTER COLUMN id_unidad SET NOT NULL;
                END IF;
            END $$;
        SQL);
    }
};
