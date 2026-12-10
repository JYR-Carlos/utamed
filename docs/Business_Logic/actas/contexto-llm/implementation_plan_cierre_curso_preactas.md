# Plan Final de Implementación (Greenfield): Motor de Pre-Actas, Examen Especial, Auditoría y Cierre Externo (`FEAT-05`)

> **Rama de trabajo**: `feat/cierre-curso-preactas` (originada desde `main`, worktree limpio)
> **Tarjetas Trello sincronizadas**: [`#94 · FEAT-05`](https://trello.com/c/SOnZUru1) · [`#223 · FEAT-05.1`](https://trello.com/c/SuESgPyd) · [`#224 · FEAT-05.2`](https://trello.com/c/PpTcKJQi) (asignadas a Tomás Silva y Francisco / CHOPANCHO)

---

## 1. Principios de Diseño Acordados

1. **Libertad de docencia total (sin estados intermedios, sin períodos, sin envío automático)**:
   - El profesor puede modificar notas sumativas antes y después del examen, modificar asistencia, habilitar y evaluar el examen cuando estime conveniente, y **enviar o reenviar el acta cuantas veces quiera** mientras no se cierre oficialmente en Intranet.
   - **Una sola acta por curso (componente principal `genera_acta = true`)**: el primer envío crea la cabecera en Oracle (`CBA_ID`, con `CBA_FECHA_CIERRE = NULL`); cada reenvío **modifica esa misma acta**.
2. **Cierre oficial exclusivamente externo (Oracle `REGISTRADURIA.REG_CAB_ACTA`)**:
   - La firma oficial y el envío a Registraduría son procesos externos que UTAMED **solo consulta**.
   - Verificado en vivo en Oracle: **`CBA_FECHA_CIERRE IS NOT NULL`** indica firma/cierre oficial. La segunda condición (envío a Registraduría) queda encapsulada en el contrato `ActaExternaStatusChecker` para incorporarse apenas TI confirme columna/tabla.
   - Recién cuando se confirma externamente el cierre oficial, el curso pasa en UTAMED a **`CERRADO`** (`FIRMADO_INTRANET`) y se activa el candado total.
   - *(Trabajo futuro postergado)*: comando cron semanal `actas:verificar-estado-externo` para sincronización automática masiva. En esta iteración la consulta ocurre en vivo antes de cada envío/reenvío y vía verificación manual bajo demanda.
3. **Envío sin notas prohibido + función separada de relleno con `1.0`**:
   - **No se puede enviar un acta si existen notas pendientes** en sumativas `visible = true` (ni alumnos `A_EXAMEN` sin nota de examen).
   - Se provee una **función independiente** (`rellenarNotasFaltantesConMinima`) que el docente (o un Admin en su representación) puede ejecutar en cualquier momento para asignar automáticamente **`1.0`** (`nota_cierre_automatica = true`) en donde falten notas. Estas notas siguen siendo editables después mientras el acta no se firme en Intranet.
4. **Representación legal por Administrador con trazabilidad completa**:
   - El Admin no figura como firmante legal: al enviar/reenviar un acta o ejecutar el relleno con `1.0`s, actúa **en representación del/los docente(s) titular(es) firmante(s)** (en Oracle `CBA_USUARIO` figura el RUT del titular principal del componente/curso, ya que la columna es escalar).
   - En la auditoría interna de UTAMED (`curso.acta_envio`, `curso.acta_evento_log`, `agenda.historial_nota`) se guarda **`titulares_firmantes_ids`** como arreglo de llaves (`integer[]` / `array_agg` de `id_usuario` de todos los titulares firmantes, soportando cursos con más de un titular/colegiado), junto con `id_usuario_actor` (quien apretó el botón) y el booleano **`ejecutado_por_admin`** (`enviado_por_admin` en envíos de acta).
5. **Examen como Actividad Especial (`TipoActividad::EXAMEN`)**:
   - Todas las asignaturas tienen 1 actividad especial `EXAMEN` en el componente principal (`genera_acta = true`), generada desde el inicio con `visible = false`, `es_grupal = false`, `ponderacion = 0` (no entra en `PP` ni en la suma `100%` de sumativas). El docente decide cuándo hacerla visible y evaluarla.
   - Rige la invariante general **`visible` ↔ grupos**: una actividad invisible no puede crear grupos (incluidos los individuales) y una actividad con grupos no puede ocultarse.
6. **Validación e invalidación reactiva (Event-Based)**:
   - Cada cambio en notas, asistencia o actividades encola (`ShouldQueueAfterCommit`) el recálculo de pre-acta.
   - Si un cambio invalida condiciones previas (ej. alumno rindió examen, luego el docente sube una sumativa y queda `EXIMIDO`, o baja asistencia y queda `REPROBADO_INASISTENCIA`), la nota del examen **queda registrada en BD e historial, pero marcada con `examen_anulado = true` y no cuenta para `PF`**. Si vuelve a requerir examen más adelante, se rehabilita automáticamente.
7. **Tres capas obligatorias de registro histórico**:
   - **Cambios de notas**: `agenda.historial_nota`
   - **Fechas de hitos y cambios de estado**: `curso.acta_evento_log`
   - **Estados y snapshots de actas enviadas**: `curso.acta` + `curso.acta_envio` (versiones `1, 2, 3...`)

---

## 2. Flujo End-to-End (Event-Based)

```mermaid
flowchart TD
    A["Curso ABIERTO<br/>(Libertad total de docencia)"] --> B["Docente/Admin modifica sumativa, examen,<br/>asistencia o ejecuta Rellenar 1.0s"]
    B --> C["Auditoría síncrona<br/>historial_nota + acta_evento_log<br/>(actor + titulares_firmantes_ids[] + ejecutado_por_admin)"]
    C -.->|"afterCommit()"| D["Listener Queued (ShouldQueueAfterCommit):<br/>RecalcularPreActaCursoListener<br/>- Calcula PP, NP, Asistencia, Situación, Pendientes<br/>- Anula / rehabilita EXAMEN sin borrarlo<br/>- Compara SHA-256 -> ENVIADO o DESACTUALIZADO"]
    D --> E["Pre-acta al día en curso.inscripcion_curso"]

    A --> F["Docente (o Admin en representación)<br/>solicita Enviar / Reenviar Acta"]
    F --> G{"1. Consulta en vivo Oracle REG_CAB_ACTA<br/>¿CBA_FECHA_CIERRE != NULL o Registraduría?"}
    G -- "SÍ" --> H["Rechaza (RECHAZADO_FIRMADA)<br/>estado_acta = FIRMADO_INTRANET<br/>estado_interno = CERRADO"]
    H --> I["Candado Definitivo ACTIVO<br/>EnsureCursoAbierto + CursoLockGuard (423 Locked)"]
    G -- "NO" --> J{"2. Validaciones locales<br/>¿Sumativas visibles = 100% y 0 notas faltantes?"}
    J -- "NO" --> K["Rechaza con detalle de faltantes<br/>(sugiere completar o usar Rellenar 1.0s)"]
    J -- "SÍ" --> L["v1: crea 1 REG_CAB_ACTA (CBA_FECHA_CIERRE=NULL)<br/>v2+: modifica mismo CBA_ID<br/>Guarda snapshot + hash en curso.acta_envio<br/>(titulares_firmantes_ids[] + actor + enviado_por_admin)<br/>estado_acta = ENVIADO"]
```

---

## 3. Modelo de Estados

### 3.1. `curso.curso.estado_interno` (`App\Enums\Curso\EstadoCurso`)
- **`ABIERTO`** *(acepta `'activo'` histórico)*: Estado operativo durante toda la docencia, cálculo de pre-actas, examen y envíos/reenvíos sin firma oficial.
- **`CERRADO`**: Solo al confirmarse cierre/firma oficial externa en Oracle. Activa el bloqueo total (incluso para SuperAdmin): notas, actividades, `EXAMEN`, grupos, asistencia, entregas/agenda, **mensajería**, inscripciones, componentes, unidades, equipo/permisos y edición de syllabus/curso (incluidos destinos de réplica). Permite siempre lectura (`GET`) y copias como **origen** sin grupos (`CursoController::copiar`, `AdminProgramaController::replicar`, `CopiaActividadesController::copiar`). **Sin reapertura.**

### 3.2. `curso.curso.estado_acta` (`App\Enums\Curso\EstadoActa`)
- `NO_ENVIADO` → nunca enviada a Oracle.
- `PREACTA_CALCULADA` → pre-acta local calculada, aún no enviada.
- `ENVIADO` → enviada/modificada en Oracle (`CBA_ID` abierto) y alineada con la pre-acta local (`hash_preacta_actual === hash_ultimo_envio`).
- `DESACTUALIZADO` → ya existe un acta enviada en Oracle, pero el hash determinístico actual de la pre-acta difiere del hash del último envío (`hash_preacta_actual !== hash_ultimo_envio`; ver detalle en §6.2), requiriendo reenvío para actualizar el acta abierta en Oracle.
- `FIRMADO_INTRANET` → confirmada firma/cierre oficial externo (`CBA_FECHA_CIERRE IS NOT NULL` o Registraduría) → fuerza `estado_interno = CERRADO`.

### 3.3. `curso.inscripcion_curso.situacion_acta` (`App\Enums\Curso\SituacionActa`)
- `INCOMPLETO` *(mientras existan sumativas visibles sin nota que impiden cerrar situación definitiva)*
- `EXIMIDO` · `A_EXAMEN` · `APROBADO_EXAMEN` · `REPROBADO_EXAMEN` · `REPROBADO_NOTA` *(nota `< 3.2`, sin derecho a examen porque bajo ponderación `80/20` nunca alcanza `4.0`)* · `REPROBADO_INASISTENCIA`

---

## 4. Plan de Ejecución por Bloques (Sincronizado con Trello)

### Bloque 1 — [`FEAT-05.1`](https://trello.com/c/SuESgPyd) (`5 pts`)
Base de datos, actividad `EXAMEN`, invariante `visible` ↔ grupos, auditoría de notas, función separada de relleno con `1.0` y candado por cierre externo:

1. **Migración PostgreSQL idempotente `database/migrations/26_add_motor_actas_examen_y_auditoria.php`** *(las `24` y `25` ya existen en `main`)*:
   - `ALTER TYPE agenda.en_tipo_actividad ADD VALUE IF NOT EXISTS 'EXAMEN'`.
   - `curso.curso`: `fecha_cierre timestamp null`, `cerrado_por integer null`.
   - `curso.inscripcion_curso`: `nota_presentacion numeric(2,1) null`, `nota_examen numeric(2,1) null`, `examen_anulado boolean not null default false`, `motivo_anulacion_examen varchar(120) null`, `porcentaje_asistencia numeric(5,2) null`, `promedio_final numeric(2,1) null`, `situacion_acta varchar(40) null`, `tiene_rojo_sumativo boolean not null default false`, `notas_pendientes_count smallint not null default 0`, `detalle_calculo_acta jsonb null`, `fecha_calculo_preacta timestamp null`.
   - `agenda.integrante_grupo`: `nota_cierre_automatica boolean not null default false`.
   - `agenda.historial_nota`: `id_historial_nota`, `id_curso`, `id_actividad`, `id_integrante_grupo`, `id_estudiante`, `tipo_actividad`, `nota_anterior`, `nota_nueva`, `decimas_anteriores`, `decimas_nuevas`, `origen`, `motivo`, `id_usuario_actor`, `titulares_firmantes_ids integer[]` *(o `jsonb` generado vía `array_agg` de `id_usuario`)*, `ejecutado_por_admin boolean default false`, `fecha_cambio`.
   - `curso.acta`: 1:1 único por `id_curso` (`UNIQUE`) y `id_componente` (`genera_acta = true`), `cba_id_oracle`, `cur_codigo_oracle`, `estado_acta`, `version_actual`, `hash_preacta_actual varchar(64) null`, `hash_ultimo_envio varchar(64) null`, `fecha_primer_envio`, `fecha_ultimo_envio`, `fecha_ultima_preacta`, `fecha_firma_externa`, `fecha_envio_registraduria`, `fecha_ultima_verificacion_externa`, `cabecera_oracle_cache jsonb`.
   - `curso.acta_envio`: histórico 1:N (`version`, `cba_id_oracle`, `hash_contenido varchar(64)`, `estado_envio`, `titulares_firmantes_ids integer[]`, `id_usuario_actor`, `enviado_por_admin boolean default false`, `ip_emisor`, `fecha_envio`, `snapshot_alumnos jsonb`, `cabecera_oracle_snapshot jsonb`, `error_detalle`).
   - `curso.acta_evento_log`: bitácora cronológica de hitos (`id_curso`, `id_acta`, `tipo_evento`, `estado_anterior`, `estado_nuevo`, `id_usuario_actor`, `titulares_firmantes_ids integer[]`, `ejecutado_por_admin boolean default false`, `mensaje`, `payload jsonb`, `fecha_evento`).
2. **Enums y Modelos**:
   - `App\Enums\DB\TipoActividad::EXAMEN` (+ helper `esEvaluacionNumerica()`).
   - `App\Enums\Curso\EstadoCurso` (`ABIERTO`, `CERRADO`), `EstadoActa`, `SituacionActa`.
   - Nuevos modelos: `HistorialNota`, `Acta`, `ActaEnvio`, `ActaEventoLog`, y actualización de `Curso`, `InscripcionCurso`, `IntegranteGrupo`.
3. **Actividad Especial `EXAMEN` + Invariante `visible` ↔ Grupos**:
   - `App\Services\Curso\ExamenActividadService`: crea automáticamente 1 actividad `EXAMEN` (`visible = false`, `es_grupal = false`, `ponderacion = 0`) en el componente `genera_acta = true` al crear o copiar curso (`CursoService::create`, `CursoService::copiar`). Protege contra eliminación, duplicación o cambio de tipo/modalidad/ponderación.
   - `GrupoIndividualService`, `DocenteActivityController`, `CopiaActividadesService`, `CursoService`: actividades `visible = false` no crean grupos; actividades con grupos no pueden ocultarse; volver visible una actividad individual (incluido `EXAMEN`) genera sus grupos individuales.
   - Ajustar bifurcaciones `SUMATIVA vs FORMATIVA` en controladores/servicios para que `EXAMEN` evalúe numéricamente sin contaminar `PP` (`RendimientoCursoEstudiante`).
4. **Auditoría de Notas y Función Separada de Relleno con `1.0`**:
   - `App\Services\Curso\HistorialNotaService`: hook en `storeEvaluacion`, `updateIntegrante`, `recalcularNotasIndividuales` que persiste en `agenda.historial_nota` y emite `NotaCursoModificada`.
   - `App\Services\Curso\RellenoNotasMinimasService`: función explícita separada que rellena con `1.0` (`nota_cierre_automatica = true`) tanto las sumativas `visible = true` sin nota como la actividad `EXAMEN` para alumnos en situación `A_EXAMEN` ausentes sin nota puesta manualmente, invocada por docente titular o por Admin en su representación (`ejecutado_por_admin = true`, `titulares_firmantes_ids`, `id_usuario_actor`), registrando cada cambio en `agenda.historial_nota` + `curso.acta_evento_log` y disparando recálculo (tras el cual los ausentes a examen se calculan igual que cualquier nota `1.0`: `REPROBADO_EXAMEN`, `80/20`).
5. **Candado Definitivo por Cierre Externo**:
   - `CursoCerradoException` (`423 Locked`), `CursoLockGuard`, middleware `EnsureCursoAbierto` (`'curso.abierto'`) en `bootstrap/app.php` y `routes/web.php`.
   - Solo bloquea cuando `curso.estado_interno === CERRADO` / `FIRMADO_INTRANET` (incluyendo bypass de SuperAdmin en `HasBasePolicyMethods::before()`), bloqueando evaluaciones, actividades/`EXAMEN`, grupos, asistencia, entregas/agenda, mensajería, inscripciones, componentes, equipo y syllabus destino; permitiendo `GET` y copias como origen sin grupos.

---

### Bloque 2 — [`FEAT-05.2`](https://trello.com/c/PpTcKJQi) (`5 pts`)
Motor reactivo de pre-actas, anulación/rehabilitación no destructiva del examen, verificación externa Oracle e historial versionado de actas enviadas:

1. **`App\Services\Curso\CalculoActaCursoService`**:
   - Calcula sobre sumativas `visible = true` + asistencia por componente (fallback **`0%` Cátedra / `70%` Taller y Laboratorio** cuando `porcentaje_asistencia_obligatoria` sea `null`) + actividad `EXAMEN`:
     - Si faltan sumativas visibles sin nota para un estudiante, cuenta `notas_pendientes_count` y reporta `INCOMPLETO` (sin inventar `1.0` destructivamente).
     - Con sumativas completas: `PP` (redondeo doble paso Art. 25: 2 decimales → 1 decimal), regla del rojo interna de la carrera (`< 4.0` → `NP = min(PP, 3.9)`), asistencia por componente (`REPROBADO_INASISTENCIA`, `PF = min(PP, 3.9)`), nota insuficiente bajo `3.2` (`REPROBADO_NOTA`, `PF = NP`, sin derecho a examen bajo `80/20`), eximición (`EXIMIDO`, `PF = NP`) y examen `80/20` umbral `4.2` (`EX < 4.2` → `redondearNota(0.8*NP + 0.2*EX)`; `EX >= 4.2` → `redondearNota(0.8*PP + 0.2*EX)`).
   - **Invalidación / rehabilitación no destructiva del examen**: si el alumno tiene nota registrada en `EXAMEN` pero ahora es `EXIMIDO`, `REPROBADO_NOTA` (`< 3.2`) o `REPROBADO_INASISTENCIA`, conserva intacta `nota_examen` en BD/historial, marca `examen_anulado = true` + `motivo_anulacion_examen`, no la usa en `PF` y registra `EXAMEN_ANULADO` en `acta_evento_log`. Si vuelve a cumplir condición de examen, marca `examen_anulado = false` y registra `EXAMEN_REHABILITADO`.
   - Compara `hash_preacta_actual` contra `hash_ultimo_envio`: si difieren habiendo envío previo, marca `DESACTUALIZADO` (y registra `ACTA_DESACTUALIZADA`); si vuelven a coincidir, restaura `ENVIADO` (ver §6.2).
2. **Pipeline Event-Based (`ShouldQueueAfterCommit`)**:
   - Eventos: `NotaCursoModificada`, `AsistenciaCursoModificada`, `EstructuraEvaluativaModificada`, `NotasMinimasRellenadas`, `PreActaRecalculada`, `ActaFirmaExternaDetectada`.
   - Listener `RecalcularPreActaCursoListener` (`implements ShouldQueueAfterCommit`) conectado a la cola `database` existente (ver §6.3).
3. **Verificación Externa Oracle (`ActaExternaStatusChecker` + `OracleActaStatusService`)**:
   - Consulta en vivo `REGISTRADURIA.REG_CAB_ACTA` por `CBA_ID` / `CUR_CODIGO` del componente `genera_acta = true`.
   - Evalúa `CBA_FECHA_CIERRE IS NOT NULL` + hook configurable para condición de envío a Registraduría (a confirmar por TI).
   - Al detectar cierre oficial externo: transiciona atómicamente (`lockForUpdate()`) a `estado_acta = FIRMADO_INTRANET`, `estado_interno = CERRADO`, guarda `fecha_firma_externa`, `fecha_cierre`, log en `curso.acta_evento_log` y dispara `ActaFirmaExternaDetectada`.
   - *(Postergado a trabajo futuro)*: comando cron semanal `actas:verificar-estado-externo`.
4. **Orquestación de Envío/Reenvío y Snapshots (`ActaEnvioService`)**:
   - Consulta `sincronizarEstadoExterno()` antes de emitir (si firmada → `RECHAZADO_FIRMADA` + cierra curso + `CursoCerradoException`).
   - Valida: sumativas `visible = true` suman **`100%`** por componente evaluable, **`0` notas sumativas pendientes** y **`0` alumnos `A_EXAMEN` sin nota de examen** (si faltan, rechaza indicando completar manualmente o usar `RellenoNotasMinimasService`).
   - Recibe `$actor` y resuelve el arreglo `titulares_firmantes_ids` (`ejecutado_por_admin = $actor es Admin y no figura entre los titulares`), envía/actualiza el mismo `cba_id_oracle` (mediante contrato desacoplado hacia el writer Oracle de `FEAT-05` Sub-bloques 2–4), guarda `hash_ultimo_envio`, snapshot versionado (`v1, v2...`) en `curso.acta_envio` con `enviado_por_admin` y registra fecha en `curso.acta` + `curso.acta_evento_log`.

---

## 5. Verification Plan (Pest 4 / PHPUnit)

```bash
php artisan test --filter=ExamenActividad
php artisan test --filter=RellenoNotasMinimas
php artisan test --filter=CalculoActaCurso
php artisan test --filter=CierreExternoActa
```

1. **Actividad `EXAMEN` + Invariante `visible` ↔ Grupos**: auto-generación oculta y sin grupos al crear/copiar curso; exclusión de `PP` y de validación `100%`; bloqueo de grupos en invisibles y de ocultar actividades con grupos; creación automática de grupos individuales al hacer visible.
2. **Función separada de relleno con `1.0` + representación Admin**:
   - Envío de acta falla si existen sumativas `visible = true` sin nota o alumnos `A_EXAMEN` sin nota.
   - `RellenoNotasMinimasService` pone `1.0` (`nota_cierre_automatica = true`) tanto en sumativas visibles sin nota como en la actividad `EXAMEN` de alumnos `A_EXAMEN` ausentes sin nota manual, sigue permitiendo edición posterior del docente, graba `agenda.historial_nota` con `titulares_firmantes_ids` (incluyendo cursos con múltiples titulares), `id_usuario_actor` y `ejecutado_por_admin = true` cuando lo ejecuta un Admin.
3. **Libertad de docencia + recálculo reactivo + anulación/rehabilitación no destructiva**:
   - Editar sumativas antes y después del examen o tras enviar acta v1 está permitido, registra `historial_nota`, marca `estado_acta = DESACTUALIZADO` cuando cambia el hash SHA-256 (y vuelve a `ENVIADO` si se revierte al valor original) y ejecuta `RecalcularPreActaCursoListener` (`ShouldQueueAfterCommit`).
   - Redondeo doble paso Art. 25 (`4.346 → 4.35 → 4.4`, `3.946 → 3.95 → 4.0`) y fallback de asistencia (`0%` en Cátedra vs `70%` en Taller/Laboratorio cuando `porcentaje_asistencia_obligatoria` es `null`).
   - Alumno con `PP < 3.2` (ej. `3.1`) queda `REPROBADO_NOTA` sin derecho a examen (`PF = 3.1`); alumno con `3.2` sí tiene derecho a examen (`A_EXAMEN`).
   - Alumno con examen `5.0` cuya sumativa sube y queda `EXIMIDO`, o baja dejándolo `REPROBADO_NOTA` (`< 3.2`), o baja asistencia dejándolo `REPROBADO_INASISTENCIA`: mantiene `nota_examen = 5.0` intacta, marca `examen_anulado = true`, no la incluye en `PF` y registra `EXAMEN_ANULADO`. Si luego vuelve a requerir examen, se rehabilita (`examen_anulado = false`) y aplica `80/20`.
4. **Reenvío idempotente + snapshots + representación Admin**:
   - v1 crea `curso.acta` + `curso.acta_envio (v1)` con `hash_contenido`; v2 reutiliza el mismo `cba_id_oracle` y agrega `curso.acta_envio (v2)` con `enviado_por_admin`, `titulares_firmantes_ids` y `id_usuario_actor`.
5. **Cierre oficial externo (`REG_CAB_ACTA`) + candado total**:
   - Mock de `ActaExternaStatusChecker` con `CBA_FECHA_CIERRE != null` transiciona el curso a `FIRMADO_INTRANET` + `CERRADO`, rechaza reenvío (`RECHAZADO_FIRMADA`) y bloquea todas las rutas mutadoras (incluyendo SuperAdmin, examen, mensajería y agenda), permitiendo solo `GET` y copias sin grupos como origen.

---

## 6. Profundización Técnica: Sistema de Cálculo, Detección de Cambios y Arquitectura de Eventos

### 6.1. Sistema de Cálculo Reglamentario (`CalculoActaCursoService`)

#### Parámetros centralizados (vigentes para la carrera, extensibles a configuración por curso)
Mientras no exista configuración por curso al crearlo, `CalculoActaCursoService` centraliza en un solo lugar las constantes reglamentarias:
- `PESO_PRESENTACION = 0.80` y `PESO_EXAMEN = 0.20`
- `NOTA_APROBACION = 4.0` y `TOPE_NP_CON_ROJO = 3.9` *(regla interna de la carrera)*
- **`UMBRAL_DERECHO_EXAMEN = 3.2`**: bajo ponderación `80/20` con escala `1.0–7.0`, $0.8 \times 3.1 + 0.2 \times 7.0 = 3.88 \approx 3.9 < 4.0$ (matemáticamente imposible aprobar), mientras $0.8 \times 3.2 + 0.2 \times 7.0 = 3.96 \approx 4.0$.
- **`UMBRAL_APROBACION_EXAMEN = 4.2`**: con $NP = 3.9$, $0.8 \times 3.9 + 0.2 \times 4.2 = 3.96 \approx 4.0$.
- **Redondeo doble paso (Art. 25)**: `redondearNota(float $x): float => round(round($x, 2, PHP_ROUND_HALF_UP), 1, PHP_ROUND_HALF_UP)` (primero a 2 decimales y luego sube la décima si la centésima es $\ge 5$; ej. `4.346 → 4.35 → 4.4`, `3.946 → 3.95 → 4.0`).
- **Fallback de asistencia por tipo de componente** *(alineado con `docs/Business_Logic/actas/actas.md` cuando `componente.porcentaje_asistencia_obligatoria` es `null`)*:
  - **Cátedra**: `0.0%` (libre salvo que el componente fije porcentaje explícito).
  - **Taller / Laboratorio**: `70.0%`.

#### Recolección de entradas por estudiante (`estado_inscripcion = 'INSCRITO'`)
1. **Componentes y pesos**: lee `SeccionIXContenido` del programa vigente del curso (peso $w_c$ por componente). Si aún no existe syllabus con pesos completos, aplica pesos normalizados entre componentes con sumativas visibles y deja advertencia en `detalle_calculo_acta`.
2. **Actividades sumativas**: filtra únicamente `tipo_actividad = 'SUMATIVA'` y `visible = true`. Para cada una obtiene la nota efectiva `COALESCE(integrante_grupo.nota_individual, actividad_asignada_grupo.nota)` **sin inventar `1.0`s**. Cuenta cuántas resultan `null` en `notas_pendientes_count`.
3. **Asistencia por componente**: sobre `curso.clase` y `curso.asistencia`, calcula para cada componente con clases registradas $\text{asist}_c = \frac{\text{presentes}_c}{\text{total\_clases}_c} \times 100$ y la compara contra $\text{umbral}_c = \text{componente.porcentaje\_asistencia\_obligatoria} \ ?? \ (\text{esCatedra} ? 0.0 : 70.0)$. Guarda el desglose por componente en `detalle_calculo_acta` y el menor porcentaje entre componentes con exigencia $> 0$ en `porcentaje_asistencia`.
4. **Actividad `EXAMEN`**: busca la nota registrada `COALESCE(ig.nota_individual, aag.nota)` en la actividad `tipo_actividad = 'EXAMEN'` del curso (puede existir incluso si el estudiante dejó de cumplir condición de examen).

#### Árbol de decisión determinístico (orden estricto de precedencia)
Para cada estudiante inscrito:

1. **Paso 0 — Sumativas incompletas**:
   - Si `notas_pendientes_count > 0` → `situacion_acta = INCOMPLETO`, `nota_presentacion = null`, `promedio_final = null`. Se guarda el detalle de actividades faltantes en `detalle_calculo_acta`. El curso **no** puede enviar acta mientras algún alumno esté `INCOMPLETO`.
2. **Paso 1 — Promedio Parcial (`PP`), Rojo Sumativo y Nota de Presentación (`NP`)**:
   - Por componente $c$: $\text{prom}_c = \frac{\sum_{a \in c} \text{nota}_a \cdot \text{pond}_a}{\sum_{a \in c} \text{pond}_a}$.
   - Promedio parcial del curso: $PP = \text{redondearNota}\left(\frac{\sum_c \text{prom}_c \cdot w_c}{\sum_c w_c}\right)$.
   - Rojo sumativo *(regla interna de la carrera)*: `tiene_rojo_sumativo = true` si **cualquier** sumativa individual visible tiene $\text{nota}_a < 4.0$ (aunque $\text{prom}_c \ge 4.0$).
   - Nota de presentación: $NP = \text{tiene\_rojo\_sumativo} \ ? \ \min(PP, 3.9) : PP$.
3. **Paso 2 — Corte por Inasistencia** *(máxima precedencia reprobatoria)*:
   - Si falla al menos un componente con $\text{umbral}_c > 0$ ($\text{asist}_c < \text{umbral}_c$):
     - `situacion_acta = REPROBADO_INASISTENCIA`, `promedio_final = min(PP, 3.9)`.
     - Si `nota_examen !== null`: **`examen_anulado = true`**, `motivo_anulacion_examen = 'REPROBADO_POR_INASISTENCIA'` (no cuenta).
4. **Paso 3 — Corte por Nota Mínima (`REPROBADO_NOTA`, `< 3.2`)**:
   - Si cumple asistencia y $NP < 3.2$ *(equivalente a $PP < 3.2$, pues $3.2 < 3.9$)*:
     - `situacion_acta = REPROBADO_NOTA`, `promedio_final = NP` *(sin derecho a examen)*.
     - Si `nota_examen !== null`: **`examen_anulado = true`**, `motivo_anulacion_examen = 'REPROBADO_POR_NOTA_MINIMA'` (no cuenta).
5. **Paso 4 — Eximición**:
   - Si cumple asistencia, `!tiene_rojo_sumativo` y $NP \ge 4.0$:
     - `situacion_acta = EXIMIDO`, `promedio_final = NP`.
     - Si `nota_examen !== null`: **`examen_anulado = true`**, `motivo_anulacion_examen = 'EXIMIDO_SIN_EXAMEN'` (no cuenta).
6. **Paso 5 — Derecho a Examen (`80% / 20%`, umbral `4.2`)** *(cumple asistencia, $NP \ge 3.2$, y además `tiene_rojo_sumativo` o $NP < 4.0$)*:
   - Si `nota_examen === null`: `situacion_acta = A_EXAMEN`, `promedio_final = null`, `examen_anulado = false`. *(Si el alumno se ausenta y el docente no carga nota manual, al ejecutar `RellenoNotasMinimasService` se le rellena `1.0` y pasa a evaluarse con las reglas siguientes.)*
   - Si `nota_examen !== null`: `examen_anulado = false`, `motivo_anulacion_examen = null` *(si antes estaba `true`, registra `EXAMEN_REHABILITADO`)*:
     - $EX < 4.2$ → `situacion_acta = REPROBADO_EXAMEN`, $PF = \text{redondearNota}(0.8 \cdot NP + 0.2 \cdot EX)$.
     - $EX \ge 4.2$ → `situacion_acta = APROBADO_EXAMEN`, $PF = \text{redondearNota}(0.8 \cdot PP + 0.2 \cdot EX)$.

---

### 6.2. Sistema de Detección de Cambios (`DESACTUALIZADO` vs. `ENVIADO`)

No se usa un flag booleano "sucio" ingenuo (que quedaría pegado en `DESACTUALIZADO` si un docente edita `5.0 → 4.0 → 5.0` o toca una actividad formativa). Se usa un **digest criptográfico determinístico (`SHA-256`)** del estado efectivo del acta:

1. **Construcción del vector canónico (`ActaDigestBuilder`)**:
   - Ordena todos los `InscripcionCurso` con `estado_inscripcion = 'INSCRITO'` ascendentemente por `id_estudiante`.
   - Por cada estudiante proyecta únicamente los valores normalizados que afectan el acta (con decimales fijos a 1/2 dígitos para evitar diferencias de representación `5` vs `5.0`):
     ```json
     {
       "id_estudiante": 1024,
       "ins_id": 987654,
       "pp": "5.2",
       "np": "3.9",
       "nota_examen_efectiva": "4.5",
       "examen_anulado": false,
       "asistencia": "85.00",
       "pf": "5.1",
       "situacion": "APROBADO_EXAMEN",
       "pendientes": 0
     }
     ```
   - Serializa con `JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION` y calcula `hash('sha256', $payload)`.
2. **Evaluación de estado tras cada recálculo**:
   - `curso.acta.hash_preacta_actual` se actualiza con el nuevo SHA-256.
   - Cuando `ActaEnvioService` completa un envío exitoso (`v1, v2...`), fija `curso.acta.hash_ultimo_envio = hash_preacta_actual` y guarda ese mismo hash en `curso.acta_envio.hash_contenido`.
   - Regla exacta de transición (siempre que `estado_acta !== FIRMADO_INTRANET` y `version_actual > 0`):
     - `hash_preacta_actual !== hash_ultimo_envio` ⇒ **`estado_acta = DESACTUALIZADO`** *(registra evento `ACTA_DESACTUALIZADA` solo cuando el estado anterior era `ENVIADO`, evitando ruido en ediciones consecutivas)*.
     - `hash_preacta_actual === hash_ultimo_envio` ⇒ **`estado_acta = ENVIADO`** *(si el docente revierte una edición al valor ya enviado, vuelve automáticamente a estar al día)*.
   - **Doble garantía al emitir**: `ActaEnvioService::enviar()` ejecuta el cálculo de pre-acta de forma síncrona justo antes de construir el snapshot, eliminando cualquier riesgo de enviar datos atrasados si la cola aún tiene un job pendiente.

---

### 6.3. Arquitectura del Sistema de Eventos, Cola y Concurrencia

#### Separación estricta: Auditoría Síncrona vs. Recálculo Asíncrono
- **Síncrono (dentro de la misma transacción del request)**:
  - Escritura en `agenda.historial_nota` (cada edición de nota/décima o relleno de `1.0`).
  - Escritura de hitos críticos en `curso.acta_evento_log` (`RELLENO_NOTAS_MINIMAS`, `ACTA_ENVIADA`, `ACTA_REENVIADA`, `FIRMA_EXTERNA_DETECTADA`, `CURSO_CERRADO`).
  - *Motivo*: aunque el worker de cola esté caído o atrasado, **nunca se pierde trazabilidad legal ni historial de notas**.
- **Asíncrono en cola (`QUEUE_CONNECTION=database`, `ShouldQueueAfterCommit`)**:
  - Todo el recálculo de `CalculoActaCursoService` (`inscripcion_curso`, detección de `examen_anulado`, cálculo de `hash_preacta_actual` y transición `ENVIADO ↔ DESACTUALIZADO`).
  - *Motivo*: `config/queue.php` tiene `'after_commit' => false`; `ShouldQueueAfterCommit` garantiza que el worker solo se dispare después del `COMMIT` real en PostgreSQL, sin bloquear la UI del docente.

#### Mapa Completo de Disparadores → Eventos → Listeners

| Acción / Punto de Entrada | Evento Despachado | ¿Dispara Recálculo? | Notas de Filtrado |
| :--- | :--- | :---: | :--- |
| `DocenteActivityController`: `storeEvaluacion`, `updateIntegrante`, `recalcularNotasIndividuales` | `NotaCursoModificada($idCurso, $idActividad, $idEstudiante, $idActor)` | **Sí** | Solo si `tipo_actividad` es `SUMATIVA` o `EXAMEN` (ignora `FORMATIVA`). |
| `RellenoNotasMinimasService::rellenar` | `NotasMinimasRellenadas($idCurso, $idActor, $ejecutadoPorAdmin)` | **Sí** | Un único evento de lote por curso (no N eventos por alumno). |
| `AsistenciaController`: `store`, `update`, `destroy` | `AsistenciaCursoModificada($idCurso, $idClase, $idActor)` | **Sí** | Recalcula `%` asistencia de todos los inscritos del curso. |
| `DocenteActivityController`: `store`, `update`, `destroy`, `toggleVisibilidad` | `EstructuraEvaluativaModificada($idCurso, $motivo, $idActor)` | **Sí** | Solo cuando cambia una `SUMATIVA` o `EXAMEN` (visibilidad, ponderación, borrado). |
| `Admin\ComponenteController::update` / `Admin\InscripcionCursoController` | `EstructuraEvaluativaModificada($idCurso, $motivo, $idActor)` | **Sí** | Solo si cambia `porcentaje_asistencia_obligatoria`, `genera_acta` o altas/retiros de alumnos. |
| `OracleActaStatusService::sincronizarEstadoExterno` (al detectar cierre externo) | `ActaFirmaExternaDetectada($idCurso, $cbaId)` | **No** | Transiciona atómicamente a `FIRMADO_INTRANET` + `CERRADO` y activa `CursoLockGuard`. |

#### Control de Ráfagas y Concurrencia (*Coalescing* + Lock por Curso)
Cuando un docente evalúa una matriz de 40 estudiantes seguidos, se disparan decenas de eventos `NotaCursoModificada` en segundos:
1. **`ShouldBeUniqueUntilProcessing`** en el job/listener de recálculo con `uniqueId(): string => "preacta-curso-{$this->idCurso}"`:
   - Mientras ya haya un recálculo pendiente en cola para ese curso, Laravel **colapsa** las solicitudes duplicadas en una sola ejecución pendiente.
   - Al empezar a ejecutarse (`UntilProcessing`), se libera la unicidad: si llegan más notas *durante* la corrida, se encola **a lo sumo 1 corrida adicional** al terminar, garantizando convergencia final al 100% sin ejecutar 40 recálculos redundantes.
2. **Aislamiento transaccional en la ejecución**:
   - Dentro de `CalculoActaCursoService::recalcularParaCurso($idCurso)`, se toma `Curso::whereKey($idCurso)->lockForUpdate()` (o lock sobre `curso.acta`) antes de actualizar `inscripcion_curso` y `hash_preacta_actual`, evitando escrituras intercaladas entre el worker y un eventual envío manual simultáneo.
   - Si el curso ya pasó a `CERRADO` / `FIRMADO_INTRANET`, el listener retorna inmediatamente sin mutar datos (idempotencia estricta).
