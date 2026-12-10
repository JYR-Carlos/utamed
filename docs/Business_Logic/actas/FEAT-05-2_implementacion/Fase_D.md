# Fase D — Orquestación de Envío de Actas y Snapshots Versionados (Pilar 4B)

## 1. Ficha Técnica

| Atributo | Valor |
| :--- | :--- |
| **Tarjeta Trello** | `#224 · FEAT-05.2` (`5 pts` Fibonacci · P2 · Release R2) |
| **Rama de trabajo** | `feat/cierre-curso-preactas` |
| **Documentos base** | `docs/Business_Logic/actas/FEAT-05-2.md`, `docs/Business_Logic/actas/contexto-llm/implementation_plan_cierre_curso_preactas.md`, `docs/Business_Logic/actas/actas.md` |
| **Depende de** | `FEAT-05.1` (ya en rama), **Fase A** (`CalculoActaCursoService`, `ResultadoCalculoPreActa`, `ActaDigestBuilder`) y **Fase B** (`ActaExternaStatusChecker`, `OracleActaStatusService`, `EstadoActaExterna`) |
| **Paralelizable con** | **Fase C** (eventos, cola `ShouldQueueAfterCommit` y cableado en controladores) |
| **Entregables principales** | `PayloadEnvioActaExterna`, `ResultadoEnvioActaExterna`, `ActaExternaWriter`, `UnconfiguredActaExternaWriter`, `ActaNoEnviableException`, `ActaEnvioService`, binding en `AppServiceProvider`, ajustes menores en `Acta` / `ActaEnvio` y suite `tests/Feature/Curso/CierreExternoYActasTest.php` |

---

## 2. Objetivo, Alcance y Límites Explícitos

### 2.1. Objetivo

Construir el punto de convergencia del motor de pre-actas (**Pilar 4B**): el servicio orquestador `ActaEnvioService` y el contrato desacoplado `ActaExternaWriter` que permiten validar, congelar y emitir el acta de un curso hacia Oracle/Intranet en versiones incrementales (`v1`, `v2`, `v3`...) sobre un mismo identificador externo (`cba_id_oracle`), garantizando:

1. Verificación en vivo del estado oficial en Oracle antes de emitir (si ya está firmada o enviada a Registraduría, rechazar con `RECHAZADO_FIRMADA`, cerrar el curso y responder `423 Locked`).
2. Recálculo síncrono obligatorio previo a la emisión (inmune a demoras o caída de workers de cola).
3. Validación estricta de requisitos locales (`genera_acta = true`, sumativas visibles = `100%` por componente evaluable con tolerancia de punto flotante, `0` sumativas pendientes, `0` alumnos `A_EXAMEN` sin nota de examen, titular firmante con RUT válido y al menos un inscrito).
4. Persistencia atómica del estado en `curso.acta` + `curso.curso`, del snapshot legal inmutable en `curso.acta_envio` y de la bitácora en `curso.acta_evento_log`, incluyendo trazabilidad completa de representación administrativa (`titulares_firmantes_ids`, `id_usuario_actor`, `enviado_por_admin`).

### 2.2. Qué SÍ entra en Fase D

- DTOs de envío y resultado en `app/DTOs/Intranet/`:
  - `PayloadEnvioActaExterna`
  - `ResultadoEnvioActaExterna`
- Contrato desacoplado de escritura externa y fallback seguro en `app/Contracts/Intranet/` y `app/Services/Intranet/`:
  - `ActaExternaWriter`
  - `UnconfiguredActaExternaWriter` (bindeado por defecto en `AppServiceProvider`)
- Excepción de dominio `App\Exceptions\ActaNoEnviableException` (HTTP `422 Unprocessable Entity`) con detalle estructurado por categoría y mensaje orientador.
- Servicio `App\Services\Curso\ActaEnvioService` con `validarPrecondiciones(Curso $curso)` y `enviar(Curso $curso, Usuario $actor, ?string $ipEmisor = null): ActaEnvio`.
- Ajuste menor de cast en `App\Models\Curso\Acta` (`cur_codigo_oracle => 'integer'`) y constantes/scopes de estado en `App\Models\Curso\ActaEnvio`.
- Registro opcional del renderizado de `ActaNoEnviableException` en `bootstrap/app.php` (siguiendo el patrón de `CursoCerradoException`).
- Suite de integración completa `tests/Feature/Curso/CierreExternoYActasTest.php` en Pest 4 cubriendo el ciclo de vida completo con fakes de `ActaExternaStatusChecker` y `ActaExternaWriter`.

### 2.3. Qué NO entra en Fase D (límites estrictos)

- **Escritura física a las 5 tablas Oracle** (`REG_CAB_ACTA`, detalle de actas, folios, notas parciales, asistencia): pertenece a `FEAT-05` Sub-bloques 2–4; en Fase D se inyecta vía `ActaExternaWriter`.
- **Controladores HTTP, rutas, policies de envío o pantallas Svelte/Inertia**: pertenecen a la capa UI/API posterior.
- **Pipeline de eventos/cola (`RecalcularPreActaCursoListener`)**: pertenece a Fase C; Fase D no depende de eventos ni workers para funcionar ni testearse.
- **Comando cron semanal `actas:verificar-estado-externo`**: explícitamente postergado a trabajo futuro.

### 2.4. Contrato Compartido Consumido (Fases A y B)

Fase D consume exclusivamente las siguientes firmas públicas (no las modifica):

- **De Fase A:**
  - `App\Services\Curso\CalculoActaCursoService::recalcularParaCurso(Curso|int $curso, ?Usuario $actor = null): ResultadoCalculoPreActa`
  - `App\DTOs\Curso\ResultadoCalculoPreActa` con propiedades: `$acta`, `$hashActual`, `$estadoAnterior`, `$estadoNuevo`, `$totalInscritos`, `$incompletosCount`, `$aExamenSinNotaCount`, `$examenesAnulados`, `$examenesRehabilitados`, `$omitidoPorCursoCerrado`, `$cambioEstadoActa`, `$advertencias`.
- **De Fase B:**
  - `App\Services\Intranet\OracleActaStatusService::sincronizarEstadoExterno(Curso $curso, ?Usuario $actor = null): EstadoActaExterna`
  - `App\Contracts\Intranet\ActaExternaStatusChecker` (reemplazable vía `app()->instance(...)` en tests).
  - `App\DTOs\Intranet\EstadoActaExterna` con `estaCerradaOficialmente(): bool`, `$cbaIdOracle`, `$curCodigoOracle`, `$firmadaEnIntranet`, `$enviadaARegistraduria`, `$fechaFirmaExterna`, `$fechaEnvioRegistraduria`, `$cabeceraRaw`.

---

## 3. Auditoría del Código Real

### 3.1. Esquema PostgreSQL (`database/migrations/27_add_actas_auditoria_y_preactas.php`)

Todas las tablas requeridas ya existen y son idempotentes:

| Tabla | Columnas relevantes para Fase D | Constraints e índices críticos |
| :--- | :--- | :--- |
| `curso.acta` | `id_acta`, `id_curso`, `id_componente`, `cba_id_oracle (bigint)`, `cur_codigo_oracle (bigint)`, `estado_acta (varchar 30, default 'NO_ENVIADO')`, `version_actual (int, default 0)`, `hash_preacta_actual (varchar 64)`, `hash_ultimo_envio (varchar 64)`, `fecha_primer_envio`, `fecha_ultimo_envio`, `fecha_ultima_preacta`, `fecha_firma_externa`, `fecha_envio_registraduria`, `fecha_ultima_verificacion_externa`, `cabecera_oracle_cache (jsonb)` | `pk_acta (id_acta)`, **`uq_acta_curso UNIQUE (id_curso)`**, `fk_acta_componente (ON DELETE RESTRICT)` |
| `curso.acta_envio` | `id_acta_envio`, `id_acta`, `id_curso`, `version (int NOT NULL)`, `cba_id_oracle (bigint)`, `hash_contenido (varchar 64 NOT NULL)`, `estado_envio (varchar 30 NOT NULL)`, `titulares_firmantes_ids (jsonb DEFAULT '[]')`, `id_usuario_actor (int)`, `enviado_por_admin (bool DEFAULT FALSE)`, `ip_emisor (varchar 45)`, `fecha_envio (timestamp DEFAULT now())`, `snapshot_alumnos (jsonb DEFAULT '[]')`, `cabecera_oracle_snapshot (jsonb)`, `error_detalle (text)` | `pk_acta_envio (id_acta_envio)`, **`uq_acta_envio_version UNIQUE (id_acta, version)`**, `idx_acta_envio_curso_fecha (id_curso, fecha_envio DESC)` |
| `curso.acta_evento_log` | `id_acta_evento_log`, `id_curso`, `id_acta (nullable)`, `tipo_evento (varchar 50)`, `estado_anterior (varchar 40)`, `estado_nuevo (varchar 40)`, `id_usuario_actor`, `titulares_firmantes_ids (jsonb DEFAULT '[]')`, `ejecutado_por_admin (bool DEFAULT FALSE)`, `mensaje (text)`, `payload (jsonb)`, `fecha_evento (timestamp DEFAULT now())` | `pk_acta_evento_log`, `idx_acta_evento_log_curso_fecha (id_curso, fecha_evento DESC)` |
| `curso.inscripcion_curso` | `id_inscripcion_curso`, `id_curso`, `id_estudiante`, `cod_inscripcion_uta`, `estado_inscripcion`, `promedio_parcial`, `nota_presentacion`, `nota_examen`, `examen_anulado`, `motivo_anulacion_examen`, `porcentaje_asistencia`, `promedio_final`, `situacion_acta`, `tiene_rojo_sumativo`, `notas_pendientes_count`, `detalle_calculo_acta (jsonb)`, `fecha_calculo_preacta` | Accessor `InscripcionCurso::getInsIdAttribute()` resuelve `INS_ID` desde `curso.inscripcion_componente.cod_inscripcion_curso_uta` con fallback a `cod_inscripcion_uta` |

### 3.2. Revisión de Casts y Modelos Base

Verificado directamente en los archivos del repositorio (recordando que `Base*` se autogenera y nunca debe editarse; en Laravel 12 `HasAttributes::getCasts()` hace `array_merge($this->casts, $this->casts())`):

1. **`BaseActaEnvio` + `ActaEnvio`**:
   - `BaseActaEnvio::$casts` ya declara: `titulares_firmantes_ids => 'array'`, `enviado_por_admin => 'boolean'`, `snapshot_alumnos => 'array'`, `cabecera_oracle_snapshot => 'array'`.
   - `ActaEnvio::casts()` agrega: `version => 'integer'`, `cba_id_oracle => 'integer'`, `fecha_envio => 'datetime'`.
   - **Conclusión**: Todos los campos JSONB, enteros y fechas de `ActaEnvio` ya están correctamente casteados. Solo agregaremos constantes de dominio (`ESTADO_ENVIADO`, `ESTADO_FALLIDO`) y el scope `scopeExitosos()` en `ActaEnvio.php`.
2. **`BaseActa` + `Acta`**:
   - `BaseActa::$casts` declara `cabecera_oracle_cache => 'array'`.
   - `Acta::casts()` ya incluye `'cur_codigo_oracle' => 'integer'`, `version_actual => 'integer'`, `cba_id_oracle => 'integer'` y las 6 fechas como `'datetime'` (sin cambios pendientes en `Acta.php`).
3. **`BaseActaEventoLog` + `ActaEventoLog`**:
   - Todos los casts (`titulares_firmantes_ids => 'array'`, `ejecutado_por_admin => 'boolean'`, `payload => 'array'`, `fecha_evento => 'datetime'`) están completos.
4. **Inmunidad frente al trait `BloqueablePorCursoCerrado`**:
   - Verificado que `Acta`, `ActaEnvio` y `ActaEventoLog` **no** utilizan `BloqueablePorCursoCerrado`. Esto es indispensable para que `ActaEnvioService` pueda registrar `RECHAZADO_FIRMADA` en `curso.acta_evento_log` inmediatamente después de que `OracleActaStatusService` cierre el curso.

### 3.3. Helpers ya disponibles en `app/Models/Curso/Curso.php`

- `Curso::booted()`: impide `updating`, `deleting` y `restoring` si el estado *original* ya era `CERRADO` o `FIRMADO_INTRANET` (lanza `CursoCerradoException`). Mientras el curso está `ABIERTO`, permite actualizar `estado_acta = EstadoActa::ENVIADO->value`.
- `Curso::estaCerrado(): bool` y `Curso::asegurarAbierto(?string $mensaje = null): void`.
- `Curso::cerrarPorFirmaExterna(?Usuario $actor = null, ?string $mensaje = null, ?array $payload = null, ?int $idActa = null): bool`: idempotente; ejecuta update directo por PK y registra `ACTA_FIRMADA_INTRANET`.
- `Curso::titularesFirmantesIds(): array`: combina `curso.id_docente_titular` + `curso.docente_componente` (`es_titular = true`) → `usuario.docente.id_usuario`, retornando enteros únicos ordenados ascendentemente (`array<int, int>`).
- `Curso::esEjecutadoPorAdmin(?Usuario $actor): bool`: devuelve `false` si `$actor` está dentro de `titularesFirmantesIds()`, y en caso contrario evalúa `$actor->isSuperAdmin() || $actor->hasAnyRole(['SuperAdmin', 'Administrador'])`.
  - *Hallazgo menor de auditoría*: `Usuario::ROLES_ADMINISTRATIVOS` define `['SuperAdmin', 'Super Admin', 'Admin', 'Administrador']`. Si algún rol administrativo usa el alias `'Admin'` o `'Super Admin'` sin permiso wildcard `*`, `esEjecutadoPorAdmin()` no lo detectaría; se recomienda alinear la línea 273 de `Curso.php` con `Usuario::ROLES_ADMINISTRATIVOS` como mejora puntual opcional (sin alterar contratos).
- `Curso::registrarEventoActa(...)`: construye automáticamente `titulares_firmantes_ids`, `ejecutado_por_admin`, `id_usuario_actor` y resuelve `id_acta` por defecto.
- `Curso::rellenarNotasFaltantesConMinima(Usuario $actor, ?string $motivo = null): array`: rellena `1.0` (`nota_cierre_automatica = true`) en sumativas visibles sin nota y en `EXAMEN` de alumnos con `situacion_acta = 'A_EXAMEN'` sin nota; será probado en integración directa con `ActaEnvioService`.

### 3.4. Almacenamiento del RUT del Docente Titular (`usuario.usuario` vs `usuario.docente`)

- Verificado en `BaseDocente`: `usuario.docente` **no posee columna `rut`** (solo `id_docente`, `grado`, `titulo`, `cargo`, `id_usuario`).
- El RUT reside únicamente en `usuario.usuario.rut`, normalizado por el mutador `Usuario::rut()` mediante `App\Support\Rut::normalizar()` al formato canónico sin puntos y con guion (ej. `18111002-2`, `9123456-K`, regex `Rut::PATRON_CANONICO`).
- El modelo `Curso` posee la relación `docenteTitular()` (`id_docente_titular` → `Docente` → `usuario()`), además de la tabla pivote `curso.docente_componente` (`es_titular = true`).

### 3.5. Estructura de Componentes, `SeccionIXContenido` y Actividades

- `TipoComponente::ordenarCTL(Collection $componentes)` ordena componentes por prioridad institucional `Cátedra (1) > Taller (2) > Laboratorio (3)` y desempata por `id_componente`.
- `Programa` (`SeccionIXContenido`): debe resolverse con el mismo criterio defensivo que `CalculoActaCursoService::cargarPesosSeccionIX()` (priorizando `es_actual = true`, ordenando por estado `APROBADO > PUBLICADO > COMPLETO > BASICO_COMPLETO` y `version_programa DESC`, con fallback sin `es_actual`, llamando a `$programa->getSecciones()->seccionIX()` dentro de `try/catch`). `SeccionIXContenido::$tablaComponentes` contiene instancias de `ComponenteEvaluacion` (`$componente` string, `$porcentaje` float, `$generaActa` bool, `$aprobacionObligatoria` bool, `$asistenciaObligatoria` ?float).
- En `agenda.actividad`, las evaluaciones tienen `tipo_actividad` (`TipoActividad::SUMATIVA`, `FORMATIVA`, `EXAMEN`), `visible` (`bool`) y `ponderacion` (`0..100`). La actividad `EXAMEN` siempre tiene `ponderacion = 0` y no participa en la suma `100%` de sumativas.

---

## 4. Diseño Técnico Detallado por Archivo

### 4.1. Diagrama de Flujo de `ActaEnvioService::enviar()`

```mermaid
flowchart TD
    A["ActaEnvioService::enviar(curso, actor, ipEmisor)"] --> B{"curso.estaCerrado() localmente?"}
    B -- "Sí" --> C["Lanzar CursoCerradoException (423)"]
    B -- "No" --> D["Fase B: OracleActaStatusService::sincronizarEstadoExterno(curso, actor)"]
    D --> E{"estadoExterno.estaCerradaOficialmente()?"}
    E -- "Sí" --> F["Registrar RECHAZADO_FIRMADA en curso.acta_evento_log<br/>curso.refresh() -> asegurar CERRADO"]
    F --> C
    E -- "No" --> G["Fase A: CalculoActaCursoService::recalcularParaCurso(curso, actor)"]
    G --> H{"resultado.omitidoPorCursoCerrado?"}
    H -- "Sí" --> C
    H -- "No" --> I["DB::transaction() + lockForUpdate() en curso.curso y curso.acta"]
    I --> J{"Revalidar curso abierto + precondiciones locales"}
    J -- "Fallan" --> K["Rollback automático<br/>Lanzar ActaNoEnviableException (422)"]
    J -- "OK" --> L["Resolver titularesFirmantesIds, rutTitularPrincipal, enviadoPorAdmin<br/>Construir snapshot_alumnos y PayloadEnvioActaExterna (version = v + 1)"]
    L --> M["Invocar ActaExternaWriter::enviar(payload)"]
    M -- "Excepción" --> N["Rollback de transacción principal"]
    N --> O["TX corta independiente:<br/>1. Log ACTA_ENVIO_FALLIDO en acta_evento_log<br/>2. Upsert ActaEnvio(id_acta, version, FALLIDO, error_detalle)<br/>3. Relanzar excepción"]
    M -- "OK (cbaIdOracle)" --> P["Validar cbaIdOracle (> 0 y sin cambio en v2+)<br/>Actualizar curso.acta y curso.curso.estado_acta = ENVIADO<br/>Upsert ActaEnvio(id_acta, version, ENVIADO, error_detalle = null)<br/>Log ACTA_ENVIADA (v1) o ACTA_REENVIADA (v2+)"]
    P --> Q["Commit y retornar ActaEnvio"]
```

### 4.2. `app/DTOs/Intranet/PayloadEnvioActaExterna.php`

DTO inmutable (`final readonly class`) que encapsula todo lo necesario para que el futuro adapter Oracle (Sub-bloques 2–4 de `FEAT-05`) cree `REG_CAB_ACTA` en `v1` o actualice el mismo `CBA_ID` en `v2+`.

```php
<?php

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
        ];
    }
}
```

### 4.3. `app/DTOs/Intranet/ResultadoEnvioActaExterna.php`

DTO inmutable que representa la respuesta confirmada del writer externo.

```php
<?php

namespace App\DTOs\Intranet;

final readonly class ResultadoEnvioActaExterna
{
    /**
     * @param  array<string, mixed>  $cabeceraOracleSnapshot
     * @param  array<string, mixed>  $metadata
     */
    public function __construct(
        public int $cbaIdOracle,
        public bool $esCreacion,
        public array $cabeceraOracleSnapshot = [],
        public array $metadata = [],
    ) {}

    public function toArray(): array
    {
        return [
            'cba_id_oracle'            => $this->cbaIdOracle,
            'es_creacion'              => $this->esCreacion,
            'cabecera_oracle_snapshot' => $this->cabeceraOracleSnapshot,
            'metadata'                 => $this->metadata,
        ];
    }
}
```

### 4.4. `app/Contracts/Intranet/ActaExternaWriter.php`

Contrato desacoplado hacia la escritura Oracle (Sub-bloques 2–4 de `FEAT-05`):

```php
<?php

namespace App\Contracts\Intranet;

use App\DTOs\Intranet\PayloadEnvioActaExterna;
use App\DTOs\Intranet\ResultadoEnvioActaExterna;

interface ActaExternaWriter
{
    /**
     * Transmite el acta hacia el sistema externo (Oracle/Intranet).
     *
     * - Si $payload->cbaIdOracle es null (v1): crea la cabecera abierta
     *   (CBA_FECHA_CIERRE = NULL) y retorna el nuevo cbaIdOracle con esCreacion = true.
     * - Si $payload->cbaIdOracle es entero (v2+): actualiza esa misma acta
     *   y confirma el mismo cbaIdOracle con esCreacion = false.
     */
    public function enviar(PayloadEnvioActaExterna $payload): ResultadoEnvioActaExterna;
}
```

### 4.5. `app/Services/Intranet/UnconfiguredActaExternaWriter.php`

Implementación segura por defecto mientras no exista el adapter físico a las 5 tablas Oracle. Evita que el contenedor de dependencias falle al resolver `ActaEnvioService` y falla explícitamente si se intenta enviar en un entorno sin adapter Oracle configurado:

```php
<?php

namespace App\Services\Intranet;

use App\Contracts\Intranet\ActaExternaWriter;
use App\DTOs\Intranet\PayloadEnvioActaExterna;
use App\DTOs\Intranet\ResultadoEnvioActaExterna;
use RuntimeException;

class UnconfiguredActaExternaWriter implements ActaExternaWriter
{
    public function enviar(PayloadEnvioActaExterna $payload): ResultadoEnvioActaExterna
    {
        throw new RuntimeException(
            'El adaptador de escritura de actas hacia Oracle/Intranet (ActaExternaWriter) '
            . 'aún no está configurado. Implemente y registre el adaptador definitivo de FEAT-05 Sub-bloques 2–4.'
        );
    }
}
```

### 4.6. Binding en `app/Providers/AppServiceProvider.php`

En `AppServiceProvider::register()`:

```php
$this->app->bind(
    \App\Contracts\Intranet\ActaExternaWriter::class,
    \App\Services\Intranet\UnconfiguredActaExternaWriter::class,
);
```

Usar `bind` (y no `singleton` cerrado) permite reemplazar limpiamente con `app()->instance(ActaExternaWriter::class, $fake)` en Pest 4 y cambiar el binding en una sola línea cuando se implemente `OracleActaExternaWriter` en la tarjeta siguiente.

### 4.7. `app/Exceptions/ActaNoEnviableException.php`

Excepción de dominio HTTP `422 Unprocessable Entity`, coherente con `CursoCerradoException` (que extiende `Symfony\Component\HttpKernel\Exception\HttpException`):

- **Propiedades públicas (`readonly`)**:
  - `public readonly Curso $curso`
  - `public readonly array $errores` (mapa estructurado por categoría)
- **Categorías estandarizadas de `$errores`**:
  - `componente_acta`: ausencia o ambigüedad de componente con `genera_acta = true`.
  - `sin_inscritos`: el curso no tiene estudiantes en estado `INSCRITO`.
  - `titular_firmante`: no se encontró docente titular con RUT válido para `CBA_USUARIO`.
  - `sumativas_ponderacion`: lista de componentes evaluables cuyas sumativas `visible = true` no suman `100%` (`id_componente`, `tipo_componente`, `suma_actual`, `esperado`, `actividades_sumativas_visibles_count`).
  - `notas_sumativas_faltantes`: lista de alumnos con `notas_pendientes_count > 0` o `situacion_acta === 'INCOMPLETO'` (`id_estudiante`, `nombre_completo`, `notas_pendientes_count`, `actividades_faltantes`).
  - `examenes_pendientes`: lista de alumnos en situación `A_EXAMEN` sin nota de examen registrada (`id_estudiante`, `nombre_completo`, `nota_presentacion`).
  - `preacta_inconsistente`: defensivo si faltara `hash_preacta_actual` o algún alumno elegible tuviera `promedio_final === null` tras el recálculo síncrono.
- **Métodos auxiliares**:
  - `sugiereRellenoMinimas(): bool`: retorna `true` si existen errores en `notas_sumativas_faltantes` o `examenes_pendientes`.
  - `construirMensajeResumen(array $errores): string`: arma un mensaje legible en español listando los motivos detectados; cuando `sugiereRellenoMinimas()` es `true`, añade explícitamente: *"Complete las calificaciones pendientes manualmente o ejecute la acción de relleno con nota mínima 1.0 (rellenarNotasFaltantesConMinima) antes de enviar el acta."*
  - `toArray(): array`: retorna `['code' => 'ACTA_NO_ENVIABLE', 'id_curso' => $this->curso->id_curso, 'message' => $this->getMessage(), 'sugiere_relleno_minimas' => $this->sugiereRellenoMinimas(), 'errores' => $this->errores]`.
- **Render en `bootstrap/app.php`**: agregar un handler para `ActaNoEnviableException` (`422`) y asegurar el handler para `OracleActaUnavailableException` (`503`) junto al de `CursoCerradoException` (`423`):
  - `X-Inertia` → `back()->with('error', $e->getMessage())`
  - `expectsJson()` → `response()->json($e->toArray(), 422)` (o payload con `code: ORACLE_ACTA_UNAVAILABLE` y `503`)
  - Otros HTTP → `response($e->getMessage(), 422)` (o `503`)

### 4.8. Ajustes Menores en Modelos Existentes (`Acta.php` y `ActaEnvio.php`)

1. **`app/Models/Curso/Acta.php`**:
   - Añadir `'cur_codigo_oracle' => 'integer'` dentro de `casts()`.
2. **`app/Models/Curso/ActaEnvio.php`**:
   - Añadir constantes:
     - `public const ESTADO_ENVIADO = 'ENVIADO';`
     - `public const ESTADO_FALLIDO = 'FALLIDO';`
   - Añadir scope `public function scopeExitosos(Builder $query): Builder` (`where('estado_envio', self::ESTADO_ENVIADO)`).

### 4.9. `app/Services/Curso/ActaEnvioService.php`

#### Dependencias inyectadas por constructor

```php
public function __construct(
    private readonly OracleActaStatusService $oracleStatusService,
    private readonly CalculoActaCursoService $calculoActaService,
    private readonly ActaExternaWriter $actaExternaWriter,
) {}
```

#### Método público 1: `validarPrecondiciones(Curso $curso): array`

Pensado tanto para ser invocado internamente dentro de `enviar()` como para ser reutilizado directamente por futura UI/API (endpoint de "pre-check antes de enviar"). Retorna un arreglo estructurado:

```php
[
    'enviable'                => bool,       // true si $errores === []
    'sugiere_relleno_minimas' => bool,       // true si hay faltantes de sumativas o examen
    'componente_acta_id'      => ?int,
    'cur_codigo_oracle'       => ?int,
    'rut_titular_principal'   => ?string,
    'titulares_firmantes_ids' => array<int, int>,
    'componentes_evaluables'  => array<int, array{
        id_componente: int,
        tipo_componente: string,
        suma_ponderaciones: float,
        valido: bool,
        actividades_visibles_count: int,
    }>,
    'total_inscritos'         => int,
    'errores'                 => array<string, mixed>,
]
```

*Nota*: `validarPrecondiciones(Curso $curso)` **no** realiza escrituras ni llama a Oracle; evalúa el estado local actual en PostgreSQL (asumiendo que el caller ya recalculó o mostrando las precondiciones sobre la foto vigente de `curso.inscripcion_curso`).

#### Método público 2: `enviar(Curso $curso, Usuario $actor, ?string $ipEmisor = null): ActaEnvio`

Secuencia paso a paso:

1. **Verificación local rápida de curso cerrado**:
   - Recargar estado mínimo o evaluar `$curso->estaCerrado()`.
   - Si ya está cerrado localmente (`CERRADO` o `FIRMADO_INTRANET`) → lanzar `new CursoCerradoException($curso)` (`423`). No hace llamadas innecesarias a Oracle.
2. **Verificación externa en vivo (Fase B, actúa además como healthcheck previo a escritura)**:
   - Capturar `$estadoAnterior = $curso->estado_acta;` **antes** de sincronizar para conservar el estado previo real en `acta_evento_log`.
   - Ejecutar `$estadoExterno = $this->oracleStatusService->sincronizarEstadoExterno($curso, $actor)`. (Si Oracle no responde, lanza `OracleActaUnavailableException` antes de abrir locks o invocar al writer).
   - Si `$estadoExterno->estaCerradaOficialmente()`:
     - Refrescar `$curso->refresh()` (Fase B ya transicionó atómicamente a `FIRMADO_INTRANET` + `CERRADO` y despachó `ActaFirmaExternaDetectada`).
     - Por defensa en profundidad, si por cualquier razón el curso aún no estuviera cerrado, invocar `$curso->cerrarPorFirmaExterna($actor)`.
     - Registrar evento **`RECHAZADO_FIRMADA`** en `curso.acta_evento_log` mediante `$curso->registrarEventoActa(...)`:
       - `tipoEvento`: `'RECHAZADO_FIRMADA'`
       - `actor`: `$actor` (internamente persiste `id_usuario_actor`, `titulares_firmantes_ids`, `ejecutado_por_admin`)
       - `estadoAnterior`: `$estadoAnterior` (capturado antes de `sincronizarEstadoExterno()`)
       - `estadoNuevo`: `EstadoActa::FIRMADO_INTRANET->value`
       - `mensaje`: `'Envío rechazado: el acta ya se encuentra firmada o cerrada oficialmente en Intranet/Oracle.'`
       - `payload`: `['cba_id_oracle' => $estadoExterno->cbaIdOracle, 'cur_codigo_oracle' => $estadoExterno->curCodigoOracle, 'firmada_en_intranet' => $estadoExterno->firmadaEnIntranet, 'enviada_a_registraduria' => $estadoExterno->enviadaARegistraduria, 'fecha_firma_externa' => $estadoExterno->fechaFirmaExterna?->toIso8601String(), 'fecha_envio_registraduria' => $estadoExterno->fechaEnvioRegistraduria?->toIso8601String(), 'ip_emisor' => $ipEmisor]`
     - Lanzar `new CursoCerradoException($curso, 'No es posible enviar el acta porque ya fue firmada oficialmente en Intranet/Oracle.')`.
3. **Recálculo síncrono garantizado (Fase A)**:
   - Ejecutar `$resultadoCalculo = $this->calculoActaService->recalcularParaCurso($curso, $actor)`.
   - Si `$resultadoCalculo->omitidoPorCursoCerrado`: refrescar `$curso` y lanzar `new CursoCerradoException($curso)`.
4. **Sección crítica transaccional con exclusión mutua (`DB::transaction` + `lockForUpdate`)**:
   - Guardar contexto mínimo fuera de la transacción (`$contextoFallo = null`) para que, si `ActaExternaWriter::enviar()` lanza excepción y PostgreSQL revierte la transacción/savepoint, se pueda persistir el registro de fallo fuera del rollback.
   - Dentro de `DB::transaction()`:
     a. **Locks ordenados** (siempre en orden `curso.curso` → `curso.acta` para prevenir deadlocks con `CalculoActaCursoService` y `OracleActaStatusService`):
        - `$cursoLocked = Curso::whereKey($curso->id_curso)->lockForUpdate()->firstOrFail();`
        - `$cursoLocked->asegurarAbierto();`
        - `$acta = Acta::where('id_curso', $cursoLocked->id_curso)->lockForUpdate()->first();`
     b. **Validación de precondiciones locales**:
        - Ejecutar `$validacion = $this->validarPrecondiciones($cursoLocked)`.
        - Verificar que `$acta !== null` y que `$acta->hash_preacta_actual` tenga longitud `64`. Si falta (caso anómalo), añadir error en `preacta_inconsistente`.
        - Si `!$validacion['enviable']` → lanzar `new ActaNoEnviableException($cursoLocked, $validacion['errores'])`.
     c. **Construcción de representación legal y snapshot de alumnos**:
        - `$titularesIds = $validacion['titulares_firmantes_ids'];`
        - `$rutTitularPrincipal = $validacion['rut_titular_principal'];`
        - `$enviadoPorAdmin = $cursoLocked->esEjecutadoPorAdmin($actor);`
        - `$nuevaVersion = ((int) $acta->version_actual) + 1;`
        - `$hashContenido = (string) $acta->hash_preacta_actual;`
        - `$curCodigoOracle = $acta->cur_codigo_oracle ?? $validacion['cur_codigo_oracle'];`
        - `$snapshotAlumnos = $this->construirSnapshotAlumnos($cursoLocked);`
        - Construir `PayloadEnvioActaExterna`:
          - `cbaIdOracle: $acta->cba_id_oracle !== null ? (int) $acta->cba_id_oracle : null`
          - `version: $nuevaVersion`
          - `alumnos: $snapshotAlumnos`
        - Poblar `$contextoFallo` con `id_acta`, `id_curso`, `version`, `cba_id_oracle`, `hash_contenido`, `titulares_firmantes_ids`, `enviado_por_admin`, `snapshot_alumnos`, `estado_acta_actual`.
     d. **Escritura externa desacoplada**:
        - Invocar `$resultadoExterno = $this->actaExternaWriter->enviar($payload)`.
        - **Invariantes defensivas sobre `$resultadoExterno`**:
          - Si `$resultadoExterno->cbaIdOracle <= 0`: lanzar `RuntimeException('ActaExternaWriter retornó un cbaIdOracle inválido.')`.
          - Si `$acta->cba_id_oracle !== null && $resultadoExterno->cbaIdOracle !== (int) $acta->cba_id_oracle`: lanzar `RuntimeException(...)` (un reenvío `v2+` jamás puede cambiar el `CBA_ID` existente en Oracle).
     e. **Persistencia atómica del éxito**:
        - `$ahora = now();`
        - `$estadoAnterior = $acta->estado_acta;`
        - Actualizar `$acta`:
          - `cba_id_oracle = $resultadoExterno->cbaIdOracle`
          - `cur_codigo_oracle = $curCodigoOracle`
          - `estado_acta = EstadoActa::ENVIADO->value`
          - `version_actual = $nuevaVersion`
          - `hash_ultimo_envio = $hashContenido`
          - `fecha_primer_envio = $acta->fecha_primer_envio ?? $ahora`
          - `fecha_ultimo_envio = $ahora`
          - `cabecera_oracle_cache = !empty($resultadoExterno->cabeceraOracleSnapshot) ? $resultadoExterno->cabeceraOracleSnapshot : $acta->cabecera_oracle_cache`
        - Sincronizar `$cursoLocked`:
          - `$cursoLocked->estado_acta = EstadoActa::ENVIADO->value; $cursoLocked->save();`
        - Persistir `curso.acta_envio` vía `ActaEnvio::updateOrCreate(['id_acta' => $acta->id_acta, 'version' => $nuevaVersion], [...])`:
          - `id_curso => $cursoLocked->id_curso`
          - `cba_id_oracle => $resultadoExterno->cbaIdOracle`
          - `hash_contenido => $hashContenido`
          - `estado_envio => ActaEnvio::ESTADO_ENVIADO`
          - `titulares_firmantes_ids => $titularesIds`
          - `id_usuario_actor => $actor->id_usuario`
          - `enviado_por_admin => $enviadoPorAdmin`
          - `ip_emisor => $ipEmisor`
          - `fecha_envio => $ahora`
          - `snapshot_alumnos => $snapshotAlumnos`
          - `cabecera_oracle_snapshot => $resultadoExterno->cabeceraOracleSnapshot ?: null`
          - `error_detalle => null`
        - Registrar evento en `curso.acta_evento_log`:
          - `tipoEvento`: `$nuevaVersion === 1 ? 'ACTA_ENVIADA' : 'ACTA_REENVIADA'`
          - `actor`: `$actor`
          - `estadoAnterior`: `$estadoAnterior`
          - `estadoNuevo`: `EstadoActa::ENVIADO->value`
          - `mensaje`: `$nuevaVersion === 1 ? "Acta enviada a Intranet (v1, CBA_ID {$resultadoExterno->cbaIdOracle})." : "Acta reenviada a Intranet (v{$nuevaVersion}, CBA_ID {$resultadoExterno->cbaIdOracle})."`
          - `payload`: `['version' => $nuevaVersion, 'cba_id_oracle' => $resultadoExterno->cbaIdOracle, 'es_creacion' => $resultadoExterno->esCreacion, 'hash_contenido' => $hashContenido, 'total_alumnos' => count($snapshotAlumnos), 'ip_emisor' => $ipEmisor, 'metadata' => $resultadoExterno->metadata]`
          - `idActa`: `$acta->id_acta`
        - Retornar `$actaEnvio`.
5. **Manejo de fallos de escritura externa (fuera del rollback)**:
   - Capturar `\Throwable $e` únicamente alrededor de la transacción:
     - Si `$e instanceof CursoCerradoException || $e instanceof ActaNoEnviableException`: relanzar sin registrar fallo externo (no fue un error de transmisión).
     - Si `$contextoFallo !== null` (el error ocurrió durante/después de la llamada a `ActaExternaWriter`):
       - Ejecutar `registrarFalloEnvioExterno($curso, $actor, $contextoFallo, $ipEmisor, $e)` en una transacción independiente corta (compatible con `SAVEPOINT` de `DatabaseTransactions` en Pest).
     - Relanzar `$e`.

#### Estructura Exacta de `snapshot_alumnos` (JSONB en `curso.acta_envio`)

Ordenado ascendentemente por `id_estudiante` (mismo orden determinístico que `ActaDigestBuilder`), cargando en eager loading `estudiante.usuario` y `estudiante.inscripcionComponentes.componente` para evitar consultas N+1 al evaluar `$inscripcion->ins_id`:

```json
[
  {
    "id_inscripcion_curso": 501,
    "id_estudiante": 1024,
    "ins_id_oracle": 987654,
    "rut": "21111001-1",
    "nombre_completo": "MARIA JOSE PEREZ SOTO",
    "promedio_parcial": 5.2,
    "nota_presentacion": 3.9,
    "tiene_rojo_sumativo": true,
    "nota_examen": 4.5,
    "examen_anulado": false,
    "motivo_anulacion_examen": null,
    "porcentaje_asistencia": 85.0,
    "promedio_final": 5.1,
    "situacion_acta": "APROBADO_EXAMEN",
    "notas_pendientes_count": 0,
    "detalle_calculo_acta": {
      "componentes": [],
      "asistencia": [],
      "advertencias": []
    }
  }
]
```

*Nota sobre precisión numérica*: castear notas a `round((float) $val, 1)` (o `null`) y `porcentaje_asistencia` a `round((float) $val, 2)` (o `null`), asegurando que `promedio_final` nunca sea `null` al momento de emitir.

---

## 5. Resolución de Puntos Finos y Casos Borde

### 5.1. Punto Fino #1 — Constraint `uq_acta_envio_version UNIQUE (id_acta, version)` ante fallos de Oracle

**Problema**: `curso.acta_envio` posee `CONSTRAINT uq_acta_envio_version UNIQUE (id_acta, version)` y también las columnas `estado_envio` y `error_detalle`. Si `ActaExternaWriter::enviar()` falla al intentar emitir `v1` (o `v2`) y se insertara una fila `FALLIDO` sin incrementar `acta.version_actual`, el reintento posterior calcularía nuevamente `version = $acta->version_actual + 1`, violando `uq_acta_envio_version` (`SQLSTATE 23505`).

**Resolución adoptada (sin alterar migraciones ni romper `uq_acta_envio_version`)**:

1. La transacción principal envuelve validación + `lockForUpdate` + `ActaExternaWriter::enviar()` + actualización de `curso.acta` / `curso.acta_envio` / `curso.acta_evento_log`. Así dos envíos concurrentes quedan serializados a nivel PostgreSQL y es imposible crear dos `CBA_ID` en paralelo.
2. Si `ActaExternaWriter::enviar()` falla, la transacción principal hace rollback (`curso.acta` conserva su `version_actual`, `estado_acta`, `hash_ultimo_envio` y `cba_id_oracle` previos intactos).
3. Inmediatamente después (fuera del rollback), `registrarFalloEnvioExterno()` ejecuta una transacción corta independiente que:
   - Inserta un evento **`ACTA_ENVIO_FALLIDO`** en `curso.acta_evento_log` (tabla sin constraint UNIQUE: conserva todos y cada uno de los N intentos fallidos con timestamp, actor, `titulares_firmantes_ids`, `ejecutado_por_admin`, `version_intentada`, `hash_contenido`, `exception_class`, `error_detalle`).
   - Hace `ActaEnvio::updateOrCreate(['id_acta' => $idActa, 'version' => $versionIntentada], [...])` dejando `estado_envio = ActaEnvio::ESTADO_FALLIDO` y `error_detalle = mb_substr($e->getMessage(), 0, 2000)`.
4. Cuando el docente/Admin reintenta el envío de esa misma versión y tiene éxito, `ActaEnvio::updateOrCreate(['id_acta' => $idActa, 'version' => $nuevaVersion], [...])` promueve limpiamente esa fila a `estado_envio = ActaEnvio::ESTADO_ENVIADO` con `error_detalle = null`, nuevo `hash_contenido`, `snapshot_alumnos` actualizado y `cba_id_oracle` confirmado, **sin violar `uq_acta_envio_version`** y manteniendo `version` continua (`1, 2, 3...`).
5. **Regla para consultas sobre `curso.acta_envio`**: siempre usar el scope `ActaEnvio::exitosos()` cuando se requieran únicamente envíos confirmados por Oracle.

*Verificación con Pest `DatabaseTransactions`*: al estar el `catch` fuera del `DB::transaction()` interno (que corre como `SAVEPOINT` bajo `DatabaseTransactions`), el `ROLLBACK TO SAVEPOINT` restaura la conexión sin abortar la transacción de prueba, permitiendo verificar en tests tanto la fila `FALLIDO` en `acta_envio` como el evento `ACTA_ENVIO_FALLIDO` en `acta_evento_log`, seguido de un reintento exitoso sobre la misma versión.

### 5.2. Punto Fino #2 — Definición de "Componente Evaluable" y Tolerancia `100%` (`abs($suma - 100.0) < 0.01`)

**Problema**: Un curso puede tener múltiples filas en `curso.componente` (ej. Cátedra + Taller creados en `CursoService::create`), con o sin `Programa` (`SeccionIXContenido`) cargado. Exigir `100%` ciegamente en todos los componentes del curso bloquearía cursos donde un componente auxiliar no lleva calificación propia (peso `0%` en syllabus o sin syllabus y sin sumativas).

**Definición exacta y coherente con Fase A**:

1. Cargar todos los componentes del curso ordenados por `TipoComponente::ordenarCTL()` junto con `tipoComponente`.
2. Buscar el `Programa` actual (`es_actual = true`) del curso y extraer `SeccionIXContenido::tablaComponentes` (normalizando el nombre de componente: `mb_strtoupper`, trim y remoción de tildes `ÁÉÍÓÚ → AEIOU`, idéntico al criterio de `ExamenActividadService` y Fase A).
3. Consultar para cada componente las actividades con `tipo_actividad = TipoActividad::SUMATIVA->value` y `visible = true` (excluyendo `FORMATIVA` y `EXAMEN`).
4. Un componente es **evaluable** si cumple **al menos una** de estas condiciones:
   - Tiene una entrada en `SeccionIXContenido` con `porcentaje > 0`.
   - Tiene al menos una actividad `SUMATIVA` con `visible = true`.
5. **Caso borde sin componentes evaluables**: si ningún componente resulta evaluable (curso sin sumativas visibles en ningún componente), se considera evaluable el componente `genera_acta = true`, que sumará `0.0` y fallará la validación de `100%` con mensaje claro.
6. **Validación por cada componente evaluable**:
   - Calcular `$suma = (float) $sumativasVisibles->sum(fn (Actividad $a) => (float) $a->ponderacion)`.
   - Es válido si y solo si: `abs($suma - 100.0) < 0.01` (tolerancia de punto flotante especificada en el Punto Fino #5 de `FEAT-05-2.md`, p. ej. `33.33 + 33.33 + 33.34 = 100.00` o `33.333 + 33.333 + 33.333 = 99.999` → diferencia `0.001 < 0.01`).
   - Si no cumple: agregar entrada en `errores['sumativas_ponderacion']`.

### 5.3. Punto Fino #3 — Casts JSONB y Tipos en Modelos

- Confirmado en código real que `BaseActaEnvio` ya castea `titulares_firmantes_ids`, `snapshot_alumnos` y `cabecera_oracle_snapshot` a `'array'` y `enviado_por_admin` a `'boolean'`.
- Confirmado que `BaseActa` ya castea `cabecera_oracle_cache` a `'array'`.
- Confirmado que `BaseActaEventoLog` ya castea `titulares_firmantes_ids` y `payload` a `'array'` y `ejecutado_por_admin` a `'boolean'`.
- **Único ajuste**: agregar `'cur_codigo_oracle' => 'integer'` en `App\Models\Curso\Acta::casts()` (no en `BaseActa`).

### 5.4. Punto Fino #4 — Resolución del RUT del Titular Principal para `CBA_USUARIO`

Dado que `REGISTRADURIA.REG_CAB_ACTA.CBA_USUARIO` es escalar y `usuario.docente` no almacena RUT (vive en `usuario.usuario.rut`), se aplica el siguiente orden determinístico:

1. **Prioridad 1 — Docente titular directo del curso (`curso.id_docente_titular`)**:
   - Resolver `Docente::with('usuario')->find($curso->id_docente_titular)?->usuario?->rut`.
2. **Prioridad 2 — Titular del componente que genera acta (`genera_acta = true`)**:
   - Consultar `curso.docente_componente` del componente `genera_acta = true` con `es_titular = true`, ordenado por `id_docente_componente ASC`, haciendo join con `usuario.docente` y `usuario.usuario` donde `usuario.rut IS NOT NULL AND TRIM(usuario.rut) <> ''`.
3. **Prioridad 3 — Primer titular de cualquier otro componente del curso**:
   - Usar `$curso->titularesFirmantesIds()` (ya ordenado ascendentemente por `id_usuario`) y tomar el primero cuyo `usuario.rut` no sea nulo/vacío.
4. **Normalización y validación**:
   - Usar `Rut::normalizarSiValido($rut)` (que normaliza y valida contra `Rut::esCanonico()`, retornando `null` si el texto no cumple `^\d{7,8}-[0-9K]$`). Si resulta `null` → agregar error en `errores['titular_firmante']` y rechazar con `ActaNoEnviableException`.
5. **Cursos colegiados / múltiples titulares**:
   - `rutTitularPrincipal` siempre transporta el escalar único resuelto por las prioridades 1–3 para `CBA_USUARIO` en Oracle.
   - `titularesFirmantesIds` siempre transporta el arreglo completo `$curso->titularesFirmantesIds()` (todos los `id_usuario` de titulares del curso y sus componentes) para la trazabilidad legal interna en `curso.acta_envio` y `curso.acta_evento_log`.

### 5.5. Otros Casos Borde Relevantes

| Caso borde | Comportamiento definido en Fase D |
| :--- | :--- |
| **Curso sin componente `genera_acta = true`** | `validarPrecondiciones()` agrega error en `componente_acta` y `enviar()` lanza `ActaNoEnviableException` (`422`). |
| **Curso con más de un componente `genera_acta = true`** | En el reglamento vigente (1 acta única por curso, `uq_acta_curso`), se rechaza en `componente_acta` reportando los `id_componente` en conflicto para corrección administrativa. |
| **Curso sin alumnos `INSCRITO`** (solo `RETIRADO` o vacío) | Error en `sin_inscritos`; no se permite emitir actas vacías a Oracle. |
| **Alumno `RETIRADO` con notas faltantes** | Ignorado por completo (tanto en `CalculoActaCursoService`, como en `validarPrecondiciones()` y en `snapshot_alumnos`, que filtran estrictamente `estado_inscripcion = 'INSCRITO'`). |
| **Reenvío con hash idéntico (`ENVIADO` sin cambios)** | Permitido por el principio de libertad de docencia (crea `v(n+1)` sobre el mismo `cba_id_oracle`, registra `ACTA_REENVIADA` y mantiene `estado_acta = ENVIADO`). La UI futura puede avisar si no hubo cambios, sin bloquear el motor. |
| **Reversión de nota tras v1 (`v1 -> edición -> DESACTUALIZADO -> reversión -> ENVIADO`)** | El recálculo síncrono de Fase A compara `hash_preacta_actual === hash_ultimo_envio` y restaura automáticamente `estado_acta = ENVIADO` sin necesidad de reenviar. |
| **Alumno con examen anulado (`examen_anulado = true`)** | No bloquea el envío: su `situacion_acta` es `EXIMIDO`, `REPROBADO_NOTA` o `REPROBADO_INASISTENCIA` (no `A_EXAMEN`), su `promedio_final` está definido, y el snapshot conserva `nota_examen`, `examen_anulado = true` y `motivo_anulacion_examen` para auditoría. |
| **Docente titular que además tiene rol `Administrador` o `SuperAdmin`** | `Curso::esEjecutadoPorAdmin($actor)` verifica primero si `$actor->id_usuario` está en `titularesFirmantesIds()`, retornando `false` (`enviado_por_admin = false`): actúa por derecho propio como titular. |
| **`cur_codigo_oracle` nulo en tests locales sin sincronización Intranet** | Permitido como `?int` en `PayloadEnvioActaExterna` y `curso.acta.cur_codigo_oracle`. El adapter real de Oracle (`FEAT-05` Sub-bloques 2–4) deberá validar explícitamente que `curCodigoOracle` e `ins_id_oracle` no sean nulos en producción lanzando una excepción clara y legible, y ser idempotente en `v1` verificando si ya existe `REG_CAB_ACTA` abierta para ese `CUR_CODIGO`. |

---

## 6. Plan de Implementación Paso a Paso (Orden Atómico)

Ejecutar sobre la rama `feat/cierre-curso-preactas` una vez disponibles Fase A y Fase B:

### Paso 1 — Contratos, DTOs y fallback seguro del writer externo
1. Crear `app/DTOs/Intranet/PayloadEnvioActaExterna.php`.
2. Crear `app/DTOs/Intranet/ResultadoEnvioActaExterna.php`.
3. Crear `app/Contracts/Intranet/ActaExternaWriter.php`.
4. Crear `app/Services/Intranet/UnconfiguredActaExternaWriter.php`.
5. Registrar binding `ActaExternaWriter => UnconfiguredActaExternaWriter` en `app/Providers/AppServiceProvider.php`.

*Commit sugerido*: `feat(actas): agregar contrato ActaExternaWriter y DTOs de envio externo`

### Paso 2 — Excepción de dominio y ajustes de modelos
1. Crear `app/Exceptions/ActaNoEnviableException.php`.
2. Registrar render HTTP/JSON/Inertia (`422`) en `bootstrap/app.php`.
3. Añadir `'cur_codigo_oracle' => 'integer'` en `app/Models/Curso/Acta.php`.
4. Añadir `ESTADO_ENVIADO`, `ESTADO_FALLIDO` y `scopeExitosos()` en `app/Models/Curso/ActaEnvio.php`.
5. *(Opcional)* Alinear `Curso::esEjecutadoPorAdmin()` con `Usuario::ROLES_ADMINISTRATIVOS`.

*Commit sugerido*: `feat(actas): agregar ActaNoEnviableException y utilidades de estado en ActaEnvio`

### Paso 3 — Servicio orquestador `ActaEnvioService`
1. Crear `app/Services/Curso/ActaEnvioService.php` implementando:
   - `validarPrecondiciones(Curso $curso): array`
   - `enviar(Curso $curso, Usuario $actor, ?string $ipEmisor = null): ActaEnvio`
   - Helpers privados: `resolverComponenteActa()`, `resolverComponentesEvaluables()`, `resolverPesosSeccionIX()`, `resolverRutTitularPrincipal()`, `construirSnapshotAlumnos()`, `registrarFalloEnvioExterno()`.

*Commit sugerido*: `feat(actas): implementar ActaEnvioService con validacion 100%, versionado y snapshots`

### Paso 4 — Suite de pruebas de integración `CierreExternoYActasTest`
1. Crear `tests/Feature/Curso/CierreExternoYActasTest.php` cubriendo toda la matriz de la Sección 7.
2. Ejecutar verificación completa de la suite de actas y asegurar 0 regresiones.

*Commit sugerido*: `test(actas): agregar suite CierreExternoYActasTest para envios, snapshots y cierre externo`

---

## 7. Plan de Verificación y Matriz de Pruebas (`tests/Feature/Curso/CierreExternoYActasTest.php`)

### 7.1. Convenciones de Fixtures (alineadas con `tests/Feature/Curso/`)

Siguiendo estrictamente los patrones verificados en `AuditoriaYRellenoNotasTest.php`, `CursoLockTest.php` y `ExamenActividadTest.php`:

- `uses(DatabaseTransactions::class);`
- `beforeEach()` mockea `IntranetService::resolverComponentesDesdeParametros` retornando `collect()` para evitar conexiones Oracle al ejecutar `CursoService::create()`.
- Catálogo académico propio aislado por test (`ACT Test Facultad`, `ACT Test Departamento`, `ACT Test Carrera`, asignatura `ACT-401`, RUTs rango `19444xxx` / `18444xxx` / `21444xxx`) usando `firstOrCreate()`.
- Fakes tipados inline (clases anónimas o helpers privados en el archivo de test) para:
  - `ActaExternaStatusChecker`: configurable por test (`abierta` vs `firmada` con `CBA_FECHA_CIERRE` o `enviadaARegistraduria`, contando llamadas para confirmar consulta en vivo).
  - `ActaExternaWriter`: almacena los `PayloadEnvioActaExterna` recibidos en memoria, asigna un `cbaIdOracle` determinístico en `v1` (ej. `900001`, `esCreacion = true`), reutiliza y valida el mismo `cbaIdOracle` en `v2+` (`esCreacion = false`), y permite programar fallos transitorios (`simularFalloUnaVez`) para probar la recuperación sin colisión de `uq_acta_envio_version`.
- Helpers locales concisos (`cierreUsuario()`, `cierreCrearCurso()`, `cierreInscribir()`, `cierreCrearSumativa()`, `cierrePonerNota()`, `cierrePonerNotaExamen()`).

### 7.2. Matriz Exhaustiva de Casos de Prueba

| # | Caso de prueba (`it(...)`) | Qué valida específicamente |
| :--- | :--- | :--- |
| 1 | **Rechazo por sumativas visibles != 100% y aceptación con tolerancia flotante** | Bloquea con `ActaNoEnviableException` (`422`, categoría `sumativas_ponderacion`) cuando las sumativas visibles suman `80%` o `110%` (ignorando `FORMATIVA`, sumativas ocultas y `EXAMEN` de peso `0`). Verifica además que un componente con peso `> 0` en `SeccionIXContenido` y `0` sumativas visibles es rechazado, mientras que una suma dentro de `abs($suma - 100.0) < 0.01` pasa la validación. |
| 2 | **Rechazo por notas sumativas faltantes o alumnos `A_EXAMEN` sin nota + recuperación vía `rellenarNotasFaltantesConMinima()`** | Con alumno 1 incompleto en sumativa y alumno 2 en `A_EXAMEN` sin nota de examen: `enviar()` lanza `ActaNoEnviableException` (`sugiereRellenoMinimas() === true`, detalle en `notas_sumativas_faltantes` y `examenes_pendientes`, sin invocar a `ActaExternaWriter`). Luego se ejecuta `$curso->rellenarNotasFaltantesConMinima($this->adminUser)`, se vuelve a llamar a `enviar()` y el envío `v1` tiene éxito (alumno 2 queda `REPROBADO_EXAMEN` con `1.0` en `80/20`, `notas_pendientes_count = 0`). |
| 3 | **Rechazo por curso sin inscritos o sin docente titular con RUT válido** | Verifica `ActaNoEnviableException` con categorías `sin_inscritos` y `titular_firmante`, sin crear filas en `curso.acta_envio` ni invocar el writer externo. |
| 4 | **Ciclo completo `v1 → edición → DESACTUALIZADO → reversión → ENVIADO → edición → v2` sobre el mismo `cba_id_oracle`** | 1) Envío `v1` por docente titular crea `cba_id_oracle = 900001`, `acta.version_actual = 1`, `estado_acta = ENVIADO`, `hash_ultimo_envio === hash_preacta_actual`, `fecha_primer_envio` y `fecha_ultimo_envio`, snapshot `v1` en `curso.acta_envio` (`enviado_por_admin = false`) y log `ACTA_ENVIADA`.<br>2) Modificar una nota sumativa + `recalcularParaCurso()` cambia `estado_acta` a `DESACTUALIZADO` (hash difiere).<br>3) Revertir la nota a su valor original + `recalcularParaCurso()` restaura automáticamente `estado_acta = ENVIADO` (hash coincide nuevamente).<br>4) Volver a editar la nota (subir nota real) y ejecutar `enviar()` genera `v2` reutilizando exactamente `cba_id_oracle = 900001` (`esCreacion = false`), incrementa `version_actual = 2`, actualiza `hash_ultimo_envio`, conserva intacto el snapshot `v1` y agrega snapshot `v2` en `curso.acta_envio`, manteniendo `fecha_primer_envio` original y registrando `ACTA_REENVIADA`. |
| 5 | **Representación legal por Administrador en curso colegiado con múltiples titulares** | Curso con `docenteTitular1` como titular del curso y `docenteTitular2` como titular del componente Taller (`es_titular = true`) más un colaborador (`es_titular = false`). Al enviar el `SuperAdmin` (`$this->adminUser`) con IP `10.20.30.40`:<br>- `PayloadEnvioActaExterna::$rutTitularPrincipal` es el RUT canónico de `docenteTitular1` (escalar para `CBA_USUARIO`).<br>- `titulares_firmantes_ids` en payload, `acta_envio` y `acta_evento_log` contiene exactamente `[id_usuario_1, id_usuario_2]` ordenados (excluye colaborador y admin).<br>- `id_usuario_actor` es `$this->adminUser->id_usuario`, `enviado_por_admin = true`, `ip_emisor = '10.20.30.40'`.<br>- Verifica también que si `docenteTitular1` tuviera además rol Admin y enviara él mismo, `enviado_por_admin` es `false`. |
| 6 | **Fallo transitorio del `ActaExternaWriter` y reintento limpio sin colisión de `uq_acta_envio_version`** | Configura fake de `ActaExternaWriter` para lanzar `RuntimeException('Timeout Oracle')` en el primer intento de `v1`. Verifica: excepción propagada, `acta.version_actual` sigue en `0`, `acta.cba_id_oracle` sigue `null`, `acta.estado_acta` NO pasó a `ENVIADO`, se registró evento `ACTA_ENVIO_FALLIDO` en `curso.acta_evento_log` y fila `estado_envio = 'FALLIDO'` con `error_detalle` en `curso.acta_envio`. Al reintentar `enviar()` con el writer operativo, `v1` tiene éxito sin error de unicidad, actualiza la fila `version = 1` a `estado_envio = 'ENVIADO'` (`error_detalle = null`), incrementa `version_actual = 1` y registra `ACTA_ENVIADA`. |
| 7 | **Detección de firma externa en vivo (`CBA_FECHA_CIERRE != null`) → `RECHAZADO_FIRMADA` + cierre atómico + candado `423`** | Tras enviar `v1` (curso abierto), el fake de `ActaExternaStatusChecker` comienza a responder `firmadaEnIntranet = true` con `fechaFirmaExterna`. Al intentar reenviar `v2`:<br>- `ActaExternaWriter` **no** es invocado.<br>- Se lanza `CursoCerradoException` (`423`).<br>- `curso.estado_interno = CERRADO`, `curso.estado_acta = FIRMADO_INTRANET`, `acta.estado_acta = FIRMADO_INTRANET`, `acta.fecha_firma_externa` poblada.<br>- Existen eventos `ACTA_FIRMADA_INTRANET` y `RECHAZADO_FIRMADA` en `curso.acta_evento_log` con `actor`, `titulares_firmantes_ids` y `ejecutado_por_admin`.<br>- Comprueba que el candado `423` queda activo tanto a nivel de dominio (`$curso->asegurarAbierto()`, `$curso->rellenarNotasFaltantesConMinima()`, `$integrante->update(...)`) como en una ruta HTTP mutadora (`postJson` → `423` con `code: CURSO_CERRADO`). |
| 8 | **Snapshot `snapshot_alumnos` conserva trazabilidad completa (incluyendo `examen_anulado = true` y `ins_id_oracle`)** | Verifica estructura exacta de cada fila en `curso.acta_envio.snapshot_alumnos`: orden por `id_estudiante`, `ins_id_oracle`, `rut`, `nombre_completo`, `promedio_parcial`, `nota_presentacion`, `tiene_rojo_sumativo`, `nota_examen`, `examen_anulado`, `motivo_anulacion_examen`, `porcentaje_asistencia`, `promedio_final`, `situacion_acta`, `notas_pendientes_count = 0`, `detalle_calculo_acta`, excluyendo alumnos `RETIRADO`. |
| 9 | **Defensa contra `UnconfiguredActaExternaWriter` y contra cambio indebido de `cba_id_oracle` en reenvío** | Verifica que sin fake registrado `UnconfiguredActaExternaWriter` lanza `RuntimeException` descriptiva, y que si un writer defectuoso devolviera un `cbaIdOracle` distinto en `v2`, la transacción aborta sin corromper `curso.acta`. |

### 7.3. Comandos de Verificación

```bash
php artisan test --filter=CierreExternoYActasTest
php artisan test tests/Feature/Curso/
```

---

## 8. Criterios de Aceptación (DoD) de la Fase D

- [ ] Existen los DTOs inmutables `PayloadEnvioActaExterna` y `ResultadoEnvioActaExterna` en `app/DTOs/Intranet/` respetando el Contrato Compartido.
- [ ] Existe el contrato `App\Contracts\Intranet\ActaExternaWriter` con implementación default `UnconfiguredActaExternaWriter` bindeada en `AppServiceProvider`, completamente desacoplada de la escritura física a las 5 tablas Oracle.
- [ ] Existe `App\Exceptions\ActaNoEnviableException` (HTTP `422`) con errores estructurados por categoría y mensaje orientador que sugiere completar notas o ejecutar `rellenarNotasFaltantesConMinima()`.
- [ ] `ActaEnvioService::enviar()` ejecuta en orden estricto: chequeo local de cierre → consulta en vivo vía `OracleActaStatusService` (`RECHAZADO_FIRMADA` + cierre + `423` si está firmada) → recálculo síncrono vía `CalculoActaCursoService` → `DB::transaction` con `lockForUpdate()` → validaciones locales (`100%` con tolerancia `0.01`, `0` faltantes, `0` `A_EXAMEN` sin nota, titular con RUT válido) → escritura vía `ActaExternaWriter` → persistencia de `curso.acta`, `curso.curso`, `curso.acta_envio` y `curso.acta_evento_log`.
- [ ] El versionado `v1` crea `cba_id_oracle` y `v2+` reutiliza obligatoriamente el mismo `cba_id_oracle` conservando intactos los snapshots históricos en `curso.acta_envio`.
- [ ] Los fallos del writer externo registran `ACTA_ENVIO_FALLIDO` + `error_detalle` sin corromper `curso.acta` ni provocar colisiones con `uq_acta_envio_version` al reintentar.
- [ ] Se registra trazabilidad completa de representación administrativa (`titulares_firmantes_ids`, `id_usuario_actor`, `enviado_por_admin`, `ip_emisor`, `rutTitularPrincipal`).
- [ ] `tests/Feature/Curso/CierreExternoYActasTest.php` pasa al 100% y toda la suite existente en `tests/Feature/Curso/` (`AuditoriaYRellenoNotasTest`, `CursoLockTest`, `ExamenActividadTest`, más suites de Fases A/B) sigue en verde sin regresiones.
