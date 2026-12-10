# Plan de Implementación — Fase A: Núcleo de Cálculo Reglamentario y Huella Digital (`FEAT-05.2`)

## 1. Ficha Técnica

| Atributo | Valor |
| :--- | :--- |
| **Tarjeta Trello** | [`#224 · FEAT-05.2`](https://trello.com/c/PpTcKJQi) (`5 pts` Fibonacci · P2 · Release R2) |
| **Sub-bloque / Fase** | **Fase A — Núcleo de cálculo y hash (Pilares 1 + 2)** |
| **Rama de trabajo** | `feat/cierre-curso-preactas` |
| **Dependencias previas** | [`#223 · FEAT-05.1`](https://trello.com/c/SuESgPyd) *(ya implementada en la rama actual)* |
| **Ejecutable en paralelo con** | Fase B (`OracleActaStatusService` / Pilar 4A) |
| **Desbloquea a** | Fase C (Pipeline reactivo en cola / Pilar 3) y Fase D (`ActaEnvioService` / Pilar 4B) |
| **Entregables principales** | `App\DTOs\Curso\ResultadoCalculoPreActa`, `App\Services\Curso\ActaDigestBuilder`, `App\Services\Curso\CalculoActaCursoService`, ajustes menores de casts en `InscripcionCurso` y `Acta`, suite de pruebas Pest 4 |
| **Documentos fuente** | `docs/Business_Logic/actas/FEAT-05-2.md`, `docs/Business_Logic/actas/contexto-llm/implementation_plan_cierre_curso_preactas.md`, `docs/Business_Logic/actas/actas.md` |

---

## 2. Objetivo, Alcance y Límites Explícitos

### 2.1. Objetivo
Construir y verificar de forma aislada el motor determinístico de cálculo de pre-actas de curso (`CalculoActaCursoService`) junto con su generador de huella digital criptográfica `SHA-256` (`ActaDigestBuilder`) y el DTO de resultado (`ResultadoCalculoPreActa`), respetando estrictamente el reglamento académico vigente de la carrera y el Contrato Compartido con las Fases C y D.

### 2.2. Qué ENTRA en Fase A
1. **DTO de contrato compartido (`App\DTOs\Curso\ResultadoCalculoPreActa`)**: estructura inmutable retornada por `CalculoActaCursoService::recalcularParaCurso()`, consumida directamente por el listener en cola de Fase C y por `ActaEnvioService` en Fase D.
2. **Pilar 2 — `App\Services\Curso\ActaDigestBuilder`**: construcción del vector canónico normalizado de inscritos (`estado_inscripcion = 'INSCRITO'`) ordenado por `id_estudiante ASC` y cálculo del `SHA-256` determinístico.
3. **Pilar 1 — `App\Services\Curso\CalculoActaCursoService`**:
   - Constantes reglamentarias centralizadas y redondeo doble paso Art. 25.
   - Recolección en lote (sin N+1) de componentes, pesos desde `SeccionIXContenido`, actividades `SUMATIVA` (`visible = true`), actividad `EXAMEN`, notas individuales/grupales y asistencia por componente.
   - Árbol determinístico de decisión: `INCOMPLETO` → `PP` / Regla del Rojo / `NP` → `REPROBADO_INASISTENCIA` → `REPROBADO_NOTA` (`< 3.2`) → `EXIMIDO` → `A_EXAMEN` / `REPROBADO_EXAMEN` / `APROBADO_EXAMEN`.
   - Invalidación y rehabilitación no destructiva del examen (`examen_anulado`, `motivo_anulacion_examen`, eventos `EXAMEN_ANULADO` y `EXAMEN_REHABILITADO` vía `$curso->registrarEventoActa(...)`).
   - Persistencia transaccional bajo `lockForUpdate()` sobre `curso.curso` y `curso.acta`, sincronización de `curso.curso.estado_acta` con `curso.acta.estado_acta`, transición `NO_ENVIADO -> PREACTA_CALCULADA` y `ENVIADO <-> DESACTUALIZADO` (registrando `ACTA_DESACTUALIZADA` únicamente en la transición `ENVIADO -> DESACTUALIZADO`).
   - Retorno temprano idempotente si el curso está cerrado (`omitidoPorCursoCerrado: true`).
4. **Ajustes menores en modelos** (`InscripcionCurso::casts()` y `Acta::casts()`): sin tocar clases `Base*` auto-generadas ni crear migraciones nuevas.
5. **Suite de pruebas Pest 4**: pruebas unitarias puras (matemática reglamentaria, redondeo Art. 25, precedencia y `ActaDigestBuilder`) y pruebas de integración ligera contra PostgreSQL de testing (`DatabaseTransactions`) para persistencia, locks, eventos de bitácora y transiciones de estado.

### 2.3. Qué NO ENTRA en Fase A (Fronteras Estrictas)
- **Sin eventos ni colas de Fase C**: no se crean `NotaCursoModificada`, `NotasMinimasRellenadas`, `AsistenciaCursoModificada`, `EstructuraEvaluativaModificada`, `PreActaRecalculada` ni `RecalcularPreActaCursoListener`.
  - **Contrato explícito con Fase C**: `CalculoActaCursoService::recalcularParaCurso()` **NO** despacha `PreActaRecalculada`; simplemente retorna `ResultadoCalculoPreActa`. Será el listener de Fase C (`RecalcularPreActaCursoListener`) quien invoque `recalcularParaCurso()` y, usando el `ResultadoCalculoPreActa` retornado, despache `PreActaRecalculada` cuando corresponda (`!$resultado->omitidoPorCursoCerrado`).
- **Sin cableado en controladores**: no se modifican `DocenteActivityController`, `AsistenciaController`, `Admin\ComponenteController`, `Admin\InscripcionCursoController`, `ProgramaController` ni `Curso::rellenarNotasFaltantesConMinima()`.
- **Sin integración Oracle ni envío de actas (Fases B y D)**: no se crean `ActaExternaStatusChecker`, `OracleActaStatusService`, `ActaFirmaExternaDetectada`, `ActaExternaWriter` ni `ActaEnvioService`.
- **Sin migraciones ni cambios de esquema**: la base de datos creada en `FEAT-05.1` (`26_add_examen_to_actividad.php` y `27_add_actas_auditoria_y_preactas.php`) ya contiene todas las columnas y tablas requeridas.
- **Sin interfaz de usuario (UI / Svelte / rutas HTTP)**.

---

## 3. Auditoría de Base Existente (`FEAT-05.1`) y Hallazgos Reales del Código

La inspección directa del repositorio y del esquema PostgreSQL reveló detalles críticos que condicionan la implementación de Fase A:

### 3.1. Esquema de Base de Datos Verificado

| Tabla | Columnas relevantes verificadas | Hallazgo técnico clave |
| :--- | :--- | :--- |
| `curso.curso` | `id_curso`, `estado_interno varchar`, `estado_acta varchar`, `fecha_cierre timestamp`, `cerrado_por integer`, `es_plantilla boolean`, `id_docente_titular` | `Curso::booted()` bloquea `updating` solo si el valor **original** era `CERRADO` o `FIRMADO_INTRANET`. `estado_acta` se mantiene sincronizado con `curso.acta.estado_acta`. |
| `curso.inscripcion_curso` | **Preexistentes**: `id_inscripcion_curso`, `cod_inscripcion_uta varchar`, `estado_inscripcion varchar` (default `'INSCRITO'`), **`promedio_parcial numeric`**, `id_curso`, `id_estudiante`.<br>**Migración 27**: `nota_presentacion numeric(2,1)`, `nota_examen numeric(2,1)`, `examen_anulado boolean DEFAULT FALSE`, `motivo_anulacion_examen varchar(120)`, `porcentaje_asistencia numeric(5,2)`, `promedio_final numeric(2,1)`, `situacion_acta varchar(40)`, `tiene_rojo_sumativo boolean DEFAULT FALSE`, `notas_pendientes_count smallint DEFAULT 0`, `detalle_calculo_acta jsonb`, `fecha_calculo_preacta timestamp`. | 1. **`promedio_parcial` ya existía en la tabla** y lo consulta `JefeCarreraController` (líneas 353 y 853). Por ello, `PP` se persiste en `promedio_parcial` y `NP` (tras Regla del Rojo) en `nota_presentacion`.<br>2. **No existe columna física `ins_id`**: la columna en `inscripcion_curso` es `cod_inscripcion_uta`, y el valor oficial `ins_id` se resuelve en `InscripcionCurso::getInsIdAttribute()` priorizando `curso.inscripcion_componente.cod_inscripcion_curso_uta` con fallback a `inscripcion_curso.cod_inscripcion_uta`. |
| `curso.inscripcion_componente` | `id_inscripcion_componente`, `cod_inscripcion_curso_uta numeric(8,0)`, `nota_componente numeric(2,1)`, `id_estudiante`, `id_componente` | Puente obligatorio para asistencia (`curso.asistencia.id_inscripcion_componente`) y fuente primaria de `ins_id`. El trigger `fn_inscribir_componente_curso_automaticamente` (migración 19) solo auto-inscribe en todos los componentes cuando `cod_inscripcion_uta IS NULL`; en altas Intranet el alumno puede estar inscrito en un subconjunto de componentes. |
| `curso.componente` | `id_componente`, `genera_acta boolean`, `porcentaje_aprobacion numeric(5,2)`, `aprobacion_obligatoria boolean`, **`porcentaje_asistencia_obligatoria numeric(5,2) NOT NULL`**, `id_tipo_componente`, `id_curso`, `intranet_cur_codigo numeric(12,0)` | En PostgreSQL `porcentaje_asistencia_obligatoria` es `NOT NULL` (OBS-45, única fuente de verdad para asistencia mínima; `0.00` es un valor válido que significa sin exigencia). El fallback Cátedra `0%` / Práctico `70%` aplica cuando el atributo es `null` (p. ej. objetos en memoria o futuros datos opcionales). |
| `curso.tipo_componente` | `id_tipo_componente`, `tipo` | Valores reales en seeds/tests: `'Cátedra'`, `'Taller'`, `'Laboratorio'` (con tildes y capitalización mixta). `TipoComponente::ordenarCTL()` ordena `C > T > L` y desempata por `id_componente`. |
| `curso.clase` | `id_clase`, `dia date`, `hora_inicio time`, `hora_fin time`, `id_componente`, `asunto`, `descripcion` | Unicidad `(id_componente, dia, hora_inicio, hora_fin)`. Eliminación en cascada hacia `curso.asistencia`. |
| `curso.asistencia` | `id_asistencia`, **`esta_presente boolean`**, `id_inscripcion_componente`, `id_clase` | **No existe enum `PRESENTE/JUSTIFICADO/AUSENTE`**: es estrictamente booleano `esta_presente`. Unicidad `(id_clase, id_inscripcion_componente)`. |
| `curso.acta` | `id_acta`, `id_curso` (`UNIQUE`), **`id_componente integer NOT NULL`** (`ON DELETE RESTRICT`), `cba_id_oracle bigint`, `cur_codigo_oracle bigint`, `estado_acta varchar(30) DEFAULT 'NO_ENVIADO'`, `version_actual integer DEFAULT 0`, `hash_preacta_actual varchar(64)`, `hash_ultimo_envio varchar(64)`, `fecha_primer_envio`, `fecha_ultimo_envio`, `fecha_ultima_preacta`, `fecha_firma_externa`, `fecha_envio_registraduria`, `fecha_ultima_verificacion_externa`, `cabecera_oracle_cache jsonb` | Como `id_componente` es `NOT NULL`, crear un registro en `curso.acta` exige resolver primero el componente oficial (`genera_acta = true`, con fallback CTL). |
| `curso.acta_evento_log` | `id_acta_evento_log`, `id_curso`, `id_acta`, `tipo_evento varchar(50)`, `estado_anterior varchar(40)`, `estado_nuevo varchar(40)`, `id_usuario_actor`, `titulares_firmantes_ids jsonb`, `ejecutado_por_admin boolean`, `mensaje text`, `payload jsonb`, `fecha_evento timestamp` | Poblada mediante `$curso->registrarEventoActa(...)`, que resuelve automáticamente `titulares_firmantes_ids` y `ejecutado_por_admin`. |
| `curso.programa` | `id_programa`, `version_programa`, `estado`, `data_syllabus jsonb`, `id_curso`, `es_actual boolean` | Estados válidos: `'BORRADOR'`, `'BASICO_COMPLETO'`, `'COMPLETO'`, `'APROBADO'`, `'PUBLICADO'`. `$programa->getSecciones()->seccionIX()` devuelve `?SeccionIXContenido`. |
| `agenda.actividad` | `id_actividad`, `nombre`, `visible boolean`, `ponderacion numeric(3,0)`, `tipo_actividad` (`SUMATIVA` \| `FORMATIVA` \| `EXAMEN`), `es_grupal boolean`, `id_componente`, `id_unidad` (nullable solo para `EXAMEN`) | Índice único parcial `uq_actividad_examen_por_componente` garantiza a lo sumo 1 `EXAMEN` por componente. `Actividad::esExamen()` y `esEvaluacionNumerica()` ya existen. |
| `agenda.actividad_asignada_grupo` | `id_actividad_asignada_grupo`, `nota numeric(2,1)`, `id_actividad` | Guarda la nota grupal/base. |
| `agenda.integrante_grupo` | `id_asignado_actividad`, `nota_individual numeric(2,1)`, `diferencia_decimas numeric(2,1)`, `id_actividad_asignada_grupo`, `id_estudiante`, `nota_cierre_automatica boolean` | `DocenteActivityController::calcularNotaIndividual()` persiste `nota_individual = round(max(1.0, min(7.0, $notaGrupal + $decimas)), 1)` al evaluar o ajustar décimas. |

### 3.2. Hallazgos Críticos en Modelos y Servicios Existentes

1. **Efecto secundario N+1 en `InscripcionCurso::booted()` y `BloqueablePorCursoCerrado`**:
   - `app/Models/Curso/InscripcionCurso.php` (líneas 80-92) registra un listener `static::saved` que invoca `GrupoIndividualService::asegurarGruposParaEstudiante($id_curso, $id_estudiante)` en **cada** `save()` cuando `estado_inscripcion === 'INSCRITO'`.
   - Además, `InscripcionCurso` usa el trait `BloqueablePorCursoCerrado`, que en cada `saving` ejecuta `Curso::asegurarAbiertoPorId($idCurso)` (1 `SELECT` extra por fila).
   - **Impacto**: Llamar `$inscripcion->save()` dentro del loop de recálculo de 40 alumnos dispararía 40 consultas de candado + 40 barridos de creación de grupos individuales. Debe usarse `$inscripcion->saveQuietly()` dentro de la transacción ya protegida por `lockForUpdate()` y `!$curso->estaCerrado()`.
2. **N+1 oculto en `InscripcionCurso::getInsIdAttribute()`**:
   - `InscripcionCurso.php` (líneas 42-70) ejecuta una query SQL a `curso.inscripcion_componente` por cada acceso a `$inscripcion->ins_id` si las relaciones no están precargadas.
   - **Solución**: `CalculoActaCursoService` precarga en 1 sola query `curso.inscripcion_componente` para todos los componentes del curso y construye un mapa `$insIdsPorEstudiante[id_estudiante] => ?int` que entrega explícitamente a `ActaDigestBuilder`.
3. **Casts JSONB ya activos vía fusión Laravel 12 (`$casts` + `casts()`)**:
   - `BaseActa::$casts` tiene `'cabecera_oracle_cache' => 'array'`; `BaseInscripcionCurso::$casts` tiene `'examen_anulado' => 'boolean'`, `'tiene_rojo_sumativo' => 'boolean'`, `'detalle_calculo_acta' => 'array'`; `BaseActaEventoLog::$casts` tiene `'titulares_firmantes_ids' => 'array'`, `'ejecutado_por_admin' => 'boolean'`, `'payload' => 'array'`.
   - En Laravel 12, definir `protected function casts(): array` en la subclase **fusiona** (`array_merge`) con `protected $casts` de la clase base sin sobrescribirla. Por lo tanto, todos los casts JSONB ya funcionan correctamente.
   - **Únicos ajustes menores recomendados**:
     - En `app/Models/Curso/InscripcionCurso.php`: agregar `'promedio_parcial' => 'float'` dentro de `casts()`.
     - En `app/Models/Curso/Acta.php`: agregar `'cur_codigo_oracle' => 'integer'` dentro de `casts()`.
4. **Cruce de nombres en `SeccionIXContenido`**:
   - `App\Syllabus\Secciones\ComponenteEvaluacion` tiene `public readonly string $componente` (texto libre/selector, ej. `'CATEDRA'`, `'Cátedra'`, `'Taller'`, `'Laboratorio'`) y `public readonly float $porcentaje`.
   - `RendimientoCursoEstudiante` y `StudentSyllabusPresenter` solo usan `mb_strtoupper(trim(...))`, lo cual falla cuando hay diferencia de tildes (`'Cátedra'` vs `'CATEDRA'`). `CalculoActaCursoService` debe normalizar explícitamente tildes, mayúsculas y espacios.
5. **Enums disponibles**:
   - `App\Enums\Curso\EstadoActa`: `NO_ENVIADO`, `PREACTA_CALCULADA`, `ENVIADO`, `DESACTUALIZADO`, `FIRMADO_INTRANET`, más `fromRaw(?string)`.
   - `App\Enums\Curso\EstadoCurso`: `ABIERTO`, `CERRADO`, más `fromRaw(?string)`.
   - `App\Enums\Curso\SituacionActa`: `INCOMPLETO`, `EXIMIDO`, `A_EXAMEN`, `APROBADO_EXAMEN`, `REPROBADO_EXAMEN`, `REPROBADO_NOTA`, `REPROBADO_INASISTENCIA`.
   - `App\Enums\DB\TipoActividad`: `SUMATIVA`, `FORMATIVA`, `EXAMEN` (auto-generado; no editar).

---

## 4. Diseño Técnico Detallado por Archivo

### 4.1. `app/DTOs/Curso/ResultadoCalculoPreActa.php`

Contrato compartido inmutable entre Fase A, Fase C y Fase D. Sigue la convención de `app/DTOs/External/ResultadoInscripcionAutomatica.php` (clase `readonly`, propiedades promocionadas, `toArray()` auxiliar para logging/payloads).

```php
<?php

namespace App\DTOs\Curso;

use App\Enums\Curso\EstadoActa;
use App\Models\Curso\Acta;

final readonly class ResultadoCalculoPreActa
{
    /**
     * @param array<int, string> $advertencias
     */
    public function __construct(
        public ?Acta $acta,
        public ?string $hashActual,
        public ?EstadoActa $estadoAnterior,
        public EstadoActa $estadoNuevo,
        public int $totalInscritos,
        public int $incompletosCount,
        public int $aExamenSinNotaCount,
        public int $examenesAnulados,
        public int $examenesRehabilitados,
        public bool $omitidoPorCursoCerrado,
        public bool $cambioEstadoActa,
        public array $advertencias = [],
    ) {}

    public function toArray(): array
    {
        return [
            'id_acta'                   => $this->acta?->id_acta,
            'hash_actual'               => $this->hashActual,
            'estado_anterior'           => $this->estadoAnterior?->value,
            'estado_nuevo'              => $this->estadoNuevo->value,
            'total_inscritos'           => $this->totalInscritos,
            'incompletos_count'         => $this->incompletosCount,
            'a_examen_sin_nota_count'   => $this->aExamenSinNotaCount,
            'examenes_anulados'         => $this->examenesAnulados,
            'examenes_rehabilitados'    => $this->examenesRehabilitados,
            'omitido_por_curso_cerrado' => $this->omitidoPorCursoCerrado,
            'cambio_estado_acta'        => $this->cambioEstadoActa,
            'advertencias'              => $this->advertencias,
        ];
    }
}
```

> **Verificación de compatibilidad PHP 8.2+**: declarar `final readonly class` convierte automáticamente todas las propiedades promocionadas en `public readonly`, cumpliendo exactamente las 12 propiedades y tipos exigidos por el Contrato Compartido.

---

### 4.2. `app/Services/Curso/ActaDigestBuilder.php`

Servicio completamente puro (sin acceso a base de datos ni estado interno) responsable de generar una huella criptográfica `SHA-256` determinística del estado efectivo de la pre-acta.

#### Firma y métodos

```php
<?php

namespace App\Services\Curso;

use App\Enums\Curso\SituacionActa;
use App\Models\Curso\InscripcionCurso;

class ActaDigestBuilder
{
    /**
     * Construye el vector canónico normalizado y ordenado por `id_estudiante` ASC,
     * filtrando únicamente registros con `estado_inscripcion = 'INSCRITO'` (cuando se informa).
     *
     * Acepta colecciones/arrays de:
     *  - instancias de `InscripcionCurso`, o
     *  - arrays asociativos normalizados producidos por `CalculoActaCursoService`.
     *
     * @param iterable<int, InscripcionCurso|array<string, mixed>> $registros
     * @param array<int, ?int> $insIdsPorEstudiante Mapa pre-cargado [id_estudiante => ?int] para evitar N+1.
     * @return list<array{
     *   id_estudiante: int,
     *   ins_id: ?int,
     *   pp: ?string,
     *   np: ?string,
     *   nota_examen_efectiva: ?string,
     *   examen_anulado: bool,
     *   asistencia: ?string,
     *   pf: ?string,
     *   situacion: ?string,
     *   pendientes: int
     * }>
     */
    public function construirVectorCanonico(iterable $registros, array $insIdsPorEstudiante = []): array;

    /**
     * Serializa el vector canónico con JSON determinístico y retorna su SHA-256 hexadecimal (64 chars).
     *
     * @param iterable<int, InscripcionCurso|array<string, mixed>> $registros
     * @param array<int, ?int> $insIdsPorEstudiante
     */
    public function calcularHash(iterable $registros, array $insIdsPorEstudiante = []): string;
}
```

#### Reglas de normalización del vector canónico

1. **Filtrado de inscritos**:
   - Si el registro es `InscripcionCurso`: incluir solo si `mb_strtoupper(trim((string) $r->estado_inscripcion)) === 'INSCRITO'`.
   - Si el registro es `array`: si trae clave `'estado_inscripcion'`, incluir solo si `mb_strtoupper(trim((string) $r['estado_inscripcion'])) === 'INSCRITO'`; si se omite la clave, se asume ya filtrado por el llamador.
2. **Proyección estricta de los 10 campos en orden fijo de llaves**:
   - `'id_estudiante'` → `(int)`
   - `'ins_id'` → `?int`: si viene en `$insIdsPorEstudiante[$idEstudiante]` (usando `array_key_exists`) tomar ese valor; si no, leer `$r['ins_id']` (en array) o resolver desde `cod_inscripcion_uta` / `$r->ins_id` (normalizando valores vacíos o `<= 0` a `null`).
   - `'pp'` → `?string`: `formatearDecimal($pp, 1)` (`number_format(round((float) $v, 1, PHP_ROUND_HALF_UP), 1, '.', '')`), o `null` si es `null`.
   - `'np'` → `?string`: `formatearDecimal($np, 1)`, o `null`.
   - `'nota_examen_efectiva'` → `?string`: si `$examenAnulado === true` o `$notaExamen === null` ⇒ `null`; en caso contrario `formatearDecimal($notaExamen, 1)`.
   - `'examen_anulado'` → `(bool)`
   - `'asistencia'` → `?string`: `formatearDecimal($asistencia, 2)` (`number_format(round((float) $v, 2, PHP_ROUND_HALF_UP), 2, '.', '')`), o `null`.
   - `'pf'` → `?string`: `formatearDecimal($pf, 1)`, o `null`.
   - `'situacion'` → `?string`: `$sit instanceof SituacionActa ? $sit->value : ($sit !== null ? (string) $sit : null)`.
   - `'pendientes'` → `(int)` (`notas_pendientes_count`).
3. **Ordenamiento determinístico**:
   - `usort($vector, fn (array $a, array $b): int => $a['id_estudiante'] <=> $b['id_estudiante']);`
4. **Serialización y digest**:
   ```php
   $json = json_encode(
       $vector,
       JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR
   );

   return hash('sha256', $json);
   ```

#### Propiedades garantizadas por `ActaDigestBuilder`
- **Invariante al orden de entrada**: dos arreglos con los mismos alumnos en distinto orden producen exactamente el mismo SHA-256.
- **Invariante a representación numérica**: `5`, `5.0`, `"5.00"` producen `"5.0"`; `85`, `85.0`, `"85"` producen `"85.00"`.
- **Invariante a cambios no efectivos**: editar una actividad `FORMATIVA`, cambiar timestamps (`fecha_calculo_preacta`) o modificar `detalle_calculo_acta` sin alterar los 10 campos efectivos produce el mismo SHA-256.
- **Reversibilidad exacta**: editar una nota `5.0 -> 4.0 -> 5.0` regenera el SHA-256 original, restaurando automáticamente `estado_acta = ENVIADO`.
- **Sensible a retiros/altas**: si un estudiante cambia de `INSCRITO` a `RETIRADO` o ingresa un nuevo `INSCRITO`, el vector cambia y el SHA-256 cambia.
- **Curso con 0 inscritos**: serializa `"[]"` y retorna `hash('sha256', '[]')` sin error.

---

### 4.3. `app/Services/Curso/CalculoActaCursoService.php`

#### Constantes reglamentarias y constructor

```php
<?php

namespace App\Services\Curso;

use App\DTOs\Curso\ResultadoCalculoPreActa;
use App\Enums\Curso\EstadoActa;
use App\Enums\Curso\SituacionActa;
use App\Enums\DB\TipoActividad;
use App\Models\Agenda\Actividad;
use App\Models\Curso\Acta;
use App\Models\Curso\Componente;
use App\Models\Curso\Curso;
use App\Models\Curso\InscripcionCurso;
use App\Models\Curso\Programa;
use App\Models\Curso\TipoComponente;
use App\Models\Usuario\Usuario;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class CalculoActaCursoService
{
    public const PESO_PRESENTACION = 0.80;
    public const PESO_EXAMEN = 0.20;
    public const NOTA_APROBACION = 4.0;
    public const TOPE_NP_CON_ROJO = 3.9;
    public const UMBRAL_DERECHO_EXAMEN = 3.2;
    public const UMBRAL_APROBACION_EXAMEN = 4.2;
    public const ASISTENCIA_DEFAULT_CATEDRA = 0.0;
    public const ASISTENCIA_DEFAULT_PRACTICO = 70.0;

    public const MOTIVO_ANULACION_INASISTENCIA = 'REPROBADO_POR_INASISTENCIA';
    public const MOTIVO_ANULACION_NOTA_MINIMA = 'REPROBADO_POR_NOTA_MINIMA';
    public const MOTIVO_ANULACION_EXIMIDO = 'EXIMIDO_SIN_EXAMEN';

    public function __construct(
        private readonly ActaDigestBuilder $digestBuilder,
    ) {}
```

#### Métodos públicos

1. `public function redondearNota(float $valor): float`
   ```php
   public function redondearNota(float $valor): float
   {
       return round(round($valor, 2, PHP_ROUND_HALF_UP), 1, PHP_ROUND_HALF_UP);
   }
   ```
   Aplica exactamente el redondeo en doble paso del Art. 25 (primero a centésimas con `PHP_ROUND_HALF_UP` y luego a décimas con `PHP_ROUND_HALF_UP`: `4.346 -> 4.35 -> 4.4`, `3.946 -> 3.95 -> 4.0`, `3.944 -> 3.94 -> 3.9`).

2. `public function normalizarTipoComponente(string $nombre): string`
   ```php
   public function normalizarTipoComponente(string $nombre): string
   {
       $limpio = preg_replace('/\s+/u', ' ', trim($nombre)) ?? trim($nombre);
       $mayus = mb_strtoupper($limpio, 'UTF-8');

       return strtr($mayus, [
           'Á' => 'A',
           'É' => 'E',
           'Í' => 'I',
           'Ó' => 'O',
           'Ú' => 'U',
           'Ü' => 'U',
           'Ñ' => 'N',
       ]);
   }
   ```

3. `public function evaluarSituacionEstudiante(array $datosComponente, array $asistenciaPorComponente, ?float $notaExamen, array $advertenciasCurso = []): array`
   - Método puro (sin BD) que implementa el árbol de precedencia completo para un estudiante. Facilita pruebas unitarias puras sin tocar PostgreSQL y garantiza separación entre recolección de datos y lógica reglamentaria.

4. `public function recalcularParaCurso(Curso|int $curso, ?Usuario $actor = null): ResultadoCalculoPreActa`
   - Orquestación transaccional completa detallada a continuación.

---

#### Algoritmo paso a paso de `recalcularParaCurso(Curso|int $curso, ?Usuario $actor = null)`

Todo el método se ejecuta dentro de `DB::transaction(function () use ($curso, $actor): ResultadoCalculoPreActa { ... })`:

##### Paso 1 — Lock exclusivo del curso y verificación de cierre (Idempotencia)
1. Resolver `$idCurso = $curso instanceof Curso ? (int) $curso->id_curso : $curso`.
2. Adquirir lock pesimista sobre la fila del curso:
   ```php
   /** @var Curso $cursoBloqueado */
   $cursoBloqueado = Curso::whereKey($idCurso)->lockForUpdate()->firstOrFail();
   ```
3. Leer `$actaExistente = Acta::where('id_curso', $idCurso)->lockForUpdate()->first()`.
4. Si `$cursoBloqueado->estaCerrado()`:
   - Retornar inmediatamente sin modificar ninguna fila:
     ```php
     $estadoActual = $actaExistente?->estadoActaEnum() ?? $cursoBloqueado->estadoActaEnum();

     return new ResultadoCalculoPreActa(
         acta: $actaExistente,
         hashActual: $actaExistente?->hash_preacta_actual,
         estadoAnterior: $estadoActual,
         estadoNuevo: $estadoActual,
         totalInscritos: 0,
         incompletosCount: 0,
         aExamenSinNotaCount: 0,
         examenesAnulados: 0,
         examenesRehabilitados: 0,
         omitidoPorCursoCerrado: true,
         cambioEstadoActa: false,
         advertencias: ['CURSO_CERRADO_RECALCULO_OMITIDO'],
     );
     ```

##### Paso 2 — Resolución de componentes y creación/obtención de `curso.acta`
1. Cargar componentes del curso con su tipo en orden `C > T > L`:
   ```php
   $componentes = TipoComponente::ordenarCTL(
       Componente::where('id_curso', $idCurso)->with('tipoComponente')->get()
   );
   ```
2. Resolver componente oficial del acta (`$componenteActa`):
   - Primero buscar el primer componente con `$c->genera_acta === true` (respetando orden CTL).
   - Si ninguno tiene `genera_acta = true` y `$componentes->isNotEmpty()`: tomar `$componentes->first()` (fallback CTL idéntico a `ExamenActividadService::resolverComponentePrincipalPorOrdenCTL()`) y agregar advertencia `'COMPONENTE_GENERA_ACTA_NO_MARCADO_FALLBACK_CTL'`.
   - Si `$componentes->isEmpty()`: no es posible crear `curso.acta` (FK `id_componente NOT NULL`). Agregar advertencia `'CURSO_SIN_COMPONENTES'`. Si no existe `$actaExistente`, el cálculo procesará inscritos (quedando `INCOMPLETO` por falta de sumativas) pero `$acta` permanecerá `null` y el estado del curso no cambia.
3. Si `$actaExistente === null` y `$componenteActa !== null`:
   - Crear `curso.acta` con:
     ```php
     $acta = Acta::create([
         'id_curso'          => $idCurso,
         'id_componente'     => $componenteActa->id_componente,
         'cur_codigo_oracle' => $componenteActa->intranet_cur_codigo,
         'estado_acta'       => $cursoBloqueado->estadoActaEnum()->value,
         'version_actual'    => 0,
     ]);
     ```
   - Si `$actaExistente !== null`: usar `$acta = $actaExistente`. (Si `cur_codigo_oracle` es `null` y `$componenteActa?->intranet_cur_codigo !== null`, se puede completar en el guardado final de `$acta`).
4. Capturar `$estadoAnterior = $acta?->estadoActaEnum() ?? $cursoBloqueado->estadoActaEnum()`.

##### Paso 3 — Recolección en lote (sin N+1)
1. **Inscripciones activas**:
   ```php
   $inscripciones = InscripcionCurso::where('id_curso', $idCurso)
       ->where('estado_inscripcion', 'INSCRITO')
       ->orderBy('id_estudiante')
       ->get();
   ```
   `$estudiantesIds = $inscripciones->pluck('id_estudiante')->map(fn ($id) => (int) $id)->all();`
   `$componentesIds = $componentes->pluck('id_componente')->map(fn ($id) => (int) $id)->all();`
2. **Inscripciones por componente + mapa batch de `ins_id`** (1 query):
   - Consultar `curso.inscripcion_componente` donde `id_componente IN $componentesIds` y `id_estudiante IN $estudiantesIds`.
   - Construir:
     - `$componentesPorEstudiante[$idEstudiante]` = mapa de `id_componente => id_inscripcion_componente`.
     - `$insIdsPorEstudiante[$idEstudiante]` = `?int` priorizando:
       1. `cod_inscripcion_curso_uta` del componente `genera_acta = true` (si es numérico `> 0`),
       2. cualquier `cod_inscripcion_curso_uta` no nulo `> 0` de otro componente del curso (en orden CTL),
       3. fallback a `$inscripcion->cod_inscripcion_uta` si es numérico `> 0`,
       4. `null`.
3. **Programa vigente y pesos por componente (`SeccionIXContenido`)** (1 query):
   - Obtener el programa vigente del curso (ver §5.1).
   - Mapear `ComponenteEvaluacion::$componente` normalizado → `$porcentaje`.
4. **Actividades `SUMATIVA` (`visible = true`) y actividad `EXAMEN`** (1 query):
   - Consultar `agenda.actividad` donde `id_componente IN $componentesIds` y `( (tipo_actividad = 'SUMATIVA' AND visible = true) OR tipo_actividad = 'EXAMEN' )`, ordenando por `id_actividad ASC`.
   - Separar:
     - `$sumativasPorComponente[$idComponente]` = colección de sumativas visibles.
     - `$actividadExamen`: priorizar la `EXAMEN` cuyo `id_componente === $componenteActa?->id_componente`; si no, la primera `EXAMEN` del curso.
5. **Notas efectivas en lote** (1 query):
   - Recolectar todos los `$idsActividades = $sumativasIds + ($actividadExamen ? [$actividadExamen->id_actividad] : [])`.
   - Ejecutar 1 consulta sobre `agenda.integrante_grupo as ig` JOIN `agenda.actividad_asignada_grupo as aag` filtrando `aag.id_actividad IN $idsActividades` e `ig.id_estudiante IN $estudiantesIds`, ordenando por `ig.id_asignado_actividad ASC` (de modo que si hubiese una fila duplicada anómala, la más reciente prevalece al indexar por `[$idEstudiante][$idActividad]`).
   - Nota efectiva por fila:
     ```php
     if ($fila->nota_individual !== null) {
         $notaEfectiva = (float) $fila->nota_individual;
     } elseif ($fila->nota_grupal !== null) {
         $notaEfectiva = $fila->diferencia_decimas !== null
             ? round(max(1.0, min(7.0, (float) $fila->nota_grupal + (float) $fila->diferencia_decimas)), 1, PHP_ROUND_HALF_UP)
             : (float) $fila->nota_grupal;
     } else {
         $notaEfectiva = null;
     }
     ```
6. **Clases y asistencia por componente en lote** (2 queries):
   - Query A: `curso.clase` → `SELECT id_componente, COUNT(*) AS total_clases FROM curso.clase WHERE id_componente IN (...) GROUP BY id_componente`.
   - Query B: `curso.asistencia` →
     ```sql
     SELECT ic.id_estudiante, cl.id_componente,
            COUNT(*) FILTER (WHERE a.esta_presente) AS presentes
     FROM curso.asistencia a
     JOIN curso.inscripcion_componente ic ON ic.id_inscripcion_componente = a.id_inscripcion_componente
     JOIN curso.clase cl ON cl.id_clase = a.id_clase
     WHERE cl.id_componente IN (...)
       AND ic.id_estudiante IN (...)
     GROUP BY ic.id_estudiante, cl.id_componente
     ```
     *(El `JOIN curso.clase cl` garantiza integridad y que cada asistencia cuente únicamente para el componente dueño de esa clase).*
7. **Resolución de pesos efectivos $w_c$ de los componentes evaluables**:
   - Componentes evaluables = aquellos en `$componentes` que poseen al menos 1 actividad `SUMATIVA` con `visible = true`.
   - Resolver pesos desde `SeccionIXContenido` con el fallback documentado en §5.1. Si no hay ninguna sumativa visible en todo el curso, registrar advertencia `'SIN_SUMATIVAS_VISIBLES'`.

##### Paso 4 — Árbol de precedencia determinístico por estudiante

Para cada `$inscripcion` en `$inscripciones`:

1. **Evaluación de asistencia por componente** (siempre se calcula, incluso si el alumno queda `INCOMPLETO`, para reflejar su `porcentaje_asistencia` actual):
   - Componentes de asistencia aplicables al estudiante: si el estudiante tiene filas en `curso.inscripcion_componente` para este curso, usar solo esos componentes; si no tiene ninguna fila en `inscripcion_componente`, usar todos los componentes del curso (ver §5.2).
   - Para cada componente aplicable $c$:
     - `$esCatedra = $this->normalizarTipoComponente($c->tipoComponente?->tipo ?? '') === 'CATEDRA'`.
     - `$umbral = $c->porcentaje_asistencia_obligatoria !== null ? (float) $c->porcentaje_asistencia_obligatoria : ($esCatedra ? self::ASISTENCIA_DEFAULT_CATEDRA : self::ASISTENCIA_DEFAULT_PRACTICO)`.
     - `$totalClases = $clasesPorComponente[$c->id_componente] ?? 0`.
     - `$presentes = $asistenciaPresentes[$idEstudiante][$c->id_componente] ?? 0`.
     - `$pct = $totalClases > 0 ? round(($presentes / $totalClases) * 100, 2, PHP_ROUND_HALF_UP) : null`.
     - `$cumple = ($umbral <= 0.0) || ($totalClases === 0) || ($pct >= $umbral)`.
   - `porcentaje_asistencia` consolidado en `inscripcion_curso`:
     - Menor `$pct` entre componentes aplicables con `$umbral > 0.0` y `$totalClases > 0`.
     - Si no hay ninguno con `$umbral > 0.0` y `$totalClases > 0`, menor `$pct` entre componentes con `$totalClases > 0` (valor informativo); si ningún componente tiene clases, `null`.
   - `$repruebaPorInasistencia =` existe al menos un componente aplicable con `!$cumple`.

2. **Evaluación de sumativas visibles y detección de pendientes**:
   - Recorrer cada componente evaluable (respetando componentes donde el estudiante está inscrito si tiene `inscripcion_componente`, o todos los evaluables si no tiene ninguna):
     - Por cada sumativa visible $a$ del componente:
       - Leer `$nota = $notas[$idEstudiante][$a->id_actividad] ?? null`.
       - Si `$nota === null`: incrementar `$notasPendientesCount` y agregar `['id_actividad' => $a->id_actividad, 'nombre' => $a->nombre, 'id_componente' => $c->id_componente]` a `actividades_pendientes`.
       - Si `$nota !== null` y `$nota < self::NOTA_APROBACION`: marcar `$tieneRojoSumativo = true`.
   - Leer `$notaExamen = $actividadExamen ? ($notas[$idEstudiante][$actividadExamen->id_actividad] ?? null) : null`.

3. **Árbol de decisión (precedencia estricta)**:
   - **Paso 0 — Sumativas incompletas o sin sumativas visibles**:
     - Si `$sumativasEvaluablesCount === 0` o `$notasPendientesCount > 0`:
       - `situacion_acta = SituacionActa::INCOMPLETO`
       - `promedio_parcial = null`
       - `nota_presentacion = null`
       - `promedio_final = null`
       - `nota_examen = $notaExamen` (se preserva informativamente en columna)
       - `examen_anulado = false`, `motivo_anulacion_examen = null` *(no se declara anulado ni rehabilitado mientras la situación esté incompleta)*
       - Incrementar `$incompletosCount`.
   - **Paso 1 — Promedio Parcial (`PP`), Regla del Rojo y Nota de Presentación (`NP`)**:
     - Por cada componente evaluable $c$:
       - Si $\sum_{a \in c} \text{pond}_a > 0$: $\text{prom}_c = \frac{\sum_{a \in c} \text{nota}_a \cdot \text{pond}_a}{\sum_{a \in c} \text{pond}_a}$.
       - Si todas las sumativas del componente tienen $\text{pond}_a = 0$: promedio simple $\text{prom}_c = \frac{\sum_{a \in c} \text{nota}_a}{|c|}$ (y advertencia `SUMATIVAS_SIN_PONDERACION_PROMEDIO_SIMPLE`).
       - *Nota importante*: no se redondea $\text{prom}_c$ prematuramente antes de combinar componentes (o solo se aplica `redondearNota` al `PP` final del curso según la fórmula del plan maestro §6.1: $PP = \text{redondearNota}(\frac{\sum_c \text{prom}_c \cdot w_c}{\sum_c w_c})$). En `detalle_calculo_acta` se guarda tanto `promedio_sin_redondeo` como `promedio_redondeado` por componente para transparencia total.
     - $PP = \text{redondearNota}\left(\frac{\sum_c \text{prom}_c \cdot w_c}{\sum_c w_c}\right)$.
     - $NP = \text{tiene\_rojo\_sumativo} \ ? \ \min(PP, \text{TOPE\_NP\_CON\_ROJO}) : PP$.
   - **Paso 2 — Corte por Inasistencia (máxima precedencia reprobatoria)**:
     - Si `$repruebaPorInasistencia`:
       - `situacion_acta = SituacionActa::REPROBADO_INASISTENCIA`
       - `promedio_final = min($pp, self::TOPE_NP_CON_ROJO)`
       - Si `$notaExamen !== null`: `examen_anulado = true`, `motivo_anulacion_examen = self::MOTIVO_ANULACION_INASISTENCIA`.
       - Si `$notaExamen === null`: `examen_anulado = false`, `motivo_anulacion_examen = null`.
   - **Paso 3 — Corte por Nota Mínima (`NP < 3.2`, sin derecho a examen)**:
     - Else if `$np < self::UMBRAL_DERECHO_EXAMEN`:
       - `situacion_acta = SituacionActa::REPROBADO_NOTA`
       - `promedio_final = $np`
       - Si `$notaExamen !== null`: `examen_anulado = true`, `motivo_anulacion_examen = self::MOTIVO_ANULACION_NOTA_MINIMA`.
       - Si `$notaExamen === null`: `examen_anulado = false`, `motivo_anulacion_examen = null`.
   - **Paso 4 — Eximición (`!tiene_rojo_sumativo && NP >= 4.0`)**:
     - Else if `!$tieneRojoSumativo && $np >= self::NOTA_APROBACION`:
       - `situacion_acta = SituacionActa::EXIMIDO`
       - `promedio_final = $np`
       - Si `$notaExamen !== null`: `examen_anulado = true`, `motivo_anulacion_examen = self::MOTIVO_ANULACION_EXIMIDO`.
       - Si `$notaExamen === null`: `examen_anulado = false`, `motivo_anulacion_examen = null`.
   - **Paso 5 — Derecho a Examen (`NP >= 3.2` y (`tiene_rojo_sumativo || NP < 4.0`))**:
     - `examen_anulado = false`, `motivo_anulacion_examen = null`.
     - Si `$notaExamen === null`:
       - `situacion_acta = SituacionActa::A_EXAMEN`
       - `promedio_final = null`
       - Incrementar `$aExamenSinNotaCount`.
     - Si `$notaExamen !== null`:
       - Si `$notaExamen < self::UMBRAL_APROBACION_EXAMEN`:
         - `situacion_acta = SituacionActa::REPROBADO_EXAMEN`
         - `promedio_final = $this->redondearNota(self::PESO_PRESENTACION * $np + self::PESO_EXAMEN * $notaExamen)`
       - Si `$notaExamen >= self::UMBRAL_APROBACION_EXAMEN`:
         - `situacion_acta = SituacionActa::APROBADO_EXAMEN`
         - `promedio_final = $this->redondearNota(self::PESO_PRESENTACION * $pp + self::PESO_EXAMEN * $notaExamen)`

##### Paso 5 — Detección de transición de anulación/rehabilitación del examen y persistencia de `InscripcionCurso`
1. Antes de sobreescribir el modelo `$inscripcion`, capturar `$examenAnuladoAnterior = (bool) $inscripcion->examen_anulado`.
2. Detectar transiciones no destructivas:
   - **Anulación**: si `!$examenAnuladoAnterior && $examenAnuladoNuevo && $notaExamen !== null`:
     - Incrementar `$examenesAnulados`.
     - Registrar evento:
       ```php
       $cursoBloqueado->registrarEventoActa(
           tipoEvento: 'EXAMEN_ANULADO',
           actor: $actor,
           mensaje: "Examen anulado para estudiante #{$inscripcion->id_estudiante} ({$motivoAnulacion}).",
           payload: [
               'id_estudiante'   => (int) $inscripcion->id_estudiante,
               'nota_examen'     => $notaExamen,
               'motivo'          => $motivoAnulacion,
               'situacion_acta'  => $situacion->value,
           ],
           idActa: $acta?->id_acta,
       );
       ```
   - **Rehabilitación**: si `$examenAnuladoAnterior && !$examenAnuladoNuevo && $notaExamen !== null && in_array($situacion, [SituacionActa::APROBADO_EXAMEN, SituacionActa::REPROBADO_EXAMEN], true)`:
     - Incrementar `$examenesRehabilitados`.
     - Registrar evento:
       ```php
       $cursoBloqueado->registrarEventoActa(
           tipoEvento: 'EXAMEN_REHABILITADO',
           actor: $actor,
           mensaje: "Examen rehabilitado para estudiante #{$inscripcion->id_estudiante}.",
           payload: [
               'id_estudiante'  => (int) $inscripcion->id_estudiante,
               'nota_examen'    => $notaExamen,
               'situacion_acta' => $situacion->value,
               'promedio_final' => $promedioFinal,
           ],
           idActa: $acta?->id_acta,
       );
       ```
3. Persistir en `curso.inscripcion_curso` usando `fill(...)` + `saveQuietly()` (ver §5.5):
   - `promedio_parcial` → `$pp`
   - `nota_presentacion` → `$np`
   - `nota_examen` → `$notaExamen`
   - `examen_anulado` → `$examenAnuladoNuevo`
   - `motivo_anulacion_examen` → `$motivoAnulacion`
   - `porcentaje_asistencia` → `$porcentajeAsistencia`
   - `promedio_final` → `$promedioFinal`
   - `situacion_acta` → `$situacion->value`
   - `tiene_rojo_sumativo` → `$tieneRojoSumativo`
   - `notas_pendientes_count` → `$notasPendientesCount`
   - `detalle_calculo_acta` → `$detalleJson`
   - `fecha_calculo_preacta` → `$ahora`
4. Agregar la fila normalizada al arreglo `$filasDigest` para `ActaDigestBuilder`.

##### Paso 6 — Cálculo de SHA-256, transición de `estado_acta` y sincronización `curso.acta` ↔ `curso.curso`
1. Calcular `$hashActual = $this->digestBuilder->calcularHash($filasDigest, $insIdsPorEstudiante)`.
2. Si `$acta === null` (curso degenerado sin componentes): retornar `ResultadoCalculoPreActa` con `acta: null`, `hashActual: $hashActual`, `estadoNuevo: $estadoAnterior`, `cambioEstadoActa: false`.
3. Evaluar `$estadoNuevo`:
   ```php
   if ((int) $acta->version_actual === 0) {
       $estadoNuevo = EstadoActa::PREACTA_CALCULADA;
   } elseif ($hashActual !== $acta->hash_ultimo_envio) {
       $estadoNuevo = EstadoActa::DESACTUALIZADO;
   } else {
       $estadoNuevo = EstadoActa::ENVIADO;
   }
   ```
4. Determinar `$cambioEstadoActa = $estadoAnterior !== $estadoNuevo`.
5. Actualizar `$acta`:
   ```php
   $acta->fill([
       'hash_preacta_actual'  => $hashActual,
       'fecha_ultima_preacta' => $ahora,
       'estado_acta'          => $estadoNuevo->value,
       'cur_codigo_oracle'    => $acta->cur_codigo_oracle ?? $componenteActa?->intranet_cur_codigo,
   ]);
   $acta->save();
   ```
6. Sincronizar `curso.curso.estado_acta` si difiere del valor en `curso.curso`:
   ```php
   if ($cursoBloqueado->estadoActaEnum() !== $estadoNuevo) {
       Curso::whereKey($cursoBloqueado->id_curso)->update([
           'estado_acta'      => $estadoNuevo->value,
           Curso::UPDATED_AT  => $ahora,
       ]);
       $cursoBloqueado->forceFill(['estado_acta' => $estadoNuevo->value])
           ->syncOriginalAttributes(['estado_acta']);
   }
   ```
7. Registrar evento `ACTA_DESACTUALIZADA` **únicamente** cuando `$estadoAnterior === EstadoActa::ENVIADO && $estadoNuevo === EstadoActa::DESACTUALIZADO`:
   ```php
   if ($estadoAnterior === EstadoActa::ENVIADO && $estadoNuevo === EstadoActa::DESACTUALIZADO) {
       $cursoBloqueado->registrarEventoActa(
           tipoEvento: 'ACTA_DESACTUALIZADA',
           actor: $actor,
           estadoAnterior: $estadoAnterior->value,
           estadoNuevo: $estadoNuevo->value,
           mensaje: 'La pre-acta difiere del último envío registrado en Intranet/Oracle.',
           payload: [
               'hash_ultimo_envio'   => $acta->hash_ultimo_envio,
               'hash_preacta_actual' => $hashActual,
               'version_actual'      => (int) $acta->version_actual,
           ],
           idActa: $acta->id_acta,
       );
   }
   ```
8. Retornar `new ResultadoCalculoPreActa(...)`.

---

#### 4.4. Estructura JSON de `curso.inscripcion_curso.detalle_calculo_acta`

Estructura estable y auto-documentada (útil para auditoría, UI futura y snapshot de Fase D):

```json
{
  "version_esquema": 1,
  "origen_pesos": "SECCION_IX",
  "pp": 5.2,
  "np": 3.9,
  "pf": 5.1,
  "tiene_rojo_sumativo": true,
  "rojos_actividad_ids": [42],
  "notas_pendientes_count": 0,
  "actividades_pendientes": [],
  "componentes": [
    {
      "id_componente": 10,
      "tipo": "Cátedra",
      "peso_aplicado": 70.0,
      "peso_normalizado": 0.7,
      "promedio_sin_redondeo": 5.1428,
      "promedio_redondeado": 5.1,
      "actividades": [
        {
          "id_actividad": 41,
          "nombre": "Certamen 1",
          "ponderacion": 50.0,
          "nota": 6.5,
          "es_rojo": false
        },
        {
          "id_actividad": 42,
          "nombre": "Certamen 2",
          "ponderacion": 50.0,
          "nota": 3.8,
          "es_rojo": true
        }
      ]
    }
  ],
  "asistencia": [
    {
      "id_componente": 10,
      "tipo": "Cátedra",
      "presentes": 8,
      "total_clases": 10,
      "porcentaje": 80.0,
      "umbral_exigido": 0.0,
      "umbral_origen": "COMPONENTE",
      "cumple": true
    },
    {
      "id_componente": 11,
      "tipo": "Taller",
      "presentes": 9,
      "total_clases": 10,
      "porcentaje": 90.0,
      "umbral_exigido": 70.0,
      "umbral_origen": "COMPONENTE",
      "cumple": true
    }
  ],
  "examen": {
    "id_actividad": 55,
    "nota": 4.5,
    "anulado": false,
    "motivo_anulacion": null,
    "formula_aplicada": "0.8*PP+0.2*EX"
  },
  "advertencias": []
}
```

Valores posibles de `origen_pesos`:
- `'SECCION_IX'` (todos los componentes evaluables tienen peso `> 0` en Sección IX y suman `100%` dentro de tolerancia `0.01`).
- `'SECCION_IX_NORMALIZADO'` (pesos provenientes de Sección IX cuya suma difiere de `100%`, normalizados proporcionalmente).
- `'UNICO_COMPONENTE'` (curso con 1 único componente con sumativas visibles: peso efectivo `100%`).
- `'FALLBACK_EQUITATIVO'` (múltiples componentes con sumativas visibles sin Sección IX válida o con pesos faltantes: peso `100 / N`).
- `'SIN_SUMATIVAS'` (el curso no tiene actividades `SUMATIVA` con `visible = true`).

Valores posibles de `asistencia[*].umbral_origen`:
- `'COMPONENTE'` (`curso.componente.porcentaje_asistencia_obligatoria !== null`).
- `'FALLBACK_CATEDRA'` (`porcentaje_asistencia_obligatoria === null` en Cátedra → `0.0`).
- `'FALLBACK_PRACTICO'` (`porcentaje_asistencia_obligatoria === null` en Taller/Laboratorio/otro → `70.0`).

---

#### 4.5. Ajustes Menores en Modelos Existentes

1. **`app/Models/Curso/InscripcionCurso.php`**: agregar `'promedio_parcial' => 'float'` en `casts()` (sin tocar `BaseInscripcionCurso.php`):
   ```php
   protected function casts(): array
   {
       return [
           'promedio_parcial'       => 'float',
           'nota_presentacion'      => 'float',
           'nota_examen'            => 'float',
           'porcentaje_asistencia'  => 'float',
           'promedio_final'         => 'float',
           'notas_pendientes_count' => 'integer',
           'fecha_calculo_preacta'  => 'datetime',
       ];
   }
   ```
2. **`app/Models/Curso/Acta.php`**: agregar `'cur_codigo_oracle' => 'integer'` en `casts()` (sin tocar `BaseActa.php`).

---

## 5. Resolución de Puntos Finos y Casos Borde

### 5.1. Punto Fino #1: Cruce `SeccionIXContenido` ↔ `curso.componente` / `tipo_componente`
- **Obtención del programa vigente**:
  ```php
  $programa = Programa::where('id_curso', $idCurso)
      ->where('es_actual', true)
      ->orderByRaw("CASE estado
          WHEN 'APROBADO' THEN 0
          WHEN 'PUBLICADO' THEN 1
          WHEN 'COMPLETO' THEN 2
          WHEN 'BASICO_COMPLETO' THEN 3
          ELSE 4
      END")
      ->orderByDesc('version_programa')
      ->first();
  ```
  Si no existe ningún registro con `es_actual = true`, fallback al último `Programa::where('id_curso', $idCurso)->orderByDesc('version_programa')->first()`.
- **Extracción segura**: envolver `$programa->getSecciones()->seccionIX()` en verificación de `is_array($programa->data_syllabus)` y `try/catch (\Throwable)` para que un JSONB corrupto o incompleto nunca tumbe el recálculo, degradando controladamente al fallback con advertencia `'SYLLABUS_SECCION_IX_INVALIDA'`.
- **Cruce normalizado**:
  - Cada fila `ComponenteEvaluacion` de `$secIX->tablaComponentes` se indexa por `normalizarTipoComponente($item->componente)`.
  - Cada `Componente` del curso se busca por `normalizarTipoComponente($componente->tipoComponente?->tipo ?? '')`.
  - Ejemplos cubiertos: `'Cátedra'` ↔ `'CATEDRA'` ↔ `'catedra'`, `'Taller '` ↔ `'TALLER'`, `'Laboratorio'` ↔ `'LABORATORIO'`.
- **Política de fallback cuando falta `Programa` o pesos completos**:
  1. Si solo 1 componente del curso tiene sumativas visibles → peso `100.0` (`origen_pesos = 'UNICO_COMPONENTE'`).
  2. Si existen $N \ge 2$ componentes con sumativas visibles:
     - Si todos los $N$ matchean en Sección IX con `porcentaje > 0`: usar sus porcentajes; si `abs($suma - 100.0) >= 0.01`, normalizar por `$suma` y agregar advertencia `'PESOS_SYLLABUS_NO_SUMAN_100'`.
     - Si falta `Programa`, falta Sección IX o algún componente evaluable no tiene peso `> 0`: aplicar reparto equitativo ($w_c = 100.0 / N$, `origen_pesos = 'FALLBACK_EQUITATIVO'`) y agregar advertencia `'SIN_PESOS_SYLLABUS_FALLBACK_EQUITATIVO'` o `'PESOS_SYLLABUS_INCOMPLETOS_FALLBACK'`.
- **Componentes sin sumativas visibles**: no participan en la ponderación de `PP`, pero sí se evalúan para asistencia (si tienen clases registradas y exigencia `> 0`).

### 5.2. Punto Fino #2: Asistencia por Componente
- **Fuente real**: `curso.clase` (sesiones por componente) y `curso.asistencia` (`esta_presente boolean`, vinculada vía `id_inscripcion_componente`).
- **Estados que cuentan como presente**: estrictamente `esta_presente = true`. `esta_presente = false` y la **ausencia de fila** en `curso.asistencia` para una `curso.clase` existente del componente cuentan como no presente (`0` en el numerador, `1` en el denominador), replicando exactamente el criterio ya usado en `RendimientoCursoEstudiante::asistencia()`.
- **Umbral obligatorio**:
  - Fuente de verdad (OBS-45): `curso.componente.porcentaje_asistencia_obligatoria` (se ignora `ComponenteEvaluacion::$asistenciaObligatoria`, tal como documenta `StudentSyllabusPresenter::conAsistenciaDelCurso()`).
  - Lectura estricta con `!== null` (nunca `?:` ni `empty()`): `0.0` significa explícitamente "sin exigencia de asistencia".
  - Si `porcentaje_asistencia_obligatoria === null`: `ASISTENCIA_DEFAULT_CATEDRA = 0.0` para Cátedra, `ASISTENCIA_DEFAULT_PRACTICO = 70.0` para Taller / Laboratorio / otros.
- **División por cero (`0` clases registradas)**: si un componente tiene `0` filas en `curso.clase`, `asist_c = null` y `cumple = true` (no reprueba por inasistencia).
- **Alumnos con inscripción parcial por componente (Migración 19 / Intranet)**:
  - Si el estudiante tiene al menos 1 fila en `curso.inscripcion_componente` para el curso, se evalúa asistencia únicamente sobre sus componentes inscritos.
  - Si el estudiante no tiene ninguna fila en `curso.inscripcion_componente` (ej. creación manual directa en tests sin trigger), se evalúan todos los componentes del curso.

### 5.3. Punto Fino #3: Casts JSONB
- Verificado en código real que `BaseActa`, `BaseInscripcionCurso` y `BaseActaEventoLog` ya declaran `'array'` para `cabecera_oracle_cache`, `detalle_calculo_acta`, `titulares_firmantes_ids` y `payload`, y Laravel 12 fusiona `$casts` de la clase base con `casts()` de la subclase.
- Solo se agregan `'promedio_parcial' => 'float'` en `InscripcionCurso::casts()` y `'cur_codigo_oracle' => 'integer'` en `Acta::casts()`.

### 5.4. Punto Fino #4: Nota Efectiva, `diferencia_decimas` y Cero Queries N+1
- **Consistencia con `DocenteActivityController` y `RendimientoCursoEstudiante`**:
  - Cuando existe `integrante_grupo.nota_individual` (lo normal tras pasar por `storeEvaluacion`, `updateIntegrante`, `recalcularNotasIndividuales` o `rellenarNotasFaltantesConMinima`), ya incorpora `diferencia_decimas` y la acotación `[1.0, 7.0]`.
  - Si `nota_individual` fuese `null` pero `actividad_asignada_grupo.nota` no es `null`, se usa `nota_grupal` sumando `diferencia_decimas` si estuviera presente (acotada a `[1.0, 7.0]` y redondeada a 1 decimal), equivalente a `COALESCE(ig.nota_individual, clamp(aag.nota + COALESCE(ig.diferencia_decimas, 0)))`.
  - Nunca se inventan `1.0`s si ambas son `null`.
- **Presupuesto de queries acotado a $O(1)$ respecto a la cantidad de alumnos (sin N+1)**:
  - Lectura total por curso: **9 queries constantes** (`Curso lock`, `Acta lock`, `Componentes + TipoComponente`, `Programa`, `InscripcionCurso`, `InscripcionComponente`, `Actividades`, `IntegranteGrupo + Grupo`, `Clases + Asistencias` en 2 queries).
  - Escritura: 1 `UPDATE` (`saveQuietly`) por `InscripcionCurso` únicamente si hubo cambios efectivos (o para refrescar `fecha_calculo_preacta`), 1 `UPDATE` en `curso.acta`, 0–1 `UPDATE` en `curso.curso` (solo si cambió `estado_acta`), y 0–K `INSERT` en `curso.acta_evento_log` solo cuando haya transición real de anulación/rehabilitación/desactualización.

### 5.5. Punto Fino #5: Interacción con `Curso::booted()`, `BloqueablePorCursoCerrado` e `InscripcionCurso::booted()`
- **`Curso::booted()`**: solo rechaza `updating` si el curso ya estaba `CERRADO` o `FIRMADO_INTRANET`. Como `recalcularParaCurso()` toma `lockForUpdate()` y retorna inmediatamente si `$curso->estaCerrado()`, nunca viola el candado. La actualización de `curso.curso.estado_acta` se realiza con `Curso::whereKey(...)->update(...)` + `forceFill()->syncOriginalAttributes()`, evitando persistir atributos transitorios en memoria (mismo patrón de `Curso::cerrarPorFirmaExterna()`).
- **`InscripcionCurso::booted()` y `BloqueablePorCursoCerrado`**: usar `$inscripcion->saveQuietly()` evita disparar `GrupoIndividualService::asegurarGruposParaEstudiante()` N veces y evita N consultas redundantes de `Curso::asegurarAbiertoPorId()` mientras ya se mantiene el lock exclusivo del curso abierto dentro de la transacción.

### 5.6. Matriz de Casos Borde Adicionales

| Caso borde | Comportamiento exacto esperado |
| :--- | :--- |
| Curso `CERRADO` o `FIRMADO_INTRANET` | Retorno temprano con `omitidoPorCursoCerrado: true`, `cambioEstadoActa: false`, sin modificar ninguna tabla ni registrar eventos. |
| Curso sin componente `genera_acta = true` | Fallback al componente principal en orden `C > T > L` (`TipoComponente::ordenarCTL`), registra advertencia `COMPONENTE_GENERA_ACTA_NO_MARCADO_FALLBACK_CTL`. |
| Curso sin ningún componente | No crea `curso.acta` (`acta: null`), registra advertencia `CURSO_SIN_COMPONENTES`. |
| Curso con `0` estudiantes `INSCRITO` | `totalInscritos: 0`, hash determinístico de `[]`, `NO_ENVIADO -> PREACTA_CALCULADA` (o `DESACTUALIZADO` si antes había alumnos enviados). |
| Curso con `0` sumativas `visible = true` | Todos los inscritos quedan `INCOMPLETO` (`pp = null`, `np = null`, `pf = null`, `notas_pendientes_count = 0`), advertencia `SIN_SUMATIVAS_VISIBLES`. |
| Sumativa con `visible = false` (con o sin notas) | Completamente ignorada en `PP`, `tiene_rojo_sumativo` y `notas_pendientes_count`. |
| Actividad `FORMATIVA` con `visible = true` | Completamente ignorada en cálculo y hash. |
| Alumno con `PP = 5.5` pero una sumativa `3.8` (`tiene_rojo_sumativo = true`) | `NP = min(5.5, 3.9) = 3.9`. Va a examen. Si saca `EX = 4.2` (`>= 4.2`) → `APROBADO_EXAMEN`, `PF = redondearNota(0.8*5.5 + 0.2*4.2) = 5.2`. Si saca `EX = 4.1` (`< 4.2`) → `REPROBADO_EXAMEN`, `PF = redondearNota(0.8*3.9 + 0.2*4.1) = 3.9`. |
| Alumno con `PP = 3.1` (sin rojos imposibles, es `< 3.2`) | `REPROBADO_NOTA`, `PF = 3.1`, sin derecho a examen. Si tenía nota de examen cargada, se marca `examen_anulado = true` (`REPROBADO_POR_NOTA_MINIMA`). |
| Alumno con `PP = 3.2` y sin nota de examen | Sí tiene derecho a examen: `A_EXAMEN`, `PF = null` (`0.8*3.2 + 0.2*7.0 = 3.96 -> 4.0`). |
| Alumno con `PP = 6.0` (sin rojos), pero asistencia `65.00% < 70.00%` en Taller | `REPROBADO_INASISTENCIA`, `PF = min(6.0, 3.9) = 3.9` (precedencia sobre eximición y examen). Si tenía examen, `examen_anulado = true` (`REPROBADO_POR_INASISTENCIA`). |
| Alumno con `PP = 3.0` Y asistencia `50.00% < 70.00%` en Taller | `REPROBADO_INASISTENCIA` (Paso 2 precede a Paso 3), `PF = min(3.0, 3.9) = 3.0`. |
| Alumno `INCOMPLETO` que tenía `nota_examen = 5.0` | Conserva `nota_examen = 5.0`, `situacion_acta = INCOMPLETO`, `examen_anulado = false`, sin emitir `EXAMEN_ANULADO` hasta que tenga todas las sumativas completas. |
| Recálculos idempotentes consecutivos con examen ya anulado | `examen_anulado` sigue `true`, pero **NO** se emite un nuevo evento `EXAMEN_ANULADO` (`examenesAnulados: 0`). |
| Recálculos consecutivos tras `DESACTUALIZADO` | **NO** se emite un nuevo evento `ACTA_DESACTUALIZADA` mientras el estado anterior ya sea `DESACTUALIZADO`. |
| Docente revierte nota tras envío v1 (`ENVIADO -> DESACTUALIZADO -> ENVIADO`) | El SHA-256 vuelve a igualar `hash_ultimo_envio` y restaura automáticamente `estado_acta = ENVIADO` en `curso.acta` y `curso.curso`. |
| Alumno `RETIRADO` con notas antiguas | Ignorado por completo en cálculo y en `ActaDigestBuilder`. |
| Múltiples filas `integrante_grupo` para el mismo `(id_estudiante, id_actividad)` | Se resuelve determinísticamente tomando la fila con mayor `id_asignado_actividad`. |
| Redondeo Art. 25 en límites exactos | `4.346 -> 4.35 -> 4.4`; `3.946 -> 3.95 -> 4.0`; `3.944 -> 3.94 -> 3.9`; `0.8*3.9 + 0.2*4.2 = 3.96 -> 4.0`; `0.8*3.9 + 0.2*4.1 = 3.94 -> 3.9`. |

---

## 6. Plan de Implementación Paso a Paso (Orden Atómico y Commits Sugeridos)

Se recomienda ejecutar Fase A en 4 pasos atómicos verificables individualmente sobre la rama `feat/cierre-curso-preactas`:

1. **Paso 1 — Ajustes menores de casts + DTO de contrato compartido**
   - Editar `app/Models/Curso/InscripcionCurso.php` (agregar `'promedio_parcial' => 'float'` en `casts()`).
   - Editar `app/Models/Curso/Acta.php` (agregar `'cur_codigo_oracle' => 'integer'` en `casts()`).
   - Crear `app/DTOs/Curso/ResultadoCalculoPreActa.php`.
   - *Commit sugerido*: `feat(actas): agregar DTO ResultadoCalculoPreActa y completar casts de pre-acta`

2. **Paso 2 — Pilar 2: `ActaDigestBuilder` (puro)**
   - Crear `app/Services/Curso/ActaDigestBuilder.php`.
   - Crear tests unitarios del digest (determinismo, ordenamiento por `id_estudiante`, formato decimal `1`/`2`, `nota_examen_efectiva` vs `examen_anulado`, filtrado `INSCRITO`, 0 inscritos).
   - *Commit sugerido*: `feat(actas): implementar ActaDigestBuilder con huella SHA-256 deterministica`

3. **Paso 3 — Pilar 1: `CalculoActaCursoService`**
   - Crear `app/Services/Curso/CalculoActaCursoService.php` implementando:
     - Constantes reglamentarias, `redondearNota()`, `normalizarTipoComponente()`, `evaluarSituacionEstudiante()`.
     - `recalcularParaCurso()` con transacción + `lockForUpdate()`, carga batch sin N+1, cruce `SeccionIXContenido` con fallback, asistencia por componente con fallback `0%/70%`, anulación/rehabilitación no destructiva con eventos, persistencia vía `saveQuietly()`, actualización de `curso.acta` y sincronización de `curso.curso.estado_acta`.
   - *Commit sugerido*: `feat(actas): implementar CalculoActaCursoService con motor reglamentario y anulacion de examen`

4. **Paso 4 — Suite exhaustiva de verificación Pest 4**
   - Completar `tests/Unit/Services/Curso/CalculoActaCursoTest.php` (pruebas unitarias puras de matemática, árbol de precedencia y `ActaDigestBuilder`).
   - Crear `tests/Feature/Curso/CalculoActaCursoServiceTest.php` (pruebas de integración contra PostgreSQL con `DatabaseTransactions` cubriendo persistencia, locks, `SeccionIXContenido`, asistencia real, `diferencia_decimas`, anulación/rehabilitación en `acta_evento_log`, ciclo `NO_ENVIADO -> PREACTA_CALCULADA` y `ENVIADO <-> DESACTUALIZADO`, y retorno temprano por curso cerrado).
   - Ejecutar la suite completa de actas para validar cero regresiones sobre `FEAT-05.1`.
   - *Commit sugerido*: `test(actas): agregar pruebas unitarias y de integracion para CalculoActaCursoService y ActaDigestBuilder`

---

## 7. Plan de Verificación y Matriz Exhaustiva de Pruebas (Pest 4)

### 7.1. Convenciones del Repositorio
- `tests/Pest.php` extiende `Tests\TestCase::class` tanto en `Unit` como en `Feature`.
- Los tests que tocan PostgreSQL en `tests/Feature/Curso/` (`ExamenActividadTest.php`, `AuditoriaYRellenoNotasTest.php`, `CursoLockTest.php`) usan `uses(DatabaseTransactions::class);` y mockean `IntranetService` en `beforeEach` cuando crean cursos vía `CursoService::create()`.
- Los tests unitarios puros (`tests/Unit/Services/RendimientoPromedioTest.php`) instancian el servicio directamente sin tocar BD.

### 7.2. Matriz de Pruebas — Unitarias Puras (`tests/Unit/Services/Curso/CalculoActaCursoTest.php`)

| # | Grupo | Escenario de prueba | Aserción esperada |
| :---: | :--- | :--- | :--- |
| U1 | Redondeo Art. 25 | `4.346`, `3.946`, `3.945`, `3.944`, `3.95`, `4.0` | `4.4`, `4.0`, `4.0`, `3.9`, `4.0`, `4.0` |
| U2 | Redondeo Art. 25 (80/20) | `0.8*3.1 + 0.2*7.0`, `0.8*3.2 + 0.2*7.0`, `0.8*3.9 + 0.2*4.2`, `0.8*3.9 + 0.2*4.1` | `3.9`, `4.0`, `4.0`, `3.9` |
| U3 | Normalización tipo | `'Cátedra'`, `' CATEDRA '`, `'cátedra'`, `'Taller'`, `'Laboratorio'` | `'CATEDRA'`, `'CATEDRA'`, `'CATEDRA'`, `'TALLER'`, `'LABORATORIO'` |
| U4 | Precedencia Paso 0 | 1 sumativa pendiente de 3 (incluso con nota de examen previa) | `INCOMPLETO`, `pp = null`, `np = null`, `pf = null`, `notas_pendientes_count = 1`, `examen_anulado = false` |
| U5 | Precedencia Paso 1 + 4 | Sumativas `5.0 (40%)` y `6.0 (60%)`, sin rojos, asistencia OK | `PP = 5.6`, `NP = 5.6`, `tiene_rojo_sumativo = false`, `EXIMIDO`, `PF = 5.6` |
| U6 | Regla del Rojo + Examen aprobado | Sumativas `6.0 (50%)` y `3.8 (50%)` (`PP = 4.9`, rojo), `EX = 4.2` | `NP = 3.9`, `tiene_rojo_sumativo = true`, `APROBADO_EXAMEN`, `PF = redondearNota(0.8*4.9 + 0.2*4.2) = 4.8` |
| U7 | Regla del Rojo + Examen reprobado | Sumativas `6.0 (50%)` y `3.8 (50%)` (`PP = 4.9`, rojo), `EX = 4.1` | `NP = 3.9`, `REPROBADO_EXAMEN`, `PF = redondearNota(0.8*3.9 + 0.2*4.1) = 3.9` |
| U8 | Regla del Rojo sin nota de examen | `PP = 5.2`, una sumativa `3.9`, `EX = null` | `NP = 3.9`, `A_EXAMEN`, `PF = null`, `examen_anulado = false` |
| U9 | Corte nota mínima `< 3.2` | `PP = 3.1`, sin rojos extra, asistencia OK | `REPROBADO_NOTA`, `NP = 3.1`, `PF = 3.1` (sin derecho a examen) |
| U10 | Borde derecho a examen `= 3.2` | `PP = 3.2`, `EX = null` y luego `EX = 7.0` | Con `null` → `A_EXAMEN`; con `7.0` → `APROBADO_EXAMEN`, `PF = 4.0` |
| U11 | Inasistencia manda sobre todo | `PP = 6.2` sin rojos, Taller `69.99% < 70%` | `REPROBADO_INASISTENCIA`, `PF = 3.9` (`min(PP, 3.9)`) |
| U12 | Inasistencia con `PP < 3.9` | `PP = 2.8`, Taller `50% < 70%` | `REPROBADO_INASISTENCIA`, `PF = 2.8` (`min(2.8, 3.9)`) |
| U13 | Fallback asistencia `null` | Cátedra (`null` → `0%`, asist `20%`) vs Taller (`null` → `70%`, asist `60%`) | Cátedra cumple; Taller reprueba por inasistencia |
| U14 | `0` clases en componente | Componente con umbral `70%` y `0` clases registradas | `porcentaje = null`, `cumple = true` (sin división por cero) |
| U15 | Múltiples componentes + Sección IX | Cátedra `70%` (`prom = 5.0`), Taller `30%` (`prom = 6.0`) | `PP = 5.3` |
| U16 | Anulación de examen (3 motivos) | `nota_examen = 5.0` cuando alumno resulta `EXIMIDO`, `REPROBADO_NOTA` o `REPROBADO_INASISTENCIA` | `nota_examen` intacta (`5.0`), `examen_anulado = true`, motivo exacto (`EXIMIDO_SIN_EXAMEN`, `REPROBADO_POR_NOTA_MINIMA`, `REPROBADO_POR_INASISTENCIA`), no entra en `PF` |
| U17 | `ActaDigestBuilder` determinismo | Mismo conjunto de alumnos en orden invertido y con floats `5` vs `5.0` vs `"5.00"` | Mismo SHA-256 de 64 caracteres hexadecimales |
| U18 | `ActaDigestBuilder` filtrado y examen anulado | Incluye alumno `RETIRADO` (ignorado); cambia `nota_examen` cuando `examen_anulado = true` | `RETIRADO` no altera hash; con `examen_anulado = true`, `nota_examen_efectiva` es `null` |
| U19 | `ActaDigestBuilder` sin inscritos | Vector vacío `[]` | SHA-256 válido igual a `hash('sha256', '[]')` |

### 7.3. Matriz de Pruebas — Integración contra BD (`tests/Feature/Curso/CalculoActaCursoServiceTest.php`)

| # | Escenario de integración | Qué verifica en PostgreSQL |
| :---: | :--- | :--- |
| I1 | Ciclo completo multi-componente con `Programa` (Sección IX) | Crea curso (Cátedra + Taller), `Programa` con Sección IX (`60%/40%`, sin tilde `'CATEDRA'`), sumativas visibles, ocultas y formativas, asistencia en `curso.clase`/`curso.asistencia`. Verifica que `recalcularParaCurso()` crea `curso.acta`, actualiza `curso.inscripcion_curso` (`promedio_parcial`, `nota_presentacion`, `porcentaje_asistencia`, `promedio_final`, `situacion_acta`, `detalle_calculo_acta`), ignora sumativas ocultas y formativas, y transiciona `NO_ENVIADO -> PREACTA_CALCULADA` tanto en `curso.acta` como en `curso.curso`. |
| I2 | Fallback de pesos cuando falta `Programa` | Curso con 2 componentes con sumativas visibles y sin `Programa`: aplica `50%/50%` y deja advertencia `SIN_PESOS_SYLLABUS_FALLBACK_EQUITATIVO` en `ResultadoCalculoPreActa::$advertencias` y en `detalle_calculo_acta`. |
| I3 | Notas grupales + `diferencia_decimas` + clases sin fila en `curso.asistencia` | Verifica nota efectiva con ajuste de décimas (acotado `[1.0, 7.0]`) y que una clase sin fila de asistencia para el estudiante cuenta como ausente (`presentes / total_clases`). |
| I4 | Anulación y rehabilitación no destructiva del examen con bitácora | Alumno con rojo y `EXAMEN = 5.0` (`APROBADO_EXAMEN`) → docente sube sumativa y queda `EXIMIDO`: `nota_examen` sigue `5.0`, `examen_anulado = true`, 1 evento `EXAMEN_ANULADO` en `curso.acta_evento_log`. Segundo recálculo idempotente no duplica evento. Docente baja sumativa de nuevo → `examen_anulado = false`, `APROBADO_EXAMEN`, 1 evento `EXAMEN_REHABILITADO` y `examenesRehabilitados = 1`. |
| I5 | Transición `ENVIADO -> DESACTUALIZADO -> ENVIADO` por SHA-256 | Simula acta ya enviada (`version_actual = 1`, `estado_acta = ENVIADO`, `hash_ultimo_envio = hash_v1`). Modifica nota sumativa → recálculo cambia a `DESACTUALIZADO` en `curso.acta` y `curso.curso` y registra 1 evento `ACTA_DESACTUALIZADA`. Segundo cambio en `DESACTUALIZADO` no duplica `ACTA_DESACTUALIZADA`. Revertir la nota al valor original → hash vuelve a coincidir y restaura automáticamente `estado_acta = ENVIADO`. |
| I6 | Retiro de estudiante invalida hash | Con acta `ENVIADO`, cambiar `estado_inscripcion` de un alumno a `RETIRADO` → `recalcularParaCurso()` lo excluye del digest y marca `DESACTUALIZADO`. |
| I7 | Retorno temprano en curso cerrado | Con curso en `CERRADO` / `FIRMADO_INTRANET`, `recalcularParaCurso()` retorna `omitidoPorCursoCerrado: true`, no lanza `CursoCerradoException` y no altera `inscripcion_curso`, `curso.acta` ni `curso.acta_evento_log`. |
| I8 | Sin efecto secundario de `InscripcionCurso::saved` ni N+1 excesivo | Verifica que `recalcularParaCurso()` con varios inscritos no crea grupos en actividades invisibles (gracias a `saveQuietly()`) y mantiene un número de consultas acotado e independiente de la cantidad de alumnos en lectura. |
| I9 | Fallback componente sin `genera_acta = true` | Curso cuyos componentes tienen todos `genera_acta = false` → crea `curso.acta` sobre el componente de mayor prioridad CTL y reporta advertencia `COMPONENTE_GENERA_ACTA_NO_MARCADO_FALLBACK_CTL`. |

### 7.4. Comandos de Verificación

```bash
# Pruebas nuevas de Fase A (unitarias + integración)
php artisan test --filter=CalculoActaCurso

# Regresión sobre toda la base de FEAT-05.1
php artisan test tests/Feature/Curso/ExamenActividadTest.php \
                 tests/Feature/Curso/AuditoriaYRellenoNotasTest.php \
                 tests/Feature/Curso/CursoLockTest.php \
                 tests/Unit/Services/RendimientoPromedioTest.php
```

---

## 8. Criterios de Aceptación (DoD) de la Fase A

- [ ] Existe `App\DTOs\Curso\ResultadoCalculoPreActa` (`readonly`) cumpliendo exactamente las 12 propiedades y tipos del Contrato Compartido entre Fases.
- [ ] Existe `App\Services\Curso\ActaDigestBuilder` puro, determinístico, filtrado a `INSCRITO`, ordenado por `id_estudiante ASC`, con formato decimal fijo (`1`/`2`), `nota_examen_efectiva`, serialización `JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION` y `SHA-256`.
- [ ] Existe `App\Services\Curso\CalculoActaCursoService` con las 8 constantes reglamentarias centralizadas, `redondearNota()` doble paso Art. 25, cruce normalizado `SeccionIXContenido` ↔ `curso.componente` con fallback advertido, asistencia real sobre `curso.clase`/`curso.asistencia` con fallback `0%/70%`, y árbol de precedencia completo.
- [ ] La invalidación y rehabilitación del examen es 100% no destructiva (`nota_examen` intacta), registra `EXAMEN_ANULADO` / `EXAMEN_REHABILITADO` vía `$curso->registrarEventoActa(...)` solo ante transiciones reales (sin duplicación en recálculos idempotentes).
- [ ] `recalcularParaCurso()` opera bajo `DB::transaction()` + `lockForUpdate()`, retorna `omitidoPorCursoCerrado: true` sin mutar datos cuando el curso está cerrado, persiste `InscripcionCurso` con `saveQuietly()` (sin N+1 ni disparo de `GrupoIndividualService`), actualiza `curso.acta` y sincroniza `curso.curso.estado_acta`.
- [ ] Las transiciones `NO_ENVIADO -> PREACTA_CALCULADA` y `ENVIADO <-> DESACTUALIZADO` (con evento `ACTA_DESACTUALIZADA` solo en `ENVIADO -> DESACTUALIZADO`) están verificadas con reversión automática a `ENVIADO`.
- [ ] Fase A permanece 100% desacoplada de colas/eventos de Fase C y de Oracle/envío de Fases B y D.
- [ ] `php artisan test --filter=CalculoActaCurso` y toda la suite de regresión de `FEAT-05.1` pasan en verde (`0` fallos).
