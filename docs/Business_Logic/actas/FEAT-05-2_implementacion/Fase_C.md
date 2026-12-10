# Plan de Implementación — Fase C: Reactividad en Cola y Disparadores (Pilar 3 de `FEAT-05.2`)

## 1. Ficha Técnica

| Campo | Detalle |
| :--- | :--- |
| **Tarjeta Trello** | `#224 · FEAT-05.2` (`5 pts` Fibonacci · P2 · Release R2) — `https://trello.com/c/PpTcKJQi` |
| **Fase / Pilar** | Fase C — Reactividad en cola y disparadores (Pilar 3: Pipeline Event-Based) |
| **Rama de trabajo** | `feat/cierre-curso-preactas` |
| **Documentos fuente** | `docs/Business_Logic/actas/FEAT-05-2.md`, `docs/Business_Logic/actas/contexto-llm/implementation_plan_cierre_curso_preactas.md`, `docs/Business_Logic/actas/contexto-llm/plan_implementacion.md`, `docs/Business_Logic/actas/actas.md` |
| **Depende de** | **Fase A** (`CalculoActaCursoService` y `ResultadoCalculoPreActa`) + base de `FEAT-05.1` ya implementada |
| **Independiente de** | **Fase B** (`OracleActaStatusService`, `ActaFirmaExternaDetectada`) y **Fase D** (`ActaEnvioService`, `ActaExternaWriter`) |
| **Entregables** | 5 Eventos en `app/Events/Curso/`, 1 Listener post-commit en `app/Listeners/Curso/`, 1 Job único en `app/Jobs/Curso/`, cableado en controladores y `Curso.php`, suite de tests Pest 4 |

---

## 2. Objetivo, Alcance y Límites Explícitos

### 2.1. Objetivo
Conectar todos los puntos de mutación académica del sistema (notas, relleno de notas mínimas `1.0`, asistencia, estructura evaluativa, inscripciones, componentes y Sección IX del syllabus) a un pipeline reactivo basado en eventos que recalcule la pre-acta del curso en segundo plano mediante la cola `database`, garantizando consistencia transaccional (`afterCommit`), colapso de ráfagas (`ShouldBeUniqueUntilProcessing`) e idempotencia estricta.

### 2.2. Separación Estricta: Auditoría Síncrona vs. Recálculo Asíncrono
- **Síncrono (dentro de la misma transacción del request — ya existente desde `FEAT-05.1`):**
  - Persistencia en `agenda.historial_nota` (`Curso::registrarCambioNota()`).
  - Persistencia de hitos en `curso.acta_evento_log` (`Curso::registrarEventoActa()`, incluido `RELLENO_NOTAS_MINIMAS`).
  - Garantía: aunque el worker de cola esté detenido o atrasado, nunca se pierde trazabilidad legal ni historial de notas.
- **Asíncrono (encolado tras el `COMMIT` raíz — alcance de esta Fase C):**
  - Invocación de `App\Services\Curso\CalculoActaCursoService::recalcularParaCurso()` sobre la cola `database` para refrescar `curso.inscripcion_curso`, anular/rehabilitar `EXAMEN`, actualizar `curso.acta.hash_preacta_actual` y transicionar `ENVIADO` <-> `DESACTUALIZADO`.
  - Emisión del evento de salida `PreActaRecalculada` cuando el recálculo produce cambios efectivos en un curso abierto.

### 2.3. Contrato Compartido con Otras Fases
- **Consume de Fase A:**
  - `App\Services\Curso\CalculoActaCursoService::recalcularParaCurso(Curso|int $curso, ?Usuario $actor = null): ResultadoCalculoPreActa`
  - `App\DTOs\Curso\ResultadoCalculoPreActa`: propiedades `$acta`, `$hashActual`, `$estadoAnterior` (`?EstadoActa`), `$estadoNuevo` (`EstadoActa`), `$totalInscritos`, `$incompletosCount`, `$aExamenSinNotaCount`, `$examenesAnulados`, `$examenesRehabilitados`, `$omitidoPorCursoCerrado`, `$cambioEstadoActa`, `$advertencias`. *(Al despachar `PreActaRecalculada`, convertir los enums a escalar vía `?->value` / `->value`.)*
- **Convive con Fase B (sin depender de ella):**
  - `App\Events\Curso\ActaFirmaExternaDetectada` es creado en Fase B y **NO** es escuchado por `RecalcularPreActaCursoListener` ni dispara recálculo de pre-acta.

### 2.4. Qué NO Entra en Fase C
- Motor de cálculo reglamentario ni cálculo de SHA-256 (`CalculoActaCursoService`, `ActaDigestBuilder` — Fase A).
- Consulta en vivo a Oracle `REG_CAB_ACTA`, `OracleActaStatusService`, ni `ActaFirmaExternaDetectada` (Fase B).
- `ActaEnvioService`, `ActaExternaWriter`, snapshots `curso.acta_envio` ni escritura en Oracle (Fase D).
- Cambios de interfaz/frontend (Inertia/Svelte), broadcasts en tiempo real (WebSockets/Reverb) ni cron semanal `actas:verificar-estado-externo`.
- Nuevas migraciones de BD (las tablas `jobs`, `failed_jobs`, `cache` y `cache_locks` ya existen).

---

## 3. Auditoría del Código Real del Repositorio

### 3.1. Infraestructura de Colas, Caché, Locks y Testing
1. **Versión del framework:** `Laravel Framework 12.56.0` (verificado con `php artisan --version`).
2. **Colas (`config/queue.php`):**
   - Conexión por defecto: `'default' => env('QUEUE_CONNECTION', 'database')` (línea 16). En `.env.example` (línea 53): `QUEUE_CONNECTION=database`.
   - Conexión `database` (líneas 37-44): tabla `jobs`, cola `default`, `retry_after => 90`, **`'after_commit' => false`** (línea 43).
   - Migración existente: `database/migrations/02_create_jobs_table.php` (crea `jobs`, `job_batches` y `failed_jobs`).
   - Implicancia: al estar `'after_commit' => false` a nivel global, la espera al `COMMIT` **debe** declararse explícitamente en los contratos del pipeline (`ShouldHandleEventsAfterCommit` / `ShouldQueueAfterCommit`).
3. **Caché y Locks (`config/cache.php`):**
   - Store por defecto: `'default' => env('CACHE_STORE', 'database')` (línea 18). En `.env.example` (línea 55): `CACHE_STORE=database`.
   - Store `database` (líneas 41-47): usa tablas `cache` y `cache_locks` (creadas en `database/migrations/03_create_cache_table.php`, líneas 14-24).
   - Store `array` (líneas 36-39): soporta atomic locks en memoria vía `ArrayLock` dentro del mismo proceso PHP.
4. **Entorno de pruebas (`phpunit.xml` y `tests/Feature/Curso/`):**
   - `CACHE_STORE=array` (línea 28) y `QUEUE_CONNECTION=sync` (línea 38).
   - Los tests de cursos (`tests/Feature/Curso/AuditoriaYRellenoNotasTest.php`, línea 36) usan `Illuminate\Foundation\Testing\DatabaseTransactions`.
   - `Illuminate\Foundation\Testing\DatabaseTransactionsManager` (líneas 49-63) compensa la transacción envolvente del test (`level === 1`): los callbacks `afterCommit` registrados dentro de una `DB::transaction()` (nivel 2+) se difieren hasta el commit de nivel 2 y se descartan si nivel 2 hace rollback.
5. **Estado actual de eventos/listeners/jobs:**
   - No existen actualmente los directorios `app/Events/`, `app/Listeners/` ni `app/Jobs/`.
   - `app/Providers/AppServiceProvider.php` no registra ningún evento ni listener.
   - `bootstrap/app.php` (líneas 33-62) utiliza la configuración estándar de Laravel 12 sin deshabilitar event discovery.

### 3.2. Verificación Crítica en `vendor/laravel/framework` (Laravel 12.56.0): `ShouldBeUniqueUntilProcessing` + `ShouldQueueAfterCommit`

Se inspeccionaron directamente las clases del framework instalado:
- `vendor/laravel/framework/src/Illuminate/Events/CallQueuedListener.php`
- `vendor/laravel/framework/src/Illuminate/Events/Dispatcher.php`
- `vendor/laravel/framework/src/Illuminate/Queue/Queue.php`
- `vendor/laravel/framework/src/Illuminate/Queue/SyncQueue.php`
- `vendor/laravel/framework/src/Illuminate/Queue/CallQueuedHandler.php`
- `vendor/laravel/framework/src/Illuminate/Bus/UniqueLock.php`
- `vendor/laravel/framework/src/Illuminate/Foundation/Bus/PendingDispatch.php`

#### Hallazgos comprobados en el código fuente de Laravel 12.56.0
1. **Soporte parcial en Listeners directos:** Laravel 12.56.0 sí añadió propiedades `shouldBeUnique`, `shouldBeUniqueUntilProcessing`, `uniqueId` y `uniqueFor` a `CallQueuedListener` (líneas 89-167), las propaga en `Events\Dispatcher::propagateListenerOptions()` (líneas 734-745), adquiere el `UniqueLock` en `Events\Dispatcher::queueHandler()` (líneas 657-660) y lo libera al iniciar ejecución en `CallQueuedHandler::dispatchThroughMiddleware()` (líneas 130-134, 225-238).
2. **Bug silencioso en Laravel 12.56.0 si se usa Listener directo (`ShouldQueueAfterCommit` + `ShouldBeUniqueUntilProcessing`):**
   - `Events\Dispatcher::queueHandler()` (líneas 657-660) adquiere `UniqueLock::acquire($job)` **inmediatamente**, es decir, **dentro** de la transacción de BD activa antes de llamar a `$connection->pushOn(...)`.
   - Luego `Queue::enqueueUsing()` (líneas 356-364) y `SyncQueue::push()` (líneas 96-104) intentan registrar un callback de liberación del lock en caso de `ROLLBACK` usando:
     ```php
     if ($job instanceof ShouldBeUnique) {
         $this->container->make('db.transactions')->addCallbackForRollback(
             function () use ($job) {
                 (new UniqueLock($this->container->make(Cache::class)))->release($job);
             }
         );
     }
     ```
   - **Problema:** `CallQueuedListener` (línea 12: `class CallQueuedListener implements ShouldQueue`) **NO implementa `ShouldBeUnique`** (solo posee una propiedad booleana `$shouldBeUnique = true`). En consecuencia, `$job instanceof ShouldBeUnique` evalúa siempre a **`false`** y **nunca registra el callback de rollback**.
   - **Efecto en producción/testing:** si una transacción de negocio despacha el evento y luego hace `ROLLBACK`, el job nunca entra en `jobs`, pero el lock en cache (`array`, `redis`, `file` o `database` con conexión separada) **queda retenido durante todo `$uniqueFor` segundos**, bloqueando silenciosamente recálculos reales posteriores del mismo curso.
3. **Problema adicional de adquirir el lock dentro de la transacción (`CACHE_STORE=database`):**
   - Si el lock se adquiere *antes* del `COMMIT` (como ocurre en el Listener directo o al despachar un Job único antes de salir de `DB::transaction`), el `INSERT INTO cache_locks` queda retenido por el lock transaccional de PostgreSQL mientras dura la transacción del request.
   - Además, `PendingDispatch` (línea 243) inyecta `laravel_unique_job_key` y `laravel_unique_job_cache_store` en `Context` (`InteractsWithUniqueJobs`) para poder liberar el lock ante `ModelNotFoundException`, algo que `Events\Dispatcher::queueHandler()` no realiza para `CallQueuedListener`.
4. **Inspección de `QueueFake` (`Illuminate\Support\Testing\Fakes\QueueFake.php`, líneas 478-499):**
   - `PendingDispatch::__destruct()` ejecuta `UniqueLock::acquire()` antes de delegar en `QueueFake::push()`, por lo que el coalescing de un Job dedicado es testeable tanto con `Queue::fake()` como con la cola `database` real.

#### Decisión Arquitectónica Definitiva
Separar en **dos piezas mínimas y limpias**:
1. **`App\Listeners\Curso\RecalcularPreActaCursoListener implements ShouldHandleEventsAfterCommit`** (síncrono, ligerísimo):
   - Al implementar `ShouldHandleEventsAfterCommit` (y **NO** `ShouldQueue`), `Events\Dispatcher::createClassCallable()` (líneas 538-541) y `createCallbackForListenerRunningAfterCommits()` (líneas 614-625) difieren **toda** la ejecución del listener hasta el `COMMIT` de la transacción raíz.
   - Si la transacción hace `ROLLBACK`, el listener nunca se ejecuta: **0 escrituras en `cache_locks`, 0 escrituras en `jobs`, 0 locks huérfanos bajo cualquier driver de caché**.
   - Cuando el `COMMIT` raíz concluye (`transactionLevel === 0`), el listener despacha `RecalcularPreActaCursoJob::dispatch($event->idCurso, $event->idActor)`.
2. **`App\Jobs\Curso\RecalcularPreActaCursoJob implements ShouldQueueAfterCommit, ShouldBeUniqueUntilProcessing`**:
   - Implementa directamente `ShouldBeUniqueUntilProcessing` (que extiende `ShouldBeUnique`), por lo que tanto `PendingDispatch` como `Queue::enqueueUsing` (`$job instanceof ShouldBeUnique === true`) y `CallQueuedHandler` respetan 100% su ciclo de vida, incluyendo rollback si alguien despacha el Job directamente desde dentro de una transacción.
   - Payload mínimo (solo `int $idCurso` y `?int $idActor`, sin serializar modelos Eloquent).
   - Clave única unificada para los 4 eventos: `uniqueId(): string => "preacta-curso-{$this->idCurso}"`, con clave interna `laravel_unique_job:{hash(RecalcularPreActaCursoJob)}:preacta-curso-{idCurso}`.

### 3.3. Verificación de Registro y Auto-Discovery en Laravel 12.56.0
Se inspeccionaron `vendor/laravel/framework/src/Illuminate/Foundation/Support/Providers/EventServiceProvider.php` (líneas 41, 57-64, 136-171), `DiscoverEvents.php` (líneas 80-88) y `Reflector.php` (línea 120):
- `EventServiceProvider::$shouldDiscoverEvents` está activo por defecto (`true`) y escanea `app/Listeners/` recursivamente.
- `DiscoverEvents::getListenerEvents()` detecta cualquier método público `handle*` o `__invoke` y utiliza `Reflector::getParameterClassNames()`, que **soporta union types de PHP 8**.
- **Riesgo de doble registro:** si `RecalcularPreActaCursoListener` vive en `app/Listeners/Curso/` con `handle(NotaCursoModificada|NotasMinimasRellenadas|AsistenciaCursoModificada|EstructuraEvaluativaModificada $event)` **Y ADEMÁS** se llama manualmente a `Event::listen(...)` en `AppServiceProvider::boot()`, Laravel registrará ambos (`RecalcularPreActaCursoListener@handle` por auto-discovery y `RecalcularPreActaCursoListener` por registro manual), ejecutando el listener **dos veces** por evento.
- **Regla adoptada:** aprovechar el **auto-discovery nativo de Laravel 12** en `app/Listeners/Curso/RecalcularPreActaCursoListener.php` con union type en `handle(...)`, **SIN** registrar `Event::listen(...)` duplicado en `AppServiceProvider::boot()`, y blindar la unicidad del registro con un test automatizado (`count(Event::getListeners(...)) === 1`) más `php artisan event:list`.

### 3.4. Hallazgos Clave en el Inventario Real de Controladores y Servicios
1. **`Admin\ComponenteController::update` (líneas 218-287) y `UpdateComponenteRequest` (líneas 17-23):** actualmente `update()` solo permite editar `id_tipo_componente` e `id_docente` (no expone aún `porcentaje_asistencia_obligatoria`, el cual se fija en `CursoService::create` o en `ComponenteController::store` con `Componente::ASISTENCIA_MINIMA_POR_DEFECTO = 70.0`). Sin embargo, cambiar `id_tipo_componente` (ej. Cátedra <-> Taller) **sí** altera el cruce con `SeccionIXContenido` y el fallback de asistencia (`0%` vs `70%`), y `toggleGeneraActa` (líneas 588-619) altera el componente oficial del acta y el examen. El filtrado en `update()` cubrirá cambios en `id_tipo_componente`, `porcentaje_asistencia_obligatoria` (defensivo ante futura extensión) y `genera_acta`, ignorando cambios exclusivos de `id_docente`.
2. **`Admin\ProgramaController` (Sección IX y creación de actividades desde syllabus):**
   - `CalculoActaCursoService` (Pilar 1) lee `SeccionIXContenido::tablaComponentes` (`ComponenteEvaluacion::porcentaje`) del programa vigente (`es_actual = true`) para obtener el peso de cada componente en `PP`.
   - `Admin\ProgramaController::store` (líneas 282-379) atiende tanto a Admin como a Docente (`POST docente/cursos/{curso}/programa` apunta a `Admin\ProgramaController::store`; `Administrativo\ProgramaController::store` está marcado `@deprecated` sin ruta). Además de crear una nueva versión con nueva Sección IX, invoca `createActividadesFromSyllabus()` (líneas 335-338, 1070-1147), que crea actividades con **`'visible' => true`** (línea 1128).
   - `Admin\ProgramaController::updateSeccion` (líneas 388-463) edita directamente una sección puntual (incluida `'IX'`).
   - `Admin\ProgramaController::replicar` (líneas 1280-1359) delega en `CursoService::copiarSyllabus()` (líneas 1043-1240), reemplazando el programa vigente del curso destino (incluida su Sección IX).
   - `Administrativo\ProgramaController::destroy` (líneas 393-418) elimina el programa vigente, haciendo caer al curso en el fallback de pesos normalizados.
   - **Conclusión sobre Punto Fino #4:** los cambios efectivos en Sección IX (y las actividades sumativas visibles creadas desde syllabus) **SÍ deben despachar `EstructuraEvaluativaModificada`**.
3. **`Docente\CopiaActividadesController::copiar` / `CopiaActividadesService::copiar` (línea 141) y `CursoService::replicarActividadesEntreCursos` (línea 1304):**
   - Todas las actividades copiadas llegan explícitamente con `'visible' => false`. Como `CalculoActaCursoService` ignora sumativas ocultas, copiar actividades **NO** debe disparar `EstructuraEvaluativaModificada` (el recálculo se disparará recién cuando el docente las haga visibles vía `toggleVisibilidad` o `update`).
4. **Mutaciones de grupos con nota en `DocenteActivityController`:**
   - `quitarEstudianteDeGrupo` (líneas 1558-1576) y `agregarEstudianteAGrupo` (líneas 1827-1886) pueden alterar la nota efectiva de un estudiante (`COALESCE(ig.nota_individual, aag.nota)`) si la actividad es `SUMATIVA`/`EXAMEN` visible y el grupo/integrante ya tenía nota. Deben cablearse con filtro estricto.
   - `eliminarGrupo` (línea 1526) ya rechaza grupos evaluados (`$grupoModel->yaFueEvaluado()`), por lo que no afecta notas.
5. **Reversión de sincronización de inscripciones (`IntranetService::revertirSincronizacion` / `Admin\CursoController::revertirSincronizacion`):**
   - `IntranetService::revertirSincronizacion()` (líneas 948-968) elimina `InscripcionCurso` creadas y revierte estados `INSCRITO` <-> `RETIRADO` directamente vía query builder (sin pasar por `InscripcionCursoController`). Debe cablearse `EstructuraEvaluativaModificada` cuando revierta al menos una inscripción.

---

## 4. Diseño Técnico Detallado

### 4.1. Los 5 Eventos de Dominio (`app/Events/Curso/`)

Todos los eventos se ubican en `App\Events\Curso`, utilizan únicamente el trait `Illuminate\Foundation\Events\Dispatchable` (sin `SerializesModels` porque solo transportan tipos primitivos `readonly`, lo que evita consultas implícitas al deserializar y mantiene payloads mínimos) y respetan exactamente el Contrato Compartido:

#### 1. `app/Events/Curso/NotaCursoModificada.php`
```php
<?php

namespace App\Events\Curso;

use Illuminate\Foundation\Events\Dispatchable;

final class NotaCursoModificada
{
    use Dispatchable;

    public function __construct(
        public readonly int $idCurso,
        public readonly int $idActividad,
        public readonly ?int $idEstudiante,
        public readonly ?int $idActor = null,
    ) {}
}
```
- **Semántica de `$idEstudiante`:** ID del estudiante afectado en ajustes individuales (`updateIntegrante` o grupo de 1 integrante); `null` cuando una evaluación o recálculo grupal afecta a múltiples integrantes del mismo grupo en una sola acción.

#### 2. `app/Events/Curso/NotasMinimasRellenadas.php`
```php
<?php

namespace App\Events\Curso;

use Illuminate\Foundation\Events\Dispatchable;

final class NotasMinimasRellenadas
{
    use Dispatchable;

    public function __construct(
        public readonly int $idCurso,
        public readonly ?int $idActor = null,
        public readonly bool $ejecutadoPorAdmin = false,
        public readonly int $totalRellenadas = 0,
    ) {}
}
```
- **Regla de emisión:** evento único de lote por ejecución de `Curso::rellenarNotasFaltantesConMinima()`, emitido **únicamente** cuando `$totalRellenadas > 0`.

#### 3. `app/Events/Curso/AsistenciaCursoModificada.php`
```php
<?php

namespace App\Events\Curso;

use Illuminate\Foundation\Events\Dispatchable;

final class AsistenciaCursoModificada
{
    use Dispatchable;

    public function __construct(
        public readonly int $idCurso,
        public readonly ?int $idClase = null,
        public readonly ?int $idActor = null,
    ) {}
}
```

#### 4. `app/Events/Curso/EstructuraEvaluativaModificada.php`
```php
<?php

namespace App\Events\Curso;

use Illuminate\Foundation\Events\Dispatchable;

final class EstructuraEvaluativaModificada
{
    use Dispatchable;

    public function __construct(
        public readonly int $idCurso,
        public readonly string $motivo,
        public readonly ?int $idActor = null,
    ) {}
}
```
- **Catálogo recomendado de valores para `$motivo`** (strings descriptivos constantes/consistentes para trazabilidad y debugging):
  - Actividades: `'ACTIVIDAD_CREADA'`, `'ACTIVIDAD_ACTUALIZADA'`, `'ACTIVIDAD_VISIBLE'`, `'ACTIVIDAD_OCULTA'`, `'ACTIVIDAD_ELIMINADA'`
  - Componentes: `'COMPONENTE_ACTUALIZADO'`, `'COMPONENTE_GENERA_ACTA'`, `'COMPONENTE_ELIMINADO'`
  - Inscripciones: `'INSCRIPCION_CREADA'`, `'INSCRIPCION_ACTUALIZADA'`, `'INSCRIPCION_ELIMINADA'`, `'INSCRIPCION_ESTADO_MODIFICADO'`, `'INSCRIPCION_MASIVA'`, `'INSCRIPCION_AUTOMATICA_INTRANET'`, `'INSCRIPCION_SINCRONIZADA_INTRANET'`, `'INSCRIPCION_SINCRONIZACION_REVERTIDA'`
  - Syllabus (Sección IX): `'SYLLABUS_SECCION_IX_ACTUALIZADA'`, `'SYLLABUS_REPLICADO'`, `'SYLLABUS_ELIMINADO'`

#### 5. `app/Events/Curso/PreActaRecalculada.php`
```php
<?php

namespace App\Events\Curso;

use Illuminate\Foundation\Events\Dispatchable;

final class PreActaRecalculada
{
    use Dispatchable;

    public function __construct(
        public readonly int $idCurso,
        public readonly ?string $hashPreacta,
        public readonly ?string $estadoAnterior,
        public readonly string $estadoNuevo,
        public readonly int $incompletosCount,
    ) {}
}
```
- **Regla de emisión:** evento de salida despachado por `RecalcularPreActaCursoJob` al concluir un recálculo efectivo (`! $resultado->omitidoPorCursoCerrado`). No tiene listeners de recálculo (evita ciclos infinitos). Queda disponible como punto de extensión para notificaciones futuras o broadcasting.

---

### 4.2. Pipeline Reactivo: `RecalcularPreActaCursoListener` + `RecalcularPreActaCursoJob`

#### Diagrama de Flujo Transaccional y de Concurrencia

```mermaid
flowchart LR
    T["Mutación en Controlador/Modelo<br/>(dentro de DB::transaction)"] --> A["Auditoría Síncrona<br/>historial_nota / acta_evento_log"]
    A --> E["Event::dispatch(<br/>Nota/NotasMinimas/Asistencia/Estructura)"]
    E --> D{"¿DB::transaction<br/>hace COMMIT?"}
    D -- "ROLLBACK" --> X["Descartado por<br/>DatabaseTransactionsManager<br/>(0 locks, 0 jobs)"]
    D -- "COMMIT raíz" --> L["RecalcularPreActaCursoListener<br/>(ShouldHandleEventsAfterCommit)"]
    L --> U{"UniqueLock::acquire<br/>key: preacta-curso-{idCurso}"}
    U -- "Ya existe job pendiente" --> C["Colapsado (Coalescing)<br/>No duplica fila en jobs"]
    U -- "Lock adquirido" --> Q["INSERT en tabla jobs<br/>(QUEUE_CONNECTION=database)"]
    Q --> W["Worker toma el Job<br/>(UntilProcessing libera lock)"]
    W --> S["CalculoActaCursoService::<br/>recalcularParaCurso(idCurso, actor)"]
    S --> O{"¿omitidoPorCursoCerrado?"}
    O -- "Sí" --> I["Retorna limpio (Idempotente)"]
    O -- "No" --> P["PreActaRecalculada::dispatch(...)"]
```

#### 1. `app/Listeners/Curso/RecalcularPreActaCursoListener.php`
```php
<?php

namespace App\Listeners\Curso;

use App\Events\Curso\AsistenciaCursoModificada;
use App\Events\Curso\EstructuraEvaluativaModificada;
use App\Events\Curso\NotaCursoModificada;
use App\Events\Curso\NotasMinimasRellenadas;
use App\Jobs\Curso\RecalcularPreActaCursoJob;
use Illuminate\Contracts\Events\ShouldHandleEventsAfterCommit;

class RecalcularPreActaCursoListener implements ShouldHandleEventsAfterCommit
{
    public function handle(
        NotaCursoModificada|NotasMinimasRellenadas|AsistenciaCursoModificada|EstructuraEvaluativaModificada $event
    ): void {
        RecalcularPreActaCursoJob::dispatch($event->idCurso, $event->idActor);
    }
}
```
- **Por qué NO implementa `ShouldQueue`:** el trabajo real lo ejecuta `RecalcularPreActaCursoJob` en la cola `database`. El listener solo despacha el Job después del `COMMIT` raíz, eliminando el bug de `CallQueuedListener` en rollback (sección 3.2) y evitando insertar `cache_locks` dentro de transacciones de negocio.
- **Auto-discovery:** Laravel 12 descubre automáticamente `App\Listeners\Curso\RecalcularPreActaCursoListener@handle` para las 4 clases del union type. **No** agregar `Event::listen(...)` en `AppServiceProvider::boot()`.

#### 2. `app/Jobs/Curso/RecalcularPreActaCursoJob.php`
```php
<?php

namespace App\Jobs\Curso;

use App\Events\Curso\PreActaRecalculada;
use App\Models\Curso\Curso;
use App\Models\Usuario\Usuario;
use App\Services\Curso\CalculoActaCursoService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Throwable;

class RecalcularPreActaCursoJob implements ShouldQueueAfterCommit, ShouldBeUniqueUntilProcessing
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /**
     * Tiempo máximo de vigencia del lock de unicidad en segundos.
     * Superior a `retry_after` (90s en config/queue.php) para evitar
     * expiración prematura bajo carga moderada, acotado para autorrecuperación
     * si un proceso cae antes de encolar.
     */
    public int $uniqueFor = 120;

    /**
     * Reintentos ante fallos transitorios (ej. deadlock o timeout momentáneo de BD).
     */
    public int $tries = 3;

    /**
     * Tiempo máximo de ejecución del cálculo de un curso en el worker.
     */
    public int $timeout = 60;

    /**
     * @var array<int, int>
     */
    public array $backoff = [5, 15, 30];

    public function __construct(
        public readonly int $idCurso,
        public readonly ?int $idActor = null,
    ) {}

    public function uniqueId(): string
    {
        return "preacta-curso-{$this->idCurso}";
    }

    public function handle(CalculoActaCursoService $calculoService): void
    {
        $curso = Curso::find($this->idCurso);
        if (! $curso) {
            return;
        }

        // Cortocircuito defensivo (además de la verificación interna en CalculoActaCursoService)
        if ($curso->estaCerrado()) {
            return;
        }

        $actor = $this->idActor ? Usuario::find($this->idActor) : null;

        $resultado = $calculoService->recalcularParaCurso($curso, $actor);

        if ($resultado->omitidoPorCursoCerrado) {
            return;
        }

        PreActaRecalculada::dispatch(
            idCurso: $this->idCurso,
            hashPreacta: $resultado->hashActual,
            estadoAnterior: $resultado->estadoAnterior?->value,
            estadoNuevo: $resultado->estadoNuevo->value,
            incompletosCount: $resultado->incompletosCount,
        );
    }

    public function failed(Throwable $exception): void
    {
        Log::error('[PreActa] Falló el recálculo asíncrono de pre-acta', [
            'id_curso'  => $this->idCurso,
            'id_actor'  => $this->idActor,
            'exception' => $exception::class,
            'message'   => $exception->getMessage(),
        ]);
    }
}
```
- **Notas de diseño del Job:**
  - `ShouldQueueAfterCommit` actúa como cinturón de seguridad si cualquier código futuro invoca `RecalcularPreActaCursoJob::dispatch(...)` directamente desde dentro de una `DB::transaction()`.
  - `Curso::find($this->idCurso)` (en lugar de `findOrFail`) ignora limpiamente cursos eliminados (`soft delete`) entre el encolado y la ejecución sin contaminar `failed_jobs`.
  - No utiliza `SerializesModels` porque solo guarda enteros primitivos (`$idCurso`, `$idActor`).
  - La verificación `$curso->estaCerrado()` y el chequeo `! $resultado->omitidoPorCursoCerrado` garantizan idempotencia doble: si el curso se cerró entre el `dispatch` y el procesamiento del worker, el job termina con éxito sin mutar datos ni emitir `PreActaRecalculada`.

---

### 4.3. Mapa Detallado de Cableado (Archivo por Archivo y Método por Método)

#### A. `app/Http/Controllers/Docente/DocenteActivityController.php`

| Método (líneas reales) | Evento a despachar | Ubicación exacta | Condición estricta de filtrado |
| :--- | :--- | :--- | :--- |
| `storeEvaluacion` (L2342-2499) | `NotaCursoModificada` | Dentro de `DB::transaction` (L2418-2490), después del `foreach` de integrantes (L2474) y antes del `return` (L2487) | Solo si `$esSumativa && isset($validated['nota'])` (`SUMATIVA` o `EXAMEN`; ignora `FORMATIVA`). Capturar `$miembros = IntegranteGrupo::where('id_actividad_asignada_grupo', $grupo)->get()` y `$huboCambioNota` (true si cambió `$grupoModel->nota` o al menos un `$curso->registrarCambioNota(...) !== null`). Si `$huboCambioNota`, despachar **1 evento** con `$idEstudiante = $miembros->count() === 1 ? $miembros->first()->id_estudiante : null`. |
| `updateIntegrante` (L1603-1658) | `NotaCursoModificada` | Dentro de `DB::transaction` (L1626-1646), después de `$curso->registrarCambioNota(...)` (L1645) | Solo si `$actividad->esEvaluacionNumerica()` **y** el cambio de nota fue efectivo (`$notaAnterior !== $notaIndividual`, verificable comparando valores redondeados a 2 decimales o usando el retorno `$historial = $curso->registrarCambioNota(...)` cuando `round($notaAnterior, 2) !== round($notaIndividual, 2)`). Pasa `$asignado->id_estudiante`. Nota: ajustar décimas en una actividad sin nota grupal (`notaIndividual === null` antes y después) no altera la pre-acta y no dispara recálculo. |
| `recalcularNotasIndividuales` (L1667-1703) | `NotaCursoModificada` | Dentro de `DB::transaction` (L1677-1700), al finalizar el `foreach` | Solo si `$actividad->esEvaluacionNumerica()` **y** al menos un miembro cambió su `nota_individual` (`$huboCambio === true`). Emite 1 evento para el grupo (`$idEstudiante = $miembros->count() === 1 ? $miembros->first()->id_estudiante : null`). |
| `store` (L382-456) | `EstructuraEvaluativaModificada` (`'ACTIVIDAD_CREADA'`) | Después de `Actividad::create` y `asegurarGruposDelCurso` (L436), antes de `Log::info` (L438). Envolver creación + grupos + dispatch en `DB::transaction` (opcional recomendado) | Solo si `$actividad->esEvaluacionNumerica() && (bool) $actividad->visible`. Si nace `FORMATIVA` u oculta (`visible = false`), **NO** dispara. |
| `update` (L461-582) | `EstructuraEvaluativaModificada` (`'ACTIVIDAD_ACTUALIZADA'`) | Dentro de `DB::transaction` (L559-572), tras `$actividad->update($validated)` y `asegurarGruposDelCurso` (L571) | Capturar **antes** del update: `$eraNumerica = $actividad->esEvaluacionNumerica()`, `$eraVisible = (bool) $actividad->visible`, `$ponderacionPrevia = (int) $actividad->ponderacion`, `$componentePrevio = (int) $actividad->id_componente`. Después del update, evaluar `$esNumerica = $actividad->esEvaluacionNumerica()`, `$esVisible = (bool) $actividad->visible`. Disparar **solo si**: `($eraNumerica && $eraVisible) || ($esNumerica && $esVisible)` **Y** cambió al menos uno de: `tipo_actividad` (entre numérica y formativa), `visible`, `ponderacion`, `id_componente`. Cambios cosméticos (`nombre`, `fecha_limite`, `exigencia`, `id_unidad`, `nro_dias_adicionales_para_bloqueo`) o ediciones de `FORMATIVA` / actividades que permanecen ocultas **NO** disparan. |
| `toggleVisibilidad` (L618-654) | `EstructuraEvaluativaModificada` (`'ACTIVIDAD_VISIBLE'` / `'ACTIVIDAD_OCULTA'`) | Dentro de `DB::transaction` (L632-638), después de `asegurarGruposDelCurso` (L637) | Solo si `$actividad->esEvaluacionNumerica()`. Ignora `FORMATIVA`. |
| `destroy` (L709-731) / `eliminarConDependencias` (L746-790) | `EstructuraEvaluativaModificada` (`'ACTIVIDAD_ELIMINADA'`) | Dentro de `DB::transaction` en `eliminarConDependencias()` (L752-789) o en `destroy()` justo después de `$this->eliminarConDependencias($actividad)` (L722) | Capturar **antes** de eliminar: `$afectaPreActa = $actividad->esEvaluacionNumerica() && (bool) $actividad->visible`. Disparar solo si `$afectaPreActa === true`. |
| `quitarEstudianteDeGrupo` (L1558-1576) | `NotaCursoModificada` | Tras `$integrante->delete()` (L1573), envolviendo en `DB::transaction` | Solo si `$actividad->esEvaluacionNumerica() && (bool) $actividad->visible` **y** el alumno tenía nota efectiva (`$integrante->nota_individual !== null || $grupoModel->nota !== null`). Pasa `$estudiante`. |
| `agregarEstudianteAGrupo` (L1827-1886) | `NotaCursoModificada` | Tras `IntegranteGrupo::create(...)` (L1878) | Solo si `$actividad->esEvaluacionNumerica() && (bool) $actividad->visible` **y** `$actividadGrupo->nota !== null` (el alumno recién agregado hereda nota vía `COALESCE(ig.nota_individual, aag.nota)`). Pasa `(int) $validated['id_estudiante']`. |
| `updateHolgura` (L661), `eliminarGrupo` (L1515), `updateGrupo` (L1712), `crearGrupo` (L1736), `copiarGruposDeActividad` (L1971), `copiarGruposAOtras` (L2025), `enviarFeedback` (L2504) | **Ninguno** | N/A | No alteran notas efectivas ni estructura de cálculo (`eliminarGrupo` ya bloquea grupos con evaluación en L1526; copiar grupos no copia notas). |

#### B. `app/Models/Curso/Curso.php`

| Método (líneas reales) | Evento a despachar | Ubicación exacta | Condición estricta de filtrado |
| :--- | :--- | :--- | :--- |
| `rellenarNotasFaltantesConMinima` (L373-530) | `NotasMinimasRellenadas` | Dentro de `DB::transaction` (L377-529), dentro del bloque `if ($totalRellenadas > 0)` (L509-520), inmediatamente después de `$this->registrarEventoActa(...)` (L519) | **Solo si `$totalRellenadas > 0`**. Emite un único evento de lote: `NotasMinimasRellenadas::dispatch($this->id_curso, $actor->id_usuario, $ejecutadoPorAdmin, $totalRellenadas)`. Si `$totalRellenadas === 0`, no emite evento (idempotencia). |

#### C. `app/Http/Controllers/Docente/AsistenciaController.php`

| Método (líneas reales) | Evento a despachar | Ubicación exacta | Condición estricta de filtrado |
| :--- | :--- | :--- | :--- |
| `store` (L169-203) | `AsistenciaCursoModificada` | Dentro de `DB::transaction` (L189-200), después de `$this->insertarFilas(...)` (L199) | Siempre que se cree la clase (pasa `$curso->id_curso`, `$clase->id_clase`, `Auth::id()`). |
| `update` (L210-270) | `AsistenciaCursoModificada` | Dentro de `DB::transaction` (L234-267), después del `upsert` en `curso.asistencia` (L266) | Siempre que se actualice la sesión/marcas (pasa `$curso->id_curso`, `$clase->id_clase`, `Auth::id()`). |
| `destroy` (L277-287) | `AsistenciaCursoModificada` | Capturar `$idClase = $clase->id_clase`, envolver `$clase->delete()` (L284) y el `dispatch` en `DB::transaction` | Siempre que se elimine una sesión de clase (altera el denominador `total_clases` del componente). Pasa `$curso->id_curso`, `$idClase`, `Auth::id()`. |

#### D. `app/Http/Controllers/Admin/ComponenteController.php`

| Método (líneas reales) | Evento a despachar | Ubicación exacta | Condición estricta de filtrado |
| :--- | :--- | :--- | :--- |
| `toggleGeneraActa` (L588-619) | `EstructuraEvaluativaModificada` (`'COMPONENTE_GENERA_ACTA'`) | Envolver `$componente->update(...)` + `asegurarExamenParaComponente(...)` (L607-611) en `DB::transaction` y despachar dentro | Capturar `$anterior = (bool) $componente->genera_acta`. Disparar **solo si** `$anterior !== (bool) $validated['genera_acta']`. |
| `update` (L218-287) | `EstructuraEvaluativaModificada` (`'COMPONENTE_ACTUALIZADO'`) | Tras `$componente->update(...)` (L231), dentro de una `DB::transaction` que cubra los cambios del componente | Capturar antes del update: `$tipoAnterior = (int) $componente->id_tipo_componente`, `$asistAnterior = $componente->porcentaje_asistencia_obligatoria`, `$generaActaAnterior = (bool) $componente->genera_acta`. Disparar **solo si** cambió `id_tipo_componente`, `porcentaje_asistencia_obligatoria` o `genera_acta`. Si solo cambia `id_docente`, **NO** disparar. |
| `destroy` (L298-370) | `EstructuraEvaluativaModificada` (`'COMPONENTE_ELIMINADO'`) | Dentro de `DB::transaction` (L321-358), tras `asegurarExamenesParaCurso($curso)` (L346) | Solo si `$eraGeneraActa` (`(bool) $componente->genera_acta === true`), porque `motivoParaNoEliminar()` (L56-86) ya impide borrar componentes con actividades, clases o asistencia, pero eliminar un componente `genera_acta` reasigna el componente oficial del acta. |
| `store` (L131), `addDocente` (L376), `removeDocente` (L430), `setTitular` (L489), `setTitularByDt` (L564) | **Ninguno** | N/A | `store` crea un componente vacío con `genera_acta = false` (sin sumativas ni clases); los otros 4 solo alteran asignación docente. |

#### E. `app/Http/Controllers/Admin/InscripcionCursoController.php` y `app/Http/Controllers/Admin/CursoController.php`

> **Criterio de ubicación:** se cablea en el **borde de los endpoints de `InscripcionCursoController`** (y en `CursoController::revertirSincronizacion`) en lugar de dentro de `InscripcionCursoService::create()` / `reEnroll()` / `marcarRetirada()`, para evitar emitir `N` eventos individuales durante cargas masivas (`storeBulk`, `inscripcionAutomatica`, `sincronizarInscripciones`) y emitir **1 único evento de lote por operación**.

| Archivo / Método (líneas reales) | Evento a despachar | Ubicación exacta | Condición estricta de filtrado |
| :--- | :--- | :--- | :--- |
| `Admin\InscripcionCursoController::store` (L262-282) | `EstructuraEvaluativaModificada` (`'INSCRIPCION_CREADA'`) | Inmediatamente después de `$this->inscripcionService->create($validated)` (L271) | Siempre que `create()` tenga éxito (pasa `(int) $validated['id_curso']`, `Auth::id()`). |
| `Admin\InscripcionCursoController::update` (L325-344) | `EstructuraEvaluativaModificada` (`'INSCRIPCION_ACTUALIZADA'`) | Después de `$this->inscripcionService->update($inscripcionCurso, $validated)` (L333) | Capturar `$estadoAnterior = $inscripcionCurso->estado_inscripcion` antes del update. Disparar **solo si** cambió `estado_inscripcion` (p. ej. `INSCRITO` <-> `RETIRADO` / `ANULADO` / `SUSPENDIDO`). |
| `Admin\InscripcionCursoController::destroy` (L349-367) | `EstructuraEvaluativaModificada` (`'INSCRIPCION_ELIMINADA'`) | Después de `$this->inscripcionService->delete($inscripcionCurso)` (L355) | Capturar `$idCurso = (int) $inscripcionCurso->id_curso` antes de `delete()`. Disparar siempre que `delete()` retorne `true`. |
| `Admin\InscripcionCursoController::updateEstado` (L373-387) | `EstructuraEvaluativaModificada` (`'INSCRIPCION_ESTADO_MODIFICADO'`) | Después de `$inscripcionCurso->update(...)` (L381) | Capturar `$estadoAnterior = $inscripcionCurso->estado_inscripcion`. Disparar **solo si** `$estadoAnterior !== $validated['estado_inscripcion']`. |
| `Admin\InscripcionCursoController::storeBulk` (L393-465) | `EstructuraEvaluativaModificada` (`'INSCRIPCION_MASIVA'`) | Después del `foreach` (L458), antes de `return response()->json(...)` (L460) | **Solo si `count($created) > 0`**. Emite 1 único evento para `(int) $validated['id_curso']`. |
| `Admin\InscripcionCursoController::inscripcionAutomatica` (L599-650) | `EstructuraEvaluativaModificada` (`'INSCRIPCION_AUTOMATICA_INTRANET'`) | Después de `$intranetService->inscribirAutomaticamente($curso)` (L615) | **Solo si `$resultado->inscritos_exitosamente > 0 || count($resultado->inscripciones_creadas) > 0`**. Emite 1 único evento para `$curso->id_curso`. |
| `Admin\InscripcionCursoController::sincronizarInscripciones` (L664-731) | `EstructuraEvaluativaModificada` (`'INSCRIPCION_SINCRONIZADA_INTRANET'`) | Después de `$intranetService->sincronizarInscripciones($curso)` (L680) | **Solo si `$resultado->inscritos_exitosamente > 0 || count($resultado->reactivados) > 0 || count($resultado->retirados) > 0`**. Emite 1 único evento para `$curso->id_curso`. |
| `Admin\CursoController::revertirSincronizacion` (L668-708) | `EstructuraEvaluativaModificada` (`'INSCRIPCION_SINCRONIZACION_REVERTIDA'`) | Después de `$intranetService->revertirSincronizacion(...)` | **Solo si `$resultado->inscripciones_eliminadas > 0 || $resultado->inscripciones_restauradas > 0`** (cubre el rollback de roster ejecutado en `IntranetService::revertirSincronizacion` L948-968). |

#### F. Syllabus / Sección IX (`Admin\ProgramaController` y `Administrativo\ProgramaController`)

| Archivo / Método (líneas reales) | Evento a despachar | Ubicación exacta | Condición estricta de filtrado |
| :--- | :--- | :--- | :--- |
| `Admin\ProgramaController::store` (L282-379) | `EstructuraEvaluativaModificada` (`'SYLLABUS_SECCION_IX_ACTUALIZADA'`) | Después de `ProgramaService::generateProgramaWithSyllabus(...)` (L328) y `createActividadesFromSyllabus(...)` (L338) | Capturar `$seccionIXPrevia = Programa::where('id_curso', $curso->id_curso)->where('es_actual', true)->first()?->data_syllabus['secciones']['IX'] ?? null` **antes** de generar la nueva versión (L319). Comparar con `$seccionIXNueva = $programa->data_syllabus['secciones']['IX'] ?? null` usando `$this->mismoContenido($seccionIXPrevia, $seccionIXNueva)` (L908). Disparar **solo si** cambió Sección IX **O** si `createActividadesFromSyllabus()` creó al menos una actividad `SUMATIVA` (retornar `int $sumativasCreadas` desde `createActividadesFromSyllabus`). |
| `Admin\ProgramaController::updateSeccion` (L388-463) | `EstructuraEvaluativaModificada` (`'SYLLABUS_SECCION_IX_ACTUALIZADA'`) | Después de `ProgramaService::updateSeccion(...)` (L427) | **Solo si `$seccionId === 'IX'`** y `! $this->mismoContenido($seccionIXPrevia, $programa->data_syllabus['secciones']['IX'] ?? null)`. Ediciones en secciones `I` a `VIII` **NO** disparan. |
| `Admin\ProgramaController::replicar` (L1280-1359) | `EstructuraEvaluativaModificada` (`'SYLLABUS_REPLICADO'`) | Dentro de `DB::transaction` (L1318-1344) por cada `$destino` replicado (o tras el commit) | Solo por cada `$destino` replicado exitosamente cuya Sección IX efectiva haya cambiado (o aparecido por primera vez) respecto de su programa previo. |
| `Administrativo\ProgramaController::destroy` (L393-418) | `EstructuraEvaluativaModificada` (`'SYLLABUS_ELIMINADO'`) | Después de `$programa->delete()` (L414) | Solo si el programa eliminado tenía contenido en Sección IX (`! empty($programa->data_syllabus['secciones']['IX']['contenido']['tabla_componentes'])`). |
| `Admin\ProgramaController`: `approve`, `reject`, `updateDeadlines`, `instantiar`; `Administrativo\ProgramaController`: `approve`, `reject`, `completarBasico`, `enviarParaRevision` | **Ninguno** | N/A | Solo cambian estado de revisión, plazos o crean un borrador vacío sin tabla de pesos. |

#### G. Otros Mutadores Auditados (Explícitamente Descartados)

| Archivo / Método (líneas reales) | ¿Dispara Evento? | Justificación Técnica |
| :--- | :---: | :--- |
| `Docente\CopiaActividadesController::copiar` (L47-99) / `CopiaActividadesService::copiar` (L106-179) | **No** | Línea 141 fija explícitamente `'visible' => false`. Las actividades ocultas no participan en `CalculoActaCursoService`; el evento se disparará recién al publicarlas (`toggleVisibilidad` / `update`). |
| `CursoService::create` / `CursoService::copiar` (L251-425) | **No** | Crean un curso nuevo con `0` alumnos inscritos. |
| `CursoService::update` (L437-491) | **No** | Solo modifica metadatos del curso (`cod_curso`, `nombre`, `fecha_inicio`, `id_docente_titular`). |

---

## 5. Puntos Finos, Ráfagas, Rollback, Fallos e Idempotencia

### 5.1. Manejo de Ráfagas (*Coalescing* Real con `ShouldBeUniqueUntilProcessing`)
- **Escenario A (ráfaga en reposo):** el docente guarda 40 notas consecutivas en pocos segundos.
  1. El evento #1 (tras su `COMMIT`) invoca a `RecalcularPreActaCursoListener`, que despacha `RecalcularPreActaCursoJob($idCurso)`. `PendingDispatch` adquiere el lock `laravel_unique_job:{hash}:preacta-curso-{$idCurso}` en `cache_locks` (TTL `120s`) e inserta 1 fila en `jobs`.
  2. Los eventos #2..#40 intentan adquirir el mismo lock, reciben `false` y se descartan silenciosamente (sin insertar filas duplicadas en `jobs`).
  3. El worker toma el único job pendiente y ejecuta `CalculoActaCursoService::recalcularParaCurso($idCurso)` sobre el estado completo y más reciente de las 40 notas en PostgreSQL.
- **Escenario B (nota llega durante el procesamiento):**
  1. Cuando el worker inicia el procesamiento del job #1, `CallQueuedHandler::dispatchThroughMiddleware()` (líneas 130-134) libera el lock **antes** de ejecutar `handle()` (semántica `UntilProcessing`).
  2. Si el evento #41 hace `COMMIT` mientras `handle()` aún corre, adquiere un nuevo lock y encola **exactamente 1 job adicional** (#2).
  3. Cualquier evento #42..#50 durante esa misma ventana vuelve a colapsar en el job #2.
  4. Al terminar el job #1, el job #2 corre y deja la pre-acta 100% convergente con el último estado persistido.
- **Escenario C (múltiples cursos en paralelo):** cada curso usa su propio `uniqueId()` (`preacta-curso-{$idCurso}`), por lo que el curso A nunca bloquea el encolado del curso B.

### 5.2. Transacciones Anidadas y Garantía de Rollback
- En transacciones anidadas (`DB::transaction` nivel 1 -> `DB::transaction` nivel 2):
  - `DatabaseTransactionsManager::commit()` (líneas 75-78) solo invoca los callbacks de `ShouldHandleEventsAfterCommit` cuando `$newTransactionLevel === 0` (en producción) o `$newTransactionLevel === 1` (en tests con `DatabaseTransactions`).
  - Si falla la transacción interna (savepoint rollback) o la externa (root rollback), `DatabaseTransactionsManager::rollback()` (líneas 128-176) descarta todos los callbacks asociados al nivel revertido.
  - Resultado: **nunca** se adquiere un `UniqueLock` ni se encola un `RecalcularPreActaCursoJob` por cambios que no fueron confirmados en PostgreSQL.

### 5.3. Consistencia del Cache Store y Operación del Worker
- **Producción / Local:** `QUEUE_CONNECTION=database` y `CACHE_STORE=database` (ambos respaldados en PostgreSQL mediante `jobs` y `cache_locks`).
- **Relación de tiempos:** `$timeout = 60` < `retry_after = 90` (`config/queue.php` L42) < `$uniqueFor = 120`.
  - Si un worker se queda ejecutando, `timeout = 60` corta antes de que `retry_after = 90` lo entregue a un segundo worker.
  - Si un job nunca es procesado por caída prolongada del worker, a los `120s` el lock expira y cualquier nuevo cambio podrá volver a encolar.
- **Reintentos y fallos:**
  - `$tries = 3` con `$backoff = [5, 15, 30]` segundos tolera contención momentánea (`lockForUpdate()` o deadlocks transitorios).
  - Si agota reintentos, Laravel persiste el fallo en `failed_jobs` e invoca `RecalcularPreActaCursoJob::failed()` dejando traza estructurada en logs. Como `UntilProcessing` ya liberó el lock al comenzar el primer intento, el fallo de un intento no bloquea futuros recálculos del curso.
- **Comando de worker esperado:** `php artisan queue:work database --tries=3 --timeout=60` (documentar como requisito operativo; la auditoría de notas no depende del worker).

### 5.4. Idempotencia y Concurrencia con Curso Cerrado
- Si el curso transiciona a `CERRADO` / `FIRMADO_INTRANET` (Fase B) mientras un `RecalcularPreActaCursoJob` esperaba en la tabla `jobs`:
  1. Al ejecutarse `handle()`, `$curso->estaCerrado()` retorna `true` y sale inmediatamente.
  2. Incluso si el cierre ocurre milisegundos después (condición de carrera), `CalculoActaCursoService::recalcularParaCurso()` toma `lockForUpdate()` sobre el curso y devuelve `ResultadoCalculoPreActa(..., omitidoPorCursoCerrado: true)`.
  3. El Job **no** lanza `CursoCerradoException`, **no** reintenta, **no** entra en `failed_jobs` y **no** despacha `PreActaRecalculada`.

---

## 6. Plan de Implementación Paso a Paso (Orden Atómico y Commits Sugeridos)

1. **Paso 1 — Eventos de dominio (`app/Events/Curso/`):**
   - Crear los 5 eventos: `NotaCursoModificada`, `NotasMinimasRellenadas`, `AsistenciaCursoModificada`, `EstructuraEvaluativaModificada`, `PreActaRecalculada`.
   - Commit sugerido: `feat(actas): define domain events for pre-acta reactive pipeline`

2. **Paso 2 — Listener post-commit y Job único (`app/Listeners/Curso/` + `app/Jobs/Curso/`):**
   - Crear `RecalcularPreActaCursoListener` (`ShouldHandleEventsAfterCommit`) y `RecalcularPreActaCursoJob` (`ShouldQueueAfterCommit`, `ShouldBeUniqueUntilProcessing`).
   - Verificar con `php artisan event:list` que cada uno de los 4 eventos disparadores tiene exactamente 1 listener (`RecalcularPreActaCursoListener@handle`) y que `PreActaRecalculada` tiene 0.
   - Commit sugerido: `feat(actas): add after-commit listener and unique queued job for pre-acta recalculation`

3. **Paso 3 — Cableado de disparadores en controladores y modelo `Curso`:**
   - Cablear `DocenteActivityController` (`storeEvaluacion`, `updateIntegrante`, `recalcularNotasIndividuales`, `store`, `update`, `toggleVisibilidad`, `destroy`, `quitarEstudianteDeGrupo`, `agregarEstudianteAGrupo`).
   - Cablear `Curso::rellenarNotasFaltantesConMinima()`.
   - Cablear `AsistenciaController` (`store`, `update`, `destroy`).
   - Cablear `Admin\ComponenteController` (`toggleGeneraActa`, `update`, `destroy`).
   - Cablear `Admin\InscripcionCursoController` (`store`, `update`, `destroy`, `updateEstado`, `storeBulk`, `inscripcionAutomatica`, `sincronizarInscripciones`) y `Admin\CursoController::revertirSincronizacion`.
   - Cablear `Admin\ProgramaController` (`store`, `updateSeccion`, `replicar`) y `Administrativo\ProgramaController::destroy`.
   - Commit sugerido: `feat(actas): wire pre-acta domain events across controllers and Curso model`

4. **Paso 4 — Suite de pruebas Pest 4 y verificación de regresión:**
   - Implementar `tests/Feature/Curso/PreActaReactividadTest.php` y `tests/Feature/Curso/PreActaDisparadoresTest.php`.
   - Ejecutar la nueva suite y los tests existentes de cursos (`ExamenActividadTest`, `AuditoriaYRellenoNotasTest`, `CalculoActaCursoTest`, `GestionCursoFlujoTest`, `SincronizacionInscripcionesTest`) para confirmar cero regresiones.
   - Commit sugerido: `test(actas): add Pest tests for reactive queue pipeline, coalescing and controller triggers`

---

## 7. Plan de Verificación y Matriz de Pruebas Pest 4

### 7.1. Comandos de Verificación
```bash
php artisan event:list
php artisan test --filter=PreActaReactividad
php artisan test --filter=PreActaDisparadores
php artisan test tests/Feature/Curso/
```

### 7.2. Consideraciones Técnicas para Testing con `DatabaseTransactions` y `phpunit.xml`
- `phpunit.xml` configura `QUEUE_CONNECTION=sync` y `CACHE_STORE=array`.
- Para probar **disparadores de controladores**: usar `Event::fake([...])` (aisla el controlador sin invocar `CalculoActaCursoService`).
- Para probar **`afterCommit` y coalescing en memoria**: usar `Queue::fake()` + `Cache::flush()` en `beforeEach()`. Como `afterCommit` vive en `RecalcularPreActaCursoListener` (`ShouldHandleEventsAfterCommit`), `Queue::fake()` sí verifica tanto rollback/commit como `ShouldBeUniqueUntilProcessing` (a través de `PendingDispatch` + `ArrayLock`).
- Para probar **encolamiento real en tabla `jobs` y liberación `UntilProcessing`**: sobrescribir temporalmente `config(['queue.default' => 'database'])`, limpiar `DB::table('jobs')->delete()` y `Cache::flush()`, despachar eventos, verificar `DB::table('jobs')->count() === 1`, ejecutar `Artisan::call('queue:work', ['connection' => 'database', '--once' => true])` (o `Worker::runNextJob()`), y verificar que la pre-acta quedó persistida y un nuevo evento vuelve a encolar una segunda corrida.
- Nota importante: los tests existentes de controladores que corren con `QUEUE_CONNECTION=sync` ejecutarán el recálculo síncronamente tras cada mutación si `CalculoActaCursoService` está disponible; verificar que toda la suite existente pase en verde sin errores de dependencias o datos mínimos faltantes.

### 7.3. Matriz de Casos de Prueba

| # | Archivo sugerido | Caso de prueba | Técnica / Fakes | Aserciones clave |
| :-: | :--- | :--- | :--- | :--- |
| 1 | `PreActaReactividadTest` | Auto-discovery sin duplicación | `Event::getListeners(...)` | Exactamente `1` listener para `NotaCursoModificada`, `NotasMinimasRellenadas`, `AsistenciaCursoModificada`, `EstructuraEvaluativaModificada`; `0` para `PreActaRecalculada` (y `0` si existe `ActaFirmaExternaDetectada`). |
| 2 | `PreActaReactividadTest` | `afterCommit`: transacción con `ROLLBACK` no encola ni retiene lock | `Queue::fake()` + `DB::transaction` que lanza excepción | `Queue::assertNothingPushed()`. Un segundo evento en transacción exitosa **sí** se encola (`Queue::assertPushedTimes(RecalcularPreActaCursoJob::class, 1)`), demostrando que el rollback no dejó lock colgado. |
| 3 | `PreActaReactividadTest` | `afterCommit`: transacciones anidadas (`DB::transaction` dentro de `DB::transaction`) | `Queue::fake()` | Al confirmar solo la transacción interna el job aún no fue empujado; se empuja recién al confirmar la externa. Si la externa hace rollback tras commit interno, `Queue::assertNothingPushed()`. |
| 4 | `PreActaReactividadTest` | Coalescing de ráfagas mismo curso (múltiples tipos de evento) | `Queue::fake()` | Despachar 10 `NotaCursoModificada` + 2 `AsistenciaCursoModificada` + 1 `EstructuraEvaluativaModificada` para el mismo `$idCurso` -> `Queue::assertPushedTimes(RecalcularPreActaCursoJob::class, 1)`. |
| 5 | `PreActaReactividadTest` | Independencia de locks entre cursos distintos | `Queue::fake()` | Despachar eventos para `$cursoA` y `$cursoB` -> `Queue::assertPushedTimes(RecalcularPreActaCursoJob::class, 2)` con `uniqueId` `"preacta-curso-{$cursoA->id_curso}"` y `"preacta-curso-{$cursoB->id_curso}"`. |
| 6 | `PreActaReactividadTest` | Semántica `UntilProcessing` sobre cola `database` real | `config(['queue.default' => 'database'])` + `queue:work --once` | 5 eventos en ráfaga -> `DB::table('jobs')->count() === 1`. Al procesar el job (mock o servicio real que durante `handle()` despacha 1 nuevo evento para el mismo curso), el lock ya fue liberado y queda **1 nuevo job** en `jobs` para la corrida de convergencia. |
| 7 | `PreActaReactividadTest` | Integración E2E con `CalculoActaCursoService` y emisión de `PreActaRecalculada` | `Event::fake([PreActaRecalculada::class])` + `QUEUE_CONNECTION=sync` | Despachar `NotaCursoModificada` sobre un curso abierto con notas completas -> se actualiza `curso.inscripcion_curso` y `curso.acta.hash_preacta_actual`, y `Event::assertDispatched(PreActaRecalculada::class)` con `idCurso`, `hashPreacta`, `estadoNuevo` e `incompletosCount` exactos. |
| 8 | `PreActaReactividadTest` | Idempotencia con curso `CERRADO` / `FIRMADO_INTRANET` y curso borrado | `Event::fake([PreActaRecalculada::class])` | Ejecutar `RecalcularPreActaCursoJob::dispatchSync($cursoCerrado->id_curso)` no lanza excepción, no muta `inscripcion_curso` ni `curso.acta`, y `Event::assertNotDispatched(PreActaRecalculada::class)`. Lo mismo para un `$idCurso` inexistente. |
| 9 | `PreActaDisparadoresTest` | `DocenteActivityController`: notas `SUMATIVA` y `EXAMEN` disparan; `FORMATIVA` ignorada | `Event::fake([NotaCursoModificada::class])` | `storeEvaluacion`, `updateIntegrante` y `recalcularNotasIndividuales` despachan `NotaCursoModificada` en `SUMATIVA`/`EXAMEN` y **no** lo despachan en `FORMATIVA` ni cuando la nota no cambió. |
| 10 | `PreActaDisparadoresTest` | `DocenteActivityController`: CRUD + visibilidad + grupos evaluados | `Event::fake([EstructuraEvaluativaModificada::class, NotaCursoModificada::class])` | `store` (`SUMATIVA` visible sí, oculta no, `FORMATIVA` no); `update` (ponderación/tipo/visibilidad sí, solo nombre/fecha no); `toggleVisibilidad` (`SUMATIVA`/`EXAMEN` sí, `FORMATIVA` no); `destroy` (`SUMATIVA` visible sí, oculta/`FORMATIVA` no); `quitarEstudianteDeGrupo` / `agregarEstudianteAGrupo` con nota grupal sí, sin nota no. |
| 11 | `PreActaDisparadoresTest` | `Curso::rellenarNotasFaltantesConMinima()` | `Event::fake([NotasMinimasRellenadas::class])` | 1a ejecución con faltantes despacha exactamente 1 `NotasMinimasRellenadas` con `totalRellenadas > 0` y `ejecutadoPorAdmin` correcto. 2a ejecución inmediata (`total_rellenadas === 0`) **no** despacha evento. |
| 12 | `PreActaDisparadoresTest` | `AsistenciaController`: `store`, `update`, `destroy` | `Event::fake([AsistenciaCursoModificada::class])` | Cada operación despacha `AsistenciaCursoModificada` con `$idCurso` y `$idClase` correctos. |
| 13 | `PreActaDisparadoresTest` | `Admin\ComponenteController`: `toggleGeneraActa`, `update`, `destroy` | `Event::fake([EstructuraEvaluativaModificada::class])` | `toggleGeneraActa` despacha solo cuando cambia el valor; `update` despacha si cambia `id_tipo_componente` y **no** despacha si solo cambia `id_docente`; `addDocente`/`removeDocente`/`setTitular` no despachan. |
| 14 | `PreActaDisparadoresTest` | `Admin\InscripcionCursoController`: `store`, `update`, `destroy`, `updateEstado`, `storeBulk`, `inscripcionAutomatica`, `sincronizarInscripciones` | `Event::fake([EstructuraEvaluativaModificada::class])` | `storeBulk` con 3 alumnos despacha **1** evento; `updateEstado` con mismo estado despacha **0**; `inscripcionAutomatica` / `sincronizarInscripciones` con cambios despachan **1** y sin cambios despachan **0**. |
| 15 | `PreActaDisparadoresTest` | `Admin\ProgramaController` (Sección IX) y `CopiaActividadesController` | `Event::fake([EstructuraEvaluativaModificada::class])` | `updateSeccion('IX')` con pesos nuevos despacha `EstructuraEvaluativaModificada`; `updateSeccion('II')` no despacha; `store` con cambio en Sección IX despacha, sin cambio en Sección IX ni sumativas nuevas no despacha; `CopiaActividadesController::copiar` (copias ocultas) **no** despacha. |

---

## 8. Criterios de Aceptación (DoD) de la Fase C

- [ ] Los 5 eventos de dominio (`NotaCursoModificada`, `NotasMinimasRellenadas`, `AsistenciaCursoModificada`, `EstructuraEvaluativaModificada`, `PreActaRecalculada`) existen en `app/Events/Curso/` respetando exactamente las firmas del Contrato Compartido.
- [ ] `RecalcularPreActaCursoListener` (`ShouldHandleEventsAfterCommit`) y `RecalcularPreActaCursoJob` (`ShouldQueueAfterCommit`, `ShouldBeUniqueUntilProcessing`, `uniqueId = "preacta-curso-{$idCurso}"`, `$uniqueFor = 120`) están implementados y descubiertos automáticamente una sola vez por evento en `php artisan event:list`.
- [ ] `ActaFirmaExternaDetectada` y `PreActaRecalculada` NO están vinculados a `RecalcularPreActaCursoListener`.
- [ ] La auditoría (`agenda.historial_nota` y `curso.acta_evento_log`) permanece 100% síncrona dentro de la transacción de cada request; el recálculo de pre-acta corre desacoplado post-commit en la cola `database`.
- [ ] Todos los puntos de mutación inventariados (`DocenteActivityController`, `Curso::rellenarNotasFaltantesConMinima()`, `AsistenciaController`, `Admin\ComponenteController`, `Admin\InscripcionCursoController`, `Admin\CursoController::revertirSincronizacion`, `Admin\ProgramaController` Sección IX y `Administrativo\ProgramaController::destroy`) están cableados con sus reglas estrictas de filtrado (formativas, ocultas y cambios no relevantes ignorados).
- [ ] Un rollback en transacción simple o anidada no encola ningún job ni deja locks huérfanos en `cache_locks`.
- [ ] Una ráfaga de eventos sobre el mismo curso se colapsa en 1 único job pendiente en `jobs`, y eventos recibidos durante la ejecución encolan como máximo 1 corrida adicional (`UntilProcessing`).
- [ ] Si el curso está `CERRADO` / `FIRMADO_INTRANET` (o eliminado), el job retorna limpiamente sin mutar datos, sin fallar y sin emitir `PreActaRecalculada`.
- [ ] Toda la suite de pruebas Pest 4 (`PreActaReactividadTest`, `PreActaDisparadoresTest` y pruebas existentes de `tests/Feature/Curso/`) pasa en verde sin regresiones.
