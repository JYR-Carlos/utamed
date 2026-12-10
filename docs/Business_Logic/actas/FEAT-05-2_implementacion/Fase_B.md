# Plan de Implementación — Fase B: Verificación Externa Oracle (Pilar 4A de `FEAT-05.2`)

## 1. Ficha Técnica

| Campo | Valor |
| :--- | :--- |
| **Tarjeta Trello** | `#224 · FEAT-05.2` (`5 pts` Fibonacci · P2 · Release R2) — https://trello.com/c/PpTcKJQi |
| **Fase** | **Fase B — Verificación Externa Oracle (Pilar 4A)** |
| **Rama de trabajo** | `feat/cierre-curso-preactas` |
| **Dependencias técnicas** | Exclusivamente `#223 · FEAT-05.1` *(ya implementada en esta rama: migración `27_add_actas_auditoria_y_preactas.php`, modelos `Acta`/`ActaEventoLog`, `Curso::cerrarPorFirmaExterna`, `CursoCerradoException`, `EnsureCursoAbierto`, `BloqueablePorCursoCerrado`)* |
| **Independencia** | 100% independiente de **Fase A** (cálculo/hash) y **Fase C** (cola reactiva). Es prerrequisito directo de **Fase D** (`ActaEnvioService`). |
| **Motor de pruebas** | Pest 4 sobre PostgreSQL de testing (`phpunit.xml`, `DatabaseTransactions`), sin requerir conexión Oracle activa. |

### Entregables de la Fase B

| Tipo | Ruta exacta | Responsabilidad |
| :--- | :--- | :--- |
| DTO readonly | `app/DTOs/Intranet/EstadoActaExterna.php` | Representación inmutable del estado en vivo de `REGISTRADURIA.REG_CAB_ACTA` + helper `estaCerradaOficialmente()` y `toCacheArray()`. |
| Contrato | `app/Contracts/Intranet/ActaExternaStatusChecker.php` | Interfaz desacoplada para consultar el estado oficial externo del acta (permite fakes en Pest y extensibilidad). |
| Excepción | `app/Exceptions/Intranet/OracleActaUnavailableException.php` | Excepción de infraestructura fail-safe cuando Oracle no responde o falla la consulta. |
| Checker concreto | `app/Services/Intranet/OracleActaExternaChecker.php` | Implementación contra conexión `'oracle'` (`REGISTRADURIA.REG_CAB_ACTA`), resolución `CBA_ID` / `CUR_CODIGO` y hook configurable para Registraduría. |
| Orquestador | `app/Services/Intranet/OracleActaStatusService.php` | Consulta en vivo y sincronización atómica (`lockForUpdate()`) de `curso.acta`, cierre vía `Curso::cerrarPorFirmaExterna()` y despacho `DB::afterCommit` de `ActaFirmaExternaDetectada`. |
| Evento de dominio | `app/Events/Curso/ActaFirmaExternaDetectada.php` | Evento emitido exclusivamente en la transición efectiva hacia cierre oficial externo. |
| Binding IoC | `app/Providers/IntranetViewConnectionProvider.php` | Registro `ActaExternaStatusChecker::class => OracleActaExternaChecker::class`. |
| Config + cast menor | `config/services.php`, `config/database.php`, `.env.example`, `app/Models/Curso/Acta.php` | Bloque `services.intranet_actas`, timeout defensivo de conexión Oracle y cast `'cur_codigo_oracle' => 'integer'`. |
| Suite de pruebas | `tests/Unit/Intranet/EstadoActaExternaTest.php`, `tests/Unit/Intranet/OracleActaExternaCheckerTest.php`, `tests/Feature/Curso/VerificacionExternaActaTest.php` | Cobertura completa de DTO, checker, orquestador, idempotencia, fallos Oracle y bloqueo HTTP `423` + dominio. |

---

## 2. Objetivo, Alcance y Límites Explícitos

### Objetivo

Implementar la capa de **verificación en vivo del estado oficial del acta en Oracle (`REGISTRADURIA.REG_CAB_ACTA`)** y la **transición atómica e idempotente de cierre definitivo en UTAMED** cuando se detecte firma oficial en Intranet (`CBA_FECHA_CIERRE IS NOT NULL`) o envío a Registraduría (mediante hook configurable). Al confirmar cierre externo, el curso pasa a `estado_acta = FIRMADO_INTRANET` y `estado_interno = CERRADO`, activando de inmediato el candado definitivo (`HTTP 423 Locked` y guard de modelos `BloqueablePorCursoCerrado`) ya construido en `FEAT-05.1`.

### Qué ENTRA en Fase B

- Contrato `ActaExternaStatusChecker` y DTO inmutable `EstadoActaExterna`.
- Consulta en vivo de solo lectura sobre `REGISTRADURIA.REG_CAB_ACTA` usando la conexión `'oracle'` (`yajra/laravel-oci8`), resolviendo el identificador externo por `CBA_ID` o `CUR_CODIGO`.
- Hook configurable en `OracleActaExternaChecker` + `config/services.php` para incorporar la segunda condición ("Enviada a Registraduría") sin modificar `OracleActaStatusService` ni `ActaEnvioService` cuando TI confirme la columna/tabla definitiva.
- Servicio orquestador `OracleActaStatusService` (`consultarEstado` y `sincronizarEstadoExterno`) con manejo de locks pesimistas (`lockForUpdate()`), actualización de caché en `curso.acta`, invocación de `Curso::cerrarPorFirmaExterna()` e idempotencia estricta.
- Evento `ActaFirmaExternaDetectada` despachado únicamente tras commit (`DB::afterCommit`) cuando la transición ocurre por primera vez.
- Manejo fail-safe ante fallos/timeouts de Oracle (`OracleActaUnavailableException`).
- Pruebas automatizadas Pest 4 (unitarias + feature integradas con `EnsureCursoAbierto` y `BloqueablePorCursoCerrado`).

### Qué NO ENTRA en Fase B (límites estrictos)

- **Fase A (Motor de cálculo y hash):** `CalculoActaCursoService`, `ActaDigestBuilder`, reglas de redondeo Art. 25, asistencia o anulación de examen.
- **Fase C (Pipeline reactivo en cola):** `RecalcularPreActaCursoListener`, eventos de mutación de notas/asistencia/estructura y cableado en controladores.
- **Fase D (Orquestación de envío y escritura Oracle):** `ActaExternaWriter`, `ActaEnvioService`, validaciones de `100%` / `0` faltantes, creación/modificación de registros en Oracle y snapshots en `curso.acta_envio`.
- **Trabajo futuro postergado:** comando cron semanal `actas:verificar-estado-externo` para sincronización masiva en segundo plano.
- **Rutas HTTP / UI / Controllers de verificación manual:** esta etapa de `FEAT-05.2` es estrictamente backend de dominio/servicios.

---

## 3. Auditoría del Código Real del Repositorio

Toda decisión de diseño de este plan se apoya en la inspección directa del repositorio en la rama `feat/cierre-curso-preactas` (HEAD `10814541`).

### 3.1. Conexión Oracle / Intranet existente

1. **Paquete y driver instalados (`composer.json`):**
   - `yajra/laravel-oci8: ^12.11` sobre PHP `^8.2` y Laravel `^12.34.0`.
   - En `config/database.php` (líneas 57–68) ya existe la conexión `'oracle'`:
     - `driver`: `'oracle'`
     - `host`: `ORACLE_DB_HOST`
     - `port`: `ORACLE_DB_PORT` (`1521`)
     - `database`: `ORACLE_DB_DATABASE`
     - `username`: `ORACLE_DB_USERNAME`
     - `password`: `ORACLE_DB_PASSWORD`
     - `charset`: `'AL32UTF8'`
     - `service_name`: `ORACLE_DB_SERVICE_NAME`
   - No define todavía `options` (`PDO::ATTR_TIMEOUT`) en `config/database.php`.
2. **Comportamiento real de `yajra/laravel-oci8` (`OracleConnector.php` y `OracleGrammar.php`):**
   - `Yajra\Oci8\Connectors\OracleConnector` fija `PDO::ATTR_CASE => PDO::CASE_LOWER`, `PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION`, `PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_OBJ`.
   - Consecuencia crítica: aunque en Oracle las columnas se llamen `CBA_ID`, `CUR_CODIGO`, `CBA_FECHA_CIERRE`, el Query Builder (`DB::connection('oracle')->table(...)`) devuelve las propiedades del `stdClass` en **minúsculas** (`$row->cba_id`, `$row->cur_codigo`, `$row->cba_fecha_cierre`).
   - `OracleGrammar` usa `$wrapper = '%s'` (sin forzar comillas dobles), por lo que `table('REGISTRADURIA.REG_CAB_ACTA')` y columnas sin comillas se compilan como identificadores Oracle estándar.
3. **Capa actual de integración Intranet (`IntranetViewConnectionProvider.php`, `app/Models/External/`, `IntranetService.php`):**
   - `bootstrap/providers.php` registra `App\Providers\IntranetViewConnectionProvider::class`.
   - `IntranetViewConnectionProvider` bindea actualmente `'OracleDataService'` (clase anónima que consulta `VwCarreraCurso`, `VwInscripcion` y `VwAlumno`, todos subclases de `IntranetBaseModel` con `$connection = 'oracle'`).
   - `IntranetBaseModel` implementa `getAttribute($key)` case-insensitive porque Oracle devuelve columnas en mayúsculas o minúsculas según el driver; para el Query Builder de `OracleActaExternaChecker` se debe aplicar una normalización explícita de claves (`array_change_key_case((array) $row, CASE_UPPER)`).
   - `DatabaseServiceProvider` tiene un `DB::listen` que solo ejecuta `SET search_path` cuando `$connection->getDriverName() === 'pgsql'`, por lo que NO interfiere con la conexión `'oracle'`.

### 3.2. Esquema real en PostgreSQL (`curso.componente`, `curso.acta`, `curso.acta_evento_log`)

1. **Columna real de código Oracle en `curso.componente` (`BaseComponente.php`, `Componente.php`, `IntranetService.php`, `CursoService.php`):**
   - El código `CUR_CODIGO` de Oracle se guarda en **`curso.componente.intranet_cur_codigo`** (cast `'integer'` en `Componente.php`). No existe `cod_componente_uta`.
   - Se puebla al crear el curso (`CursoService::create`, líneas 156/189), al copiar (`CursoService::copiar`, línea 357) o al sincronizar con Intranet (`IntranetService::sincronizarComponentes` / `mapearComponenteIntranetAUtamed`). Puede ser `null` en cursos creados desde el Plan de Estudios sin oferta Intranet.
   - Existe el helper estático `TipoComponente::getComponentePrincipal(int $idCurso): ?Componente` (`app/Models/Curso/TipoComponente.php`, líneas 70–81) que resuelve el componente de mayor prioridad en el orden institucional **Cátedra (`1`) > Taller (`2`) > Laboratorio (`3`)**, idéntico al criterio de `ExamenActividadService`.
2. **Estructura real de `curso.acta` (`database/migrations/27_add_actas_auditoria_y_preactas.php`, líneas 89–113):**
   - `id_acta` (PK identity), `id_curso` (`UNIQUE`, FK `ON DELETE CASCADE`), **`id_componente` (`INTEGER NOT NULL`, FK `ON DELETE RESTRICT`)**.
   - `cba_id_oracle` (`bigint null`), `cur_codigo_oracle` (`bigint null`).
   - `estado_acta` (`varchar(30) not null default 'NO_ENVIADO'`), `version_actual` (`integer not null default 0`).
   - `hash_preacta_actual`, `hash_ultimo_envio`, `fecha_primer_envio`, `fecha_ultimo_envio`, `fecha_ultima_preacta`.
   - `fecha_firma_externa` (`timestamp null`), `fecha_envio_registraduria` (`timestamp null`), `fecha_ultima_verificacion_externa` (`timestamp null`), `cabecera_oracle_cache` (`jsonb null`).
   - **Hallazgo menor en `app/Models/Curso/Acta.php`:** `BaseActa` define `protected $casts = ['cabecera_oracle_cache' => 'array'];` y `Acta::casts()` define casts para `version_actual`, `cba_id_oracle` y las 6 fechas, pero **omite `'cur_codigo_oracle' => 'integer'`**. Se agregará en Fase B para evitar strings en PostgreSQL `bigint`.
   - **Relación en `BaseCurso.php` (línea 99):** `$curso->acta()` (`hasOne(Acta::class, 'id_curso', 'id_curso')`) ya existe.
   - **Guard de bloqueo:** `Acta` y `ActaEventoLog` **NO** usan el trait `BloqueablePorCursoCerrado` (verificado por inspección de los 16 modelos que sí lo usan). Esto es correcto e intencional: son registros de auditoría/sincronización externa, no datos docentes mutables.

### 3.3. Candado de curso cerrado y observer `Curso::booted()`

1. **`Curso::booted()` (`app/Models/Curso/Curso.php`, líneas 78–96):**
   - En `static::updating`, revisa `getOriginal('estado_interno')` y `getOriginal('estado_acta')`; si alguno era `CERRADO` o `FIRMADO_INTRANET`, lanza `CursoCerradoException` (`HTTP 423`).
2. **`Curso::cerrarPorFirmaExterna()` (`app/Models/Curso/Curso.php`, líneas 172–214):**
   - Firma actual:
     ```php
     public function cerrarPorFirmaExterna(
         ?Usuario $actor = null,
         ?string $mensaje = null,
         ?array $payload = null,
         ?int $idActa = null,
     ): bool
     ```
   - Verifica idempotencia: si `$this->estadoInternoEnum() === EstadoCurso::CERRADO && $this->estadoActaEnum() === EstadoActa::FIRMADO_INTRANET`, retorna `false` inmediatamente.
   - Abre `DB::transaction(...)` (si ya corre dentro de una transacción PG, Laravel usa un `SAVEPOINT` automáticamente).
   - Persiste mediante **`static::whereKey($this->id_curso)->update($datosCierre + [static::UPDATED_AT => $ahora])`** y sincroniza memoria con `$this->forceFill($datosCierre)->syncOriginalAttributes(...)`. Al usar Query Builder por PK, **no dispara falsamente `Curso::booted()`** incluso si estuviera saneando un estado parcialmente inconsistente.
   - Registra automáticamente el evento en `curso.acta_evento_log` con `tipo_evento = 'ACTA_FIRMADA_INTRANET'`, `estado_anterior`, `estado_nuevo = 'FIRMADO_INTRANET'`, `id_usuario_actor`, `titulares_firmantes_ids`, `ejecutado_por_admin`, `mensaje`, `payload` e `id_acta`.
   - **Importante:** `OracleActaStatusService` NO debe llamar a `$curso->registrarEventoActa('ACTA_FIRMADA_INTRANET', ...)` aparte, porque `cerrarPorFirmaExterna()` ya lo hace exactamente una vez.
3. **Middleware `EnsureCursoAbierto` + `bootstrap/app.php` + `CursoLockTest.php`:**
   - `bootstrap/app.php` (líneas 121–135) renderiza `CursoCerradoException` como:
     - `back()->with('error', ...)` si viene header `X-Inertia`.
     - JSON `{ message, code: 'CURSO_CERRADO', id_curso }` con status **`423`** si `expectsJson()`.
     - Texto plano con status **`423`** en HTTP estándar.
   - `CursoLockTest.php` demuestra el patrón oficial de testing del repo: `uses(DatabaseTransactions::class)` + mock de `IntranetService` en `beforeEach`.
4. **Comportamiento de `DB::afterCommit` con `DatabaseTransactions` en Laravel 12:**
   - Verificado en `vendor/laravel/framework/src/Illuminate/Foundation/Testing/DatabaseTransactionsManager.php` (líneas 60–63): `afterCommitCallbacksShouldBeExecuted($level)` retorna `$level === 1`.
   - Por lo tanto, los callbacks registrados con `DB::afterCommit(...)` dentro de `DB::transaction(...)` **SÍ se ejecutan automáticamente** dentro de tests que usan `DatabaseTransactions` al completar la transacción interna (vuelta a nivel 1), y **NO se ejecutan** si esa transacción hace rollback.
   - Precaución en tests: usar `Event::fake([ActaFirmaExternaDetectada::class])` en lugar de `Event::fake()` global para no desactivar los eventos Eloquent (`Curso::booted()`, `BloqueablePorCursoCerrado`).

---

## 4. Diseño Técnico Detallado por Archivo

### 4.1. `app/DTOs/Intranet/EstadoActaExterna.php`

DTO inmutable (`final readonly class`) que cumple estrictamente el Contrato Compartido entre Fases:

```php
<?php

declare(strict_types=1);

namespace App\DTOs\Intranet;

use Carbon\CarbonInterface;

final readonly class EstadoActaExterna
{
    /**
     * @param array<string, mixed> $cabeceraRaw Fila cruda normalizada (claves en MAYÚSCULAS) de REG_CAB_ACTA
     */
    public function __construct(
        public bool $existeEnOracle,
        public ?int $cbaIdOracle,
        public ?int $curCodigoOracle,
        public bool $firmadaEnIntranet,
        public bool $enviadaARegistraduria,
        public ?CarbonInterface $fechaFirmaExterna,
        public ?CarbonInterface $fechaEnvioRegistraduria,
        public array $cabeceraRaw = [],
    ) {}

    public static function noEncontrada(?int $curCodigoOracle = null, ?int $cbaIdOracle = null): self
    {
        return new self(
            existeEnOracle: false,
            cbaIdOracle: $cbaIdOracle,
            curCodigoOracle: $curCodigoOracle,
            firmadaEnIntranet: false,
            enviadaARegistraduria: false,
            fechaFirmaExterna: null,
            fechaEnvioRegistraduria: null,
            cabeceraRaw: [],
        );
    }

    /**
     * Indica si el acta ya se encuentra oficialmente cerrada en el sistema externo
     * (por firma en Intranet o por envío confirmado a Registraduría).
     */
    public function estaCerradaOficialmente(): bool
    {
        return $this->firmadaEnIntranet || $this->enviadaARegistraduria;
    }

    /**
     * Serialización normalizada y determinista para persistir en
     * `curso.acta.cabecera_oracle_cache` (columna jsonb).
     *
     * @return array<string, mixed>
     */
    public function toCacheArray(): array
    {
        return [
            'existe_en_oracle'          => $this->existeEnOracle,
            'cba_id_oracle'             => $this->cbaIdOracle,
            'cur_codigo_oracle'         => $this->curCodigoOracle,
            'firmada_en_intranet'       => $this->firmadaEnIntranet,
            'enviada_a_registraduria'   => $this->enviadaARegistraduria,
            'cerrada_oficialmente'      => $this->estaCerradaOficialmente(),
            'fecha_firma_externa'       => $this->fechaFirmaExterna?->toIso8601String(),
            'fecha_envio_registraduria' => $this->fechaEnvioRegistraduria?->toIso8601String(),
            'cabecera_raw'              => $this->normalizarValoresRaw($this->cabeceraRaw),
        ];
    }

    /**
     * Garantiza que cualquier valor en cabeceraRaw sea JSON-safe (UTF-8 limpio, fechas ISO-8601).
     *
     * @param array<string, mixed> $raw
     * @return array<string, mixed>
     */
    private function normalizarValoresRaw(array $raw): array
    {
        $normalizado = [];

        foreach ($raw as $key => $value) {
            if ($value instanceof \DateTimeInterface) {
                $normalizado[(string) $key] = $value->format(\DateTimeInterface::ATOM);
            } elseif (is_string($value)) {
                $normalizado[(string) $key] = trim($value);
            } elseif (is_scalar($value) || $value === null) {
                $normalizado[(string) $key] = $value;
            } elseif (is_array($value)) {
                $normalizado[(string) $key] = $this->normalizarValoresRaw($value);
            } else {
                $normalizado[(string) $key] = (string) $value;
            }
        }

        return $normalizado;
    }
}
```

### 4.2. `app/Contracts/Intranet/ActaExternaStatusChecker.php`

```php
<?php

declare(strict_types=1);

namespace App\Contracts\Intranet;

use App\DTOs\Intranet\EstadoActaExterna;
use App\Exceptions\Intranet\OracleActaUnavailableException;
use App\Models\Curso\Acta;
use App\Models\Curso\Curso;

interface ActaExternaStatusChecker
{
    /**
     * Consulta en vivo el estado oficial del acta del curso en Oracle (REG_CAB_ACTA).
     *
     * @throws OracleActaUnavailableException Si Oracle no responde, hace timeout o falla la consulta.
     */
    public function consultarEstado(Curso $curso, ?Acta $acta = null): EstadoActaExterna;
}
```

### 4.3. `app/Exceptions/Intranet/OracleActaUnavailableException.php`

Excepción de infraestructura (fail-safe) para aislar fallos de conectividad/timeout con Oracle y permitir que Fase D (`ActaEnvioService`) aborte envíos de forma segura (sin cerrar el curso ni emitir a ciegas):

```php
<?php

declare(strict_types=1);

namespace App\Exceptions\Intranet;

use RuntimeException;
use Throwable;

class OracleActaUnavailableException extends RuntimeException
{
    public function __construct(
        public readonly int $idCurso,
        public readonly ?int $cbaIdOracle = null,
        public readonly ?int $curCodigoOracle = null,
        string $message = 'No fue posible verificar el estado oficial del acta en Intranet (Oracle).',
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 503, $previous);
    }
}
```

### 4.4. `app/Services/Intranet/OracleActaExternaChecker.php`

Implementación concreta de `ActaExternaStatusChecker` contra la conexión `'oracle'` de Laravel (`yajra/laravel-oci8`).

#### Reglas de resolución de identificadores (`CBA_ID` y `CUR_CODIGO`)

1. Se obtiene `$acta = $acta ?? $curso->acta` (si no fue pasada explícitamente).
2. **`$cbaIdOracle`**: `$acta?->cba_id_oracle ? (int) $acta->cba_id_oracle : null`.
3. **`$curCodigoOracle`**:
   - Prioridad 1: `$acta?->cur_codigo_oracle ? (int) $acta->cur_codigo_oracle : null`.
   - Prioridad 2: `intranet_cur_codigo` del componente del curso con `genera_acta = true` (ordenado por `id_componente`, priorizando los que tengan `intranet_cur_codigo` no nulo).
   - Prioridad 3 (fallback defensivo): `TipoComponente::getComponentePrincipal($curso->id_curso)?->intranet_cur_codigo`.
4. **Si ambos (`$cbaIdOracle` y `$curCodigoOracle`) son `null`:**
   - El curso aún no tiene vínculo con Intranet ni acta emitida. No se ejecuta ninguna consulta contra Oracle (evita `WHERE CUR_CODIGO IS NULL` innecesario y evita fallos espurios en cursos puramente locales).
   - Retorna `EstadoActaExterna::noEncontrada()`.

#### Reglas de consulta SQL a `REGISTRADURIA.REG_CAB_ACTA`

- Conexión leída de `config('services.intranet_actas.connection', 'oracle')`.
- Tabla leída de `config('services.intranet_actas.tabla_cabecera', 'REGISTRADURIA.REG_CAB_ACTA')`.
- **Búsqueda 1 (por `CBA_ID`):** si `$cbaIdOracle !== null`:
  ```php
  $row = $connection->table($tabla)
      ->where('CBA_ID', $cbaIdOracle)
      ->first();
  ```
- **Búsqueda 2 (por `CUR_CODIGO`):** si `$row === null` y `$curCodigoOracle !== null`:
  ```php
  $row = $connection->table($tabla)
      ->where('CUR_CODIGO', $curCodigoOracle)
      ->orderByRaw('CASE WHEN CBA_FECHA_CIERRE IS NOT NULL THEN 0 ELSE 1 END ASC')
      ->orderByDesc('CBA_ID')
      ->first();
  ```
  - *Por qué ese `ORDER BY`*: aunque el diseño institucional contempla 1 acta por `CUR_CODIGO`, si en Oracle existieran registros históricos o borradores previos para un mismo `CUR_CODIGO`, priorizar `CBA_FECHA_CIERRE IS NOT NULL` y luego el mayor `CBA_ID` garantiza que jamás se oculte un acta oficialmente firmada detrás de una fila abierta.
- **Si `$row === null`:** retorna `EstadoActaExterna::noEncontrada(curCodigoOracle: $curCodigoOracle, cbaIdOracle: $cbaIdOracle)`.

#### Normalización de fila y evaluación de condiciones de cierre

- Convertir la fila a arreglo asociativo con claves en MAYÚSCULAS (`array_change_key_case((array) $row, CASE_UPPER)`), haciéndolo inmune a `PDO::CASE_LOWER` (por defecto en `yajra/laravel-oci8`) y `PDO::CASE_UPPER`.
- **Condición 1 — Firma oficial en Intranet (`firmadaEnIntranet`):**
  - Se lee `$rawFechaCierre = $cabecera['CBA_FECHA_CIERRE'] ?? null`.
  - Si no es `null` ni string vacío tras `trim()`:
    - `$firmadaEnIntranet = true`
    - `$fechaFirmaExterna = $this->parsearFechaOracle($rawFechaCierre)` (usa `CarbonImmutable::parse($valor, config('app.timezone', 'America/Santiago'))`; si el formato Oracle fuese no estándar pero no vacío, captura error de parseo sin perder `$firmadaEnIntranet = true`, registrando warning y dejando `now()->toImmutable()` o `null` — recomendado: mantener `$firmadaEnIntranet = true` y `$fechaFirmaExterna = null` con log warning para no inventar fechas falsas).
- **Condición 2 — Hook configurable "Enviada a Registraduría" (`enviadaARegistraduria`):**
  - Encapsulado en el método `protected function evaluarEnvioARegistraduria(ConnectionInterface $connection, array $cabecera, ?int $cbaId, ?int $curCodigo): array` que devuelve `['enviada' => bool, 'fecha' => ?CarbonInterface]`.
  - Lee `config('services.intranet_actas.registraduria')`:
    - Si `enabled === false` (valor por defecto mientras TI no confirme columna/tabla): retorna `['enviada' => false, 'fecha' => null]` sin costo extra.
    - Si `enabled === true` y `strategy === 'column'`:
      - Revisa `column_fecha` (en `$cabecera[strtoupper($colFecha)]`): si tiene valor no vacío → `enviada = true` y parsea fecha.
      - Revisa `column_flag` (en `$cabecera[strtoupper($colFlag)]`): si su valor normalizado (`strtoupper(trim((string) $val))`) pertenece a `flag_values` → `enviada = true`.
    - Si `enabled === true` y `strategy === 'table'`:
      - Consulta `$connection->table($table)->where($fkColumn, $lookupValue)->first()` (usando `$cbaId` si `table_fk_column` es `CBA_ID`, o `$curCodigo` si es `CUR_CODIGO`). Si existe fila → `enviada = true` y parsea `table_fecha_column` si está configurada.
  - **Ventaja arquitectónica:** cuando TI confirme la columna o tabla exacta, activarlo requiere únicamente actualizar variables de entorno / `config/services.php` (o ajustar únicamente este método si la regla fuera compuesta), **sin tocar `OracleActaStatusService`, `EstadoActaExterna`, `ActaExternaStatusChecker` ni `ActaEnvioService`**.

#### Manejo de errores de infraestructura en `OracleActaExternaChecker`

- Toda interacción con `$connection` corre dentro de `try { ... } catch (\Throwable $e)`.
- Ante cualquier excepción (`QueryException`, `PDOException`, error de extensión `oci8` ausente, timeout de red):
  - Registra `Log::error('[OracleActaExternaChecker] Error consultando estado de acta en Oracle', [...])` con `id_curso`, `cba_id_oracle`, `cur_codigo_oracle`, `connection`, `tabla`, `exception_class`, `code`, `message` (sin credenciales).
  - Lanza `new OracleActaUnavailableException(idCurso: $curso->id_curso, cbaIdOracle: $cbaIdOracle, curCodigoOracle: $curCodigoOracle, message: '...', previous: $e)`.
- **Regla de seguridad para SQL:** validar que nombres de columnas/tablas configurados para el hook cumplan `preg_match('/^[A-Z0-9_.]+$/i', $ident)` antes de usarlos en el Query Builder.

### 4.5. `app/Services/Intranet/OracleActaStatusService.php`

Orquestador del Pilar 4A. Inyecta `ActaExternaStatusChecker` para desacoplar 100% la lógica transaccional PostgreSQL del driver Oracle.

```php
<?php

declare(strict_types=1);

namespace App\Services\Intranet;

use App\Contracts\Intranet\ActaExternaStatusChecker;
use App\DTOs\Intranet\EstadoActaExterna;
use App\Enums\Curso\EstadoActa;
use App\Events\Curso\ActaFirmaExternaDetectada;
use App\Exceptions\Intranet\OracleActaUnavailableException;
use App\Models\Curso\Acta;
use App\Models\Curso\Componente;
use App\Models\Curso\Curso;
use App\Models\Curso\TipoComponente;
use App\Models\Usuario\Usuario;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class OracleActaStatusService
{
    public function __construct(
        private readonly ActaExternaStatusChecker $checker,
    ) {}

    /**
     * Consulta en vivo el estado externo sin mutar PostgreSQL.
     *
     * @throws OracleActaUnavailableException
     */
    public function consultarEstado(Curso $curso): EstadoActaExterna
    {
        $acta = $curso->relationLoaded('acta')
            ? $curso->getRelation('acta')
            : $curso->acta()->first();

        return $this->checker->consultarEstado($curso, $acta);
    }

    /**
     * Consulta en vivo el estado externo en Oracle y sincroniza atómicamente
     * `curso.acta`, `curso.curso` y `curso.acta_evento_log`.
     *
     * - Si Oracle reporta cierre oficial (`estaCerradaOficialmente()`):
     *   persiste `FIRMADO_INTRANET` en `curso.acta`, cierra el curso vía
     *   `Curso::cerrarPorFirmaExterna()` y despacha `ActaFirmaExternaDetectada`
     *   tras el commit (`DB::afterCommit`).
     * - Si el curso ya estaba cerrado (`CERRADO` + `FIRMADO_INTRANET`), es
     *   estrictamente idempotente: no lanza `CursoCerradoException`, no duplica
     *   registros en `curso.acta_evento_log` ni vuelve a despachar el evento.
     * - Si Oracle falla, propaga `OracleActaUnavailableException` antes de abrir
     *   la transacción PostgreSQL (fail-safe).
     *
     * @throws OracleActaUnavailableException
     */
    public function sincronizarEstadoExterno(Curso $curso, ?Usuario $actor = null): EstadoActaExterna
    {
        // 1. Consulta en vivo FUERA de la transacción PG para no retener locks durante I/O Oracle.
        $estado = $this->consultarEstado($curso);

        $ahora = now();

        // 2. Sincronización atómica con bloqueo pesimista en orden fijo: curso -> acta.
        DB::transaction(function () use ($curso, $actor, $estado, $ahora): void {
            /** @var Curso $cursoLocked */
            $cursoLocked = Curso::whereKey($curso->id_curso)
                ->lockForUpdate()
                ->firstOrFail();

            /** @var Acta|null $actaLocked */
            $actaLocked = Acta::where('id_curso', $cursoLocked->id_curso)
                ->lockForUpdate()
                ->first();

            if ($actaLocked === null) {
                $actaLocked = $this->crearActaSiHayComponentePrincipal($cursoLocked, $estado);
            }

            // 2a. Persistir metadatos de verificación y caché en curso.acta (si existe)
            if ($actaLocked !== null) {
                $actaLocked->fecha_ultima_verificacion_externa = $ahora;
                $actaLocked->cabecera_oracle_cache = $estado->toCacheArray();

                if ($actaLocked->cba_id_oracle === null && $estado->cbaIdOracle !== null) {
                    $actaLocked->cba_id_oracle = $estado->cbaIdOracle;
                }

                if ($actaLocked->cur_codigo_oracle === null && $estado->curCodigoOracle !== null) {
                    $actaLocked->cur_codigo_oracle = $estado->curCodigoOracle;
                }

                if ($estado->estaCerradaOficialmente()) {
                    $actaLocked->estado_acta = EstadoActa::FIRMADO_INTRANET->value;

                    if ($estado->fechaFirmaExterna !== null && $actaLocked->fecha_firma_externa === null) {
                        $actaLocked->fecha_firma_externa = $estado->fechaFirmaExterna;
                    }

                    if ($estado->fechaEnvioRegistraduria !== null && $actaLocked->fecha_envio_registraduria === null) {
                        $actaLocked->fecha_envio_registraduria = $estado->fechaEnvioRegistraduria;
                    }
                }

                $actaLocked->save();
            }

            // 2b. Si el acta está cerrada oficialmente en Oracle, cerrar curso de forma idempotente
            if ($estado->estaCerradaOficialmente()) {
                $cerroAhora = $cursoLocked->cerrarPorFirmaExterna(
                    actor: $actor,
                    mensaje: $this->construirMensajeCierre($estado),
                    payload: $this->construirPayloadCierre($estado),
                    idActa: $actaLocked?->id_acta,
                );

                if ($cerroAhora) {
                    $evento = new ActaFirmaExternaDetectada(
                        idCurso: (int) $cursoLocked->id_curso,
                        cbaIdOracle: $estado->cbaIdOracle ?? $actaLocked?->cba_id_oracle,
                        fechaFirmaExterna: $estado->fechaFirmaExterna?->toIso8601String(),
                        fechaEnvioRegistraduria: $estado->fechaEnvioRegistraduria?->toIso8601String(),
                        idUsuarioActor: $actor?->id_usuario,
                    );

                    DB::afterCommit(static function () use ($evento): void {
                        event($evento);
                    });
                }
            }
        });

        // 3. Mantener coherente la instancia recibida por el llamador (ej. ActaEnvioService)
        $curso->refresh();
        $curso->unsetRelation('acta');

        return $estado;
    }

    private function crearActaSiHayComponentePrincipal(Curso $curso, EstadoActaExterna $estado): ?Acta
    {
        $componente = $this->resolverComponentePrincipal($curso);
        if ($componente === null) {
            Log::warning('[OracleActaStatusService] El curso no posee componentes; no es posible crear fila en curso.acta.', [
                'id_curso' => $curso->id_curso,
            ]);

            return null;
        }

        return Acta::create([
            'id_curso'          => $curso->id_curso,
            'id_componente'     => $componente->id_componente,
            'cba_id_oracle'     => $estado->cbaIdOracle,
            'cur_codigo_oracle' => $estado->curCodigoOracle ?? $componente->intranet_cur_codigo,
            'estado_acta'       => $curso->estadoActaEnum()->value,
            'version_actual'    => 0,
        ]);
    }

    private function resolverComponentePrincipal(Curso $curso): ?Componente
    {
        $principal = Componente::where('id_curso', $curso->id_curso)
            ->where('genera_acta', true)
            ->orderBy('id_componente')
            ->first();

        return $principal ?? TipoComponente::getComponentePrincipal((int) $curso->id_curso);
    }

    private function construirMensajeCierre(EstadoActaExterna $estado): string
    {
        if ($estado->firmadaEnIntranet && $estado->enviadaARegistraduria) {
            return 'Curso cerrado automáticamente al confirmar firma oficial en Intranet y envío a Registraduría.';
        }

        if ($estado->enviadaARegistraduria) {
            return 'Curso cerrado automáticamente al confirmar envío oficial del acta a Registraduría.';
        }

        return 'Curso cerrado automáticamente al confirmar firma/cierre oficial del acta en Intranet (REG_CAB_ACTA).';
    }

    /**
     * @return array<string, mixed>
     */
    private function construirPayloadCierre(EstadoActaExterna $estado): array
    {
        return [
            'origen'                    => 'ORACLE_REG_CAB_ACTA',
            'cba_id_oracle'             => $estado->cbaIdOracle,
            'cur_codigo_oracle'         => $estado->curCodigoOracle,
            'firmada_en_intranet'       => $estado->firmadaEnIntranet,
            'enviada_a_registraduria'   => $estado->enviadaARegistraduria,
            'fecha_firma_externa'       => $estado->fechaFirmaExterna?->toIso8601String(),
            'fecha_envio_registraduria' => $estado->fechaEnvioRegistraduria?->toIso8601String(),
        ];
    }
}
```

### 4.6. `app/Events/Curso/ActaFirmaExternaDetectada.php`

```php
<?php

declare(strict_types=1);

namespace App\Events\Curso;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class ActaFirmaExternaDetectada
{
    use Dispatchable;
    use SerializesModels;

    public function __construct(
        public readonly int $idCurso,
        public readonly ?int $cbaIdOracle,
        public readonly ?string $fechaFirmaExterna,
        public readonly ?string $fechaEnvioRegistraduria,
        public readonly ?int $idUsuarioActor,
    ) {}
}
```

*Nota:* todas las propiedades son escalares `readonly`, garantizando serialización trivial y determinista tanto para listeners síncronos como para futuros listeners en cola (`ShouldQueue`).

### 4.7. Registro en `app/Providers/IntranetViewConnectionProvider.php`

Se elige `IntranetViewConnectionProvider` (ya registrado en `bootstrap/providers.php`) por cohesión con `'OracleDataService'`, centralizando allí todos los bindings hacia Oracle/Intranet:

```php
use App\Contracts\Intranet\ActaExternaStatusChecker;
use App\Services\Intranet\OracleActaExternaChecker;

// En register():
$this->app->bind(ActaExternaStatusChecker::class, OracleActaExternaChecker::class);
```

- Se utiliza `bind` (no `singleton`) para mantener el checker liviano, sin estado retenido entre requests/tests y fácilmente sustituible en pruebas con `$this->app->bind(ActaExternaStatusChecker::class, ...)` o `$this->app->instance(ActaExternaStatusChecker::class, $fake)`.

### 4.8. Configuración (`config/services.php`, `config/database.php`, `.env.example`) y ajuste en `Acta.php`

1. **`config/services.php`** — agregar clave `'intranet_actas'` (con defaults seguros; no rompe ningún entorno existente sin variables nuevas):
   ```php
   'intranet_actas' => [
       'connection' => env('ORACLE_ACTAS_CONNECTION', 'oracle'),
       'tabla_cabecera' => env('ORACLE_ACTAS_TABLA_CABECERA', 'REGISTRADURIA.REG_CAB_ACTA'),
       'registraduria' => [
           'enabled' => (bool) env('ORACLE_ACTAS_REGISTRADURIA_ENABLED', false),
           'strategy' => env('ORACLE_ACTAS_REGISTRADURIA_STRATEGY', 'column'), // 'column' | 'table'
           'column_fecha' => env('ORACLE_ACTAS_REGISTRADURIA_COLUMN_FECHA'),
           'column_flag' => env('ORACLE_ACTAS_REGISTRADURIA_COLUMN_FLAG'),
           'flag_values' => array_values(array_filter(array_map(
               static fn (string $v): string => strtoupper(trim($v)),
               explode(',', (string) env('ORACLE_ACTAS_REGISTRADURIA_FLAG_VALUES', 'S,1,E,ENVIADA'))
           ))),
           'table' => env('ORACLE_ACTAS_REGISTRADURIA_TABLE'),
           'table_fk_column' => env('ORACLE_ACTAS_REGISTRADURIA_FK_COLUMN', 'CBA_ID'),
           'table_fecha_column' => env('ORACLE_ACTAS_REGISTRADURIA_TABLE_FECHA_COLUMN'),
       ],
   ],
   ```
2. **`config/database.php`** — en la conexión `'oracle'`, agregar `'options'` con timeout defensivo opcional:
   ```php
   'options' => [
       \PDO::ATTR_TIMEOUT => (int) env('ORACLE_DB_TIMEOUT', 10),
   ],
   ```
3. **`app/Models/Curso/Acta.php`** — añadir `'cur_codigo_oracle' => 'integer'` en `casts()` para consistencia estricta con `EstadoActaExterna::$curCodigoOracle`.

### 4.9. Contrato de integración con Fase D (`ActaEnvioService`)

Fase D consumirá Fase B exclusivamente a través de `OracleActaStatusService`:
1. Antes de validar ponderaciones y emitir/modificar el acta en Oracle, `ActaEnvioService::enviar()` invocará `$estado = $this->oracleActaStatusService->sincronizarEstadoExterno($curso, $actor);`.
2. Si `$estado->estaCerradaOficialmente()` es `true`: el curso ya quedó cerrado atómicamente (`FIRMADO_INTRANET` + `CERRADO`), por lo que Fase D registrará el intento fallido (`RECHAZADO_FIRMADA` en `curso.acta_envio` si corresponde) y lanzará `CursoCerradoException` (`HTTP 423`).
3. Si Oracle no responde: `OracleActaStatusService` lanzará `OracleActaUnavailableException`, que Fase D capturará para abortar el envío en modo fail-safe sin cerrar el curso ni enviar a ciegas.

---

## 5. Puntos Finos, Concurrencia, Idempotencia y Fallos Oracle

| # | Punto fino | Resolución técnica con evidencia del código real |
| :--- | :--- | :--- |
| **1** | **Conexión Oracle (`yajra/laravel-oci8`) y casing de columnas** | `OracleConnector` usa `PDO::CASE_LOWER` por defecto. `OracleActaExternaChecker` normaliza toda fila a claves en MAYÚSCULAS (`array_change_key_case(..., CASE_UPPER)`), evitando bugs silenciosos entre producción OCI8 y fakes/mocks en PHP. |
| **2** | **Resolución de `CBA_ID` / `CUR_CODIGO` y `id_componente NOT NULL`** | El código Oracle del componente vive en `curso.componente.intranet_cur_codigo`. Si `curso.acta` no existe, `OracleActaStatusService` crea la fila usando el componente `genera_acta = true` (con fallback `TipoComponente::getComponentePrincipal`). Si un curso anómalo no tiene componentes, omite crear `curso.acta` (evitando violar `NOT NULL` en `fk_acta_componente`) pero igualmente cierra `curso.curso` si Oracle reportó cierre oficial. |
| **3** | **Observer `Curso::booted()` y orden de escrituras** | `Acta` no usa `BloqueablePorCursoCerrado`, y se actualiza **antes** de invocar `$cursoLocked->cerrarPorFirmaExterna(...)` para disponer de `id_acta` al grabar `curso.acta_evento_log`. `cerrarPorFirmaExterna()` usa `static::whereKey(...)->update(...)`, por lo que nunca dispara falsamente `Curso::booted()` ni falla si sanea un estado parcialmente cerrado. |
| **4** | **Concurrencia (`lockForUpdate`) y prevención de locks largos** | La llamada a Oracle ocurre **fuera** de `DB::transaction()`. Dentro de la transacción PostgreSQL se adquieren los locks siempre en el mismo orden (`curso.curso` → `curso.acta`) para impedir deadlocks. Si dos requests simultáneos detectan firma externa, el segundo bloquea en `lockForUpdate()`, lee `CERRADO` + `FIRMADO_INTRANET`, obtiene `false` de `cerrarPorFirmaExterna()`, y no duplica `ActaEventoLog` ni `ActaFirmaExternaDetectada`. |
| **5** | **Idempotencia estricta y progresión posterior (firma → Registraduría)** | Si el curso ya está cerrado y vuelve a llamarse `sincronizarEstadoExterno()`: nunca reabre el curso, nunca lanza `CursoCerradoException`, no duplica `ACTA_FIRMADA_INTRANET` ni `ActaFirmaExternaDetectada`, y sí permite completar metadatos posteriores en `curso.acta` (p. ej. rellenar `fecha_envio_registraduria` y refrescar `cabecera_oracle_cache`). |
| **6** | **Estrategia Fail-Safe ante fallos/timeouts de Oracle** | Ante cualquier excepción de conectividad/timeout/driver en Oracle, `OracleActaExternaChecker` loguea el error y lanza `OracleActaUnavailableException` antes de abrir la transacción PG. Resultado: el curso **nunca** se cierra por error de red, `curso.acta` no queda con falsos timestamps y Fase D puede rechazar envíos sin operar a ciegas. |
| **7** | **Testing sin Oracle instalado ni alcanzable** | En Pest (`phpunit.xml`, PostgreSQL `utamed_1ra_fase`), nunca se abre la conexión `'oracle'`. Los feature tests bindean un fake tipado de `ActaExternaStatusChecker` en el container; los unit tests de `OracleActaExternaChecker` inyectan/mockean una conexión `ConnectionInterface` (`DB::shouldReceive('connection')`) para probar el SQL, normalización de casing, hook de Registraduría y manejo de excepciones sin extensión `oci8`. |

---

## 6. Plan de Implementación Paso a Paso

Ejecutar en la rama `feat/cierre-curso-preactas` en incrementos atómicos:

1. **Paso 1 — Contrato, DTO y Excepción:**
   - Crear `app/DTOs/Intranet/EstadoActaExterna.php`.
   - Crear `app/Contracts/Intranet/ActaExternaStatusChecker.php`.
   - Crear `app/Exceptions/Intranet/OracleActaUnavailableException.php`.
   - Agregar cast `'cur_codigo_oracle' => 'integer'` en `app/Models/Curso/Acta.php`.
   - *Commit sugerido:* `feat(actas): agregar contrato, DTO y excepcion de verificacion externa Oracle`

2. **Paso 2 — Checker concreto Oracle + Configuración + Provider:**
   - Agregar bloque `'intranet_actas'` en `config/services.php`, `PDO::ATTR_TIMEOUT` en `config/database.php` y variables comentadas en `.env.example`.
   - Crear `app/Services/Intranet/OracleActaExternaChecker.php` (resolución `CBA_ID`/`CUR_CODIGO`, normalización case-insensitive, hook Registraduría `'column'`/`'table'`, fail-safe `OracleActaUnavailableException`).
   - Registrar binding `ActaExternaStatusChecker::class => OracleActaExternaChecker::class` en `app/Providers/IntranetViewConnectionProvider.php`.
   - *Commit sugerido:* `feat(actas): implementar OracleActaExternaChecker y hook configurable de Registraduria`

3. **Paso 3 — Evento y Servicio Orquestador:**
   - Crear `app/Events/Curso/ActaFirmaExternaDetectada.php`.
   - Crear `app/Services/Intranet/OracleActaStatusService.php` (`consultarEstado`, `sincronizarEstadoExterno` con `lockForUpdate()`, `cerrarPorFirmaExterna()` y `DB::afterCommit`).
   - *Commit sugerido:* `feat(actas): implementar OracleActaStatusService y evento ActaFirmaExternaDetectada`

4. **Paso 4 — Suite de pruebas Pest 4:**
   - Crear `tests/Unit/Intranet/EstadoActaExternaTest.php`.
   - Crear `tests/Unit/Intranet/OracleActaExternaCheckerTest.php`.
   - Crear `tests/Feature/Curso/VerificacionExternaActaTest.php`.
   - Ejecutar la suite nueva y regresar sobre `CursoLockTest` para confirmar cero regresiones.
   - *Commit sugerido:* `test(actas): agregar pruebas unitarias y de integracion para verificacion externa Oracle`

---

## 7. Plan de Verificación y Matriz de Pruebas (Pest 4)

### Comandos de ejecución

```bash
php artisan test tests/Unit/Intranet/EstadoActaExternaTest.php
php artisan test tests/Unit/Intranet/OracleActaExternaCheckerTest.php
php artisan test tests/Feature/Curso/VerificacionExternaActaTest.php
php artisan test tests/Feature/Curso/CursoLockTest.php
```

### Matriz de casos de prueba

| Archivo | Caso de prueba | Qué verifica exactamente |
| :--- | :--- | :--- |
| `EstadoActaExternaTest` | `estaCerradaOficialmente` por cada combinación | `false/false => false`, `true/false => true`, `false/true => true`, `true/true => true`; `noEncontrada()` produce defaults consistentes. |
| `EstadoActaExternaTest` | `toCacheArray` normaliza fechas y strings Oracle | Trimea padding `CHAR`, serializa fechas a ISO-8601 y produce JSON-safe válido para `jsonb`. |
| `OracleActaExternaCheckerTest` | Sin `cba_id_oracle` ni `intranet_cur_codigo` | No toca `DB::connection('oracle')` y retorna `EstadoActaExterna::noEncontrada()`. |
| `OracleActaExternaCheckerTest` | Consulta por `CBA_ID` con columnas en minúsculas (`PDO::CASE_LOWER`) | Mapea `cba_id`, `cur_codigo`, `cba_fecha_cierre` -> `firmadaEnIntranet = true`, `fechaFirmaExterna != null`, `cabeceraRaw` en MAYÚSCULAS. |
| `OracleActaExternaCheckerTest` | Fallback por `CUR_CODIGO` desde `componente.intranet_cur_codigo` (`genera_acta = true`) | Cuando no hay `curso.acta` o `cba_id_oracle` es `null`, consulta por `CUR_CODIGO` priorizando filas con `CBA_FECHA_CIERRE IS NOT NULL`. |
| `OracleActaExternaCheckerTest` | Hook de Registraduría deshabilitado vs `'column'` vs `'table'` | Por defecto `enviadaARegistraduria = false`; con `strategy = 'column'` (fecha o flag) y `strategy = 'table'` detecta `enviadaARegistraduria = true` y parsea `fechaEnvioRegistraduria`. |
| `OracleActaExternaCheckerTest` | Fallo de conectividad / timeout Oracle | Ante `PDOException`/`QueryException`, loguea error y lanza `OracleActaUnavailableException` preservando `$idCurso`, `$cbaIdOracle`, `$curCodigoOracle` y `$previous`. |
| `VerificacionExternaActaTest` | Acta no encontrada o abierta en Oracle (`CBA_FECHA_CIERRE = null`) | Crea/actualiza `curso.acta` con `fecha_ultima_verificacion_externa`, `cabecera_oracle_cache`, backfill de `cba_id_oracle`/`cur_codigo_oracle`, **conserva `estado_acta` local** (p. ej. `ENVIADO`), mantiene curso `ABIERTO` y NO despacha `ActaFirmaExternaDetectada`. |
| `VerificacionExternaActaTest` | Detección de firma oficial (`CBA_FECHA_CIERRE != null`) | Transiciona atómicamente `curso.acta` (`FIRMADO_INTRANET`, `fecha_firma_externa`) y `curso.curso` (`CERRADO`, `FIRMADO_INTRANET`, `fecha_cierre`, `cerrado_por`), crea **1** `ActaEventoLog` (`ACTA_FIRMADA_INTRANET` con `id_acta` no nulo) y despacha **1** `ActaFirmaExternaDetectada` (`Event::fake([ActaFirmaExternaDetectada::class])`). |
| `VerificacionExternaActaTest` | Detección exclusiva por hook Registraduría (`firmada = false`, `enviadaARegistraduria = true`) | Cierra igualmente el curso (`FIRMADO_INTRANET` + `CERRADO`), guarda `fecha_envio_registraduria`, loguea el motivo correcto y despacha `ActaFirmaExternaDetectada`. |
| `VerificacionExternaActaTest` | Idempotencia en doble verificación y actualización posterior de Registraduría | Ejecutar `sincronizarEstadoExterno()` una segunda vez sobre el curso ya cerrado NO lanza `CursoCerradoException`, NO duplica `ActaEventoLog` (`count === 1`), NO vuelve a despachar `ActaFirmaExternaDetectada` (`assertDispatchedTimes(..., 1)`) y sí actualiza `fecha_envio_registraduria` + `cabecera_oracle_cache`. |
| `VerificacionExternaActaTest` | No reapertura si el curso ya estaba cerrado localmente | Si un curso ya es `CERRADO`/`FIRMADO_INTRANET` y el checker retorna abierto, permanece `CERRADO` y `FIRMADO_INTRANET`. |
| `VerificacionExternaActaTest` | Fallo fail-safe de Oracle durante `sincronizarEstadoExterno` | Cuando el fake lanza `OracleActaUnavailableException`, la excepción se propaga, el curso permanece `ABIERTO`, no se crea `ActaEventoLog` y no se despacha `ActaFirmaExternaDetectada`. |
| `VerificacionExternaActaTest` | Integración con candado `423` (`EnsureCursoAbierto`) y guard de dominio (`BloqueablePorCursoCerrado`) | Tras `sincronizarEstadoExterno()` con firma detectada: un `POST`/`POST JSON` de evaluación o creación de actividad como SuperAdmin responde **`423`** (`code: 'CURSO_CERRADO'`), una mutación directa en `IntegranteGrupo`/`Actividad`/`Curso` lanza `CursoCerradoException`, y un `GET` sigue respondiendo `200 OK`. |
| `VerificacionExternaActaTest` | Rollback no emite `ActaFirmaExternaDetectada` | Si una transacción externa que envuelve la sincronización hace rollback, `DB::afterCommit` descarta el evento (verificando semántica real de `afterCommit`). |
| `VerificacionExternaActaTest` | Resolución desde el IoC Container | `app(ActaExternaStatusChecker::class)` resuelve `OracleActaExternaChecker` y `app(OracleActaStatusService::class)` se autoinyecta sin configuración extra. |

---

## 8. Criterios de Aceptación (DoD) de la Fase B

- [ ] Existen y cumplen exactamente el Contrato Compartido entre Fases:
  - `App\DTOs\Intranet\EstadoActaExterna` (`readonly`, `estaCerradaOficialmente()`, `toCacheArray()`).
  - `App\Contracts\Intranet\ActaExternaStatusChecker` (`consultarEstado(Curso $curso, ?Acta $acta = null): EstadoActaExterna`).
  - `App\Services\Intranet\OracleActaExternaChecker` (consulta `REGISTRADURIA.REG_CAB_ACTA` por `CBA_ID` o `CUR_CODIGO` vía `componente.intranet_cur_codigo`, inmune a casing OCI8, con hook configurable para Registraduría).
  - `App\Services\Intranet\OracleActaStatusService` (`consultarEstado`, `sincronizarEstadoExterno` con consulta fuera de transacción y `lockForUpdate()` dentro de `DB::transaction`).
  - `App\Events\Curso\ActaFirmaExternaDetectada` (emitido vía `DB::afterCommit` solo en transición efectiva).
  - `App\Exceptions\Intranet\OracleActaUnavailableException` (estrategia fail-safe).
- [ ] `ActaExternaStatusChecker::class => OracleActaExternaChecker::class` queda registrado en `App\Providers\IntranetViewConnectionProvider`.
- [ ] `config/services.php` expone la configuración `intranet_actas` (conexión, tabla y hook de Registraduría deshabilitado por defecto) sin romper entornos existentes.
- [ ] `OracleActaStatusService::sincronizarEstadoExterno()` es estrictamente idempotente: no duplica `ActaEventoLog`, no duplica `ActaFirmaExternaDetectada`, no dispara falsamente `CursoCerradoException` y jamás reabre cursos cerrados.
- [ ] Ante cierre externo detectado, quedan activos de inmediato tanto `EnsureCursoAbierto` (`HTTP 423 Locked`) como `BloqueablePorCursoCerrado` (guard de dominio) incluso para SuperAdmin.
- [ ] Toda la suite Pest 4 de Fase B y `tests/Feature/Curso/CursoLockTest.php` pasan en verde contra PostgreSQL de testing sin requerir conexión Oracle activa.
- [ ] Ningún componente de Fase A, Fase C, Fase D ni el cron semanal postergado fue invadido ni modificado fuera del alcance.
