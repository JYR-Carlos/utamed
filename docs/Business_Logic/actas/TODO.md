# TODO — Actas y Pre-Actas (`FEAT-05`)

> Referencia de detalle técnico: `docs/Business_Logic/actas/REVISION_COLA_PRIORIDAD_Y_BACKPRESSURE.md`
> Plan de integración `main` ↔ `permisos-fase-2` (`JYR-Carlos` / `CHOP4NCHO` / `dyri0n`): [`docs/PLAN_INTEGRACION_MAIN_PERMISOS.md`](../../PLAN_INTEGRACION_MAIN_PERMISOS.md)

---

## 1. Backend / Lógica de Actas

- [x] **`Curso::rellenarNotasFaltantesConMinima()` — Recálculo intermedio antes de `EXAMEN`:** ejecutado `CalculoActaCursoService::recalcularParaCurso($this, $actor)` entre la pasada de sumativas y la pasada de `EXAMEN` para que alumnos `INCOMPLETO` que pasen a `A_EXAMEN` (o con `RecalcularPreActaCursoJob` aún en cola) se rellenen en una sola ejecución, con su test en `AuditoriaYRellenoNotasTest`.
- [x] **`Curso::rellenarNotasFaltantesConMinima()` — Sumativas grupales sin grupo asignado (Opción A):** crea grupo individual de respaldo con `1.0` (`nota_cierre_automatica = true`) y traza en `agenda.historial_nota` para alumnos `INSCRITO` sin fila en `integrante_grupo` dentro de actividades `es_grupal = true`, sin alterar grupos ya existentes.
- [ ] **Lock PG durante I/O Oracle en `ActaEnvioService::enviar()`:** evaluar si se mantiene `lockForUpdate()` durante la llamada a `ActaExternaWriter::enviar()` (hasta `ORACLE_DB_TIMEOUT = 10s`) o se migra a `Cache::lock(...)` + transacción PostgreSQL corta.
- [ ] **Regresión global:** ejecutar `php artisan test` completo fuera de `tests/Feature/Curso/` (donde ya pasan 70 tests / 681 assertions) para descartar regresiones en otros módulos.
- [ ] **Cron semanal (postergado — movido a `FEAT-17`):** implementar comando `actas:verificar-estado-externo` para sincronización masiva periódica contra Oracle.

---

## 2. Integración Externa (Oracle / Intranet)

- [x] **Adaptador físico `ActaExternaWriter` y Checker unificado (0-drift):** implementado `OracleActaExternaWriter` con modelos Eloquent externos para las 5 tablas Oracle (`DocPeriodo`, `RegFolioDcto` / `F_OBTENERFOLIODOCTO`, `RegCabActa`, `RegDetActa`, `RegHistoriaDenota`), refactorización de `OracleActaExternaChecker` sobre `RegCabActa`, binding dinámico en `AppServiceProvider` (`ORACLE_ACTAS_WRITER_DRIVER=oracle`, default seguro `unconfigured`), variables en `config/services.php`/`.env.example` y pruebas en `OracleActaExternaWriterTest` / `OracleActaDesaIntegrationTest` / `OracleActaExternaCheckerTest` validadas contra `_DESA`. *(Pendiente activar `ORACLE_ACTAS_WRITER_DRIVER=oracle` en `.env` de producción/staging, verificar `F_OBTENERFOLIODOCTO` en producción y validar con `ORACLE_DESA_TEST=true`.)*
- [x] **Hook "Enviada a Registraduría":** descartado (no necesario según revisión con TI/negocio).

---

## 3. Infraestructura, Producción y Workers

- [ ] **Precondiciones del servidor (`146.83.111.155` — movido a `FEAT-17`):** verificar `systemd`/`supervisor`, PHP CLI y extensiones (`pdo_pgsql`, `pgsql`, `oci8`, `mbstring`), permisos `www-data`, `.env` (`QUEUE_CONNECTION=database`, `CACHE_STORE=database`, `DB_QUEUE_RETRY_AFTER=90`), tablas `jobs`/`failed_jobs` y capacidad CPU/RAM/PostgreSQL.
- [ ] **Worker persistente en servidor (movido a `FEAT-17`):** configurar daemon `queue:work` en producción *(ya agregado `php artisan queue:restart` en `produccion/despliegue.sh`, paso `[9/9]`)*.
- [ ] **Nivel 1 (cola `low`):** decidir si se envía `RecalcularPreActaCursoJob` a `onQueue('low')` con worker dedicado (`nice -n 15 ionice -c 3`).
- [ ] **Nivel 2 (backpressure, solo si producción lo requiere):** agregar `release()` por carga + `retryUntil()` (reemplazando `$tries = 3`) + techo anti-starving + test Pest.

---

## 4. Autorización, Policies y Ciclo de Vida de Permisos

- [x] **Alineación `ActaPolicy` con regla de examen (sólo docente / Admin en representación):** `ActaPolicy::puedeFirmarOAlterarActa()` exige `titularesFirmantesIds()` o `esAdministradorGlobal()` para `rellenarMinimas` y `enviar` (bloqueando con `403` a ayudantes aunque tengan `cursos:editar` delegado, y ocultando botones en UI vía `permisos`). Al integrar con `feat/permisos-fase-2-sin-ficha-docente`, conservar junto a `AutorizaSobreActividad::puedeCalificarExamen()` y cubrir con test combinado.
- [x] **Ciclo de vida de permisos especiales y asignaciones de rol al cerrar curso:** al cerrar un curso (`CERRADO` / `FIRMADO_INTRANET`) vía `Curso::cerrarPorFirmaExterna()`, se revoca la vigencia operativa de `UsuarioPermisoEspecial` y `UsuarioRolAsignacion` (`esta_activo = false`, `fecha_fin_real = now()`, preservando `fue_eliminado`/`fue_borrado = false`) en el curso y contextos descendientes con invalidación de `PermissionCache`, conservando lectura histórica en Policies (`inscripcion_curso`, `docente_componente`, `id_docente_titular` y `Ayudante` en solo lectura) y middlewares de portal.
- [ ] **Blindaje de persistencia de permisos y roles en cursos cerrados (alcance mayor):** evaluar bloqueo de nuevas mutaciones sobre `UsuarioPermisoEspecial` y `UsuarioRolAsignacion` en contextos de curso cerrado cubriendo tanto eventos Eloquent como `where()->update()` masivos (`Admin\UsuarioController::syncPermissions`, `CourseTeamController`, `AssignmentWizardController`).
- [x] **Migración de chequeos directos a `PermissionValidator`:** migrados a verbos de Policy (`ActividadPolicy`, `CursoPolicy::delegarPermisos`, `ComponentePolicy::*Asistencia`) los chequeos directos en `DocenteActivityController`, `DocenteCursoController::show` y `AsistenciaController`.
- [x] **Idempotencia en tests restantes:** migrados los fixtures de `SuperAdmin` en `tests/Feature/Curso/` a `Permissions::GLOBAL_WILDCARD` (`'*'`).

---

## 5. UI y Endpoints de Pre-Actas (`§7`)

> **Alcance de UI:** No se implementará bandeja de notificaciones persistentes (`notifications`); el feedback de operaciones y cola se resuelve inline/toast/sondeo en la vista del acta y monitor de cola.

- [x] **Controladores y rutas HTTP de Actas (`FEAT-05.3`):** endpoints JSON-first expuestos en `ActaCursoController` (`/docente` y `/admin`, protegidos por `ActaPolicy`: `view`, `recalcular`, `rellenarMinimas`, `enviar`, `verificarEstadoExterno`) y monitor de cola en `ActaColaController` (`/admin/actas/cola`).
- [x] **UI Docente de Pre-Actas, Cierre y Emisión (`FEAT-05.4`):** acceso en `docente/Gestion.svelte` (vía `ActaPolicy::view`), negociación Inertia/JSON en `ActaCursoController::show()`, vista `docente/Acta.svelte` (cabecera, precondiciones, tabla filtrable de inscritos, historial `acta_envio`, bitácora `acta_evento_log`, sondeo de cola con `sondear()`), modales `ActaRellenarMinimasModal.svelte` / `ActaEnviarModal.svelte` y feedback visual de `200`/`202`/`422`/`423`/`503`/`500`.
- [x] **Soporte de `EXAMEN` en UI Docente y enunciados:** chip/filtro/visualización de `EXAMEN` en `Actividades.svelte` y `Calificaciones.svelte`, edición de `EXAMEN` sin unidad obligatoria en `actividadForm.svelte`, evaluación numérica directa sin rúbrica en `AgendaDocente.svelte`, y soporte de `id_unidad = null` en `ActivityArchiveHandler` (`examen`). *(Queda pendiente ejecutar `php artisan actas:backfill-examenes` en entornos con cursos antiguos.)*
- [x] **UI Admin de Actas y Monitor de Cola (`FEAT-05.5`):** acceso desde `/admin/cursos` (badge en `cursoListAdmin.svelte` + enlace en `cursoSlideOver.svelte`) hacia `/admin/cursos/{curso}/acta` (`admin/Acta.svelte` + `ActaPanel.svelte` con aviso explícito de representación legal y datos completos de firmantes), negociación Inertia/JSON en `ActaCursoController::show()` y `ActaColaController::index()`, vista `/admin/actas/cola` (`admin/ActaCola.svelte` con filtro `solo_actas`, listado `jobs`/`failed_jobs` y acciones reintentar/descartar sin `confirm()`/`alert()`), `ActaPolicy` alineado a `esAdministradorGlobal()` y motivo de `examen_anulado` visible solo en móviles (`md:hidden`).
- [x] **Modo solo lectura en UI cuando el curso está `CERRADO` (`FEAT-05.6`):** banner informativo y deshabilitación/ocultamiento de acciones de escritura en las demás vistas del curso (Actividades, Evaluación, Rúbrica, Asistencia, Mensajería, Gestión, Admin); diferido desde `FEAT-05.5` (actualmente las mutaciones responden HTTP `423`).
- [x] **Consistencia visual de `EXAMEN` en Estudiante (`FEAT-05.6`):** verificar y adaptar vistas de Estudiante (`student/Courses/`) para mostrar la actividad `EXAMEN` (cuando sea visible) con su etiqueta y calificación correctas; diferido desde `FEAT-05.5`.

---

## 6. Integración pendiente: `origin/feat/permisos-fase-2-sin-ficha-docente` (`JYR-Carlos`) ↔ `main`

> Ver análisis completo, archivos en colisión y secuencia recomendada en [`docs/PLAN_INTEGRACION_MAIN_PERMISOS.md`](../../PLAN_INTEGRACION_MAIN_PERMISOS.md).

- [ ] **Evitar trabajo duplicado antes de integrar:** los ítems de URA/UPE al cierre, `ActividadPolicy`, lectura histórica, Opción A grupal, recálculo intermedio, modo solo lectura global, `EXAMEN` estudiante y `OracleActaExternaWriter`/`Checker` 0-drift **ya están en `main` (`58990ff0`)**.
- [ ] **Saneamiento previo en `permisos-fase-2` (`JYR-Carlos`):**
  - Corregir `ProgramaPolicy::puedeResolverPrograma()` (`app/Policies/ProgramaPolicy.php:180`: pasar `$curso` al validador y revisar regla de auto-aprobación).
  - Revisar `AyudantesCursoController` / `SeccionesCurso::gestion()['ayudantes']` en cursos cerrados y eventos Eloquent / rol literal en `AyudantesCurso::quitar()`.
- [ ] **Resolver colisiones clave al fusionar con `main`:**
  - Fusionar `AutorizaSobreActividad` dentro de `ActividadPolicy` (evaluar ambos contextos `actividad + componente`).
  - Adaptar `IsDocente` para lectura histórica sin exigir `$user->docente` en colaboradores sin ficha.
  - Unificar `solo_lectura` (`InscripcionCurso::estaActiva()`) y `esta_cerrado` (`Curso::estaCerrado()`) en portales de Estudiante.
  - Conservar eliminadas `UnidadPolicy`, `DocenteUnidadController` y `EquipoDocenteSlideOver.svelte` (cuidando `ConfirmDialog` de `dc801c27`).
- [ ] **Validación técnica conjunta post-merge:** `composer install` (`barryvdh/laravel-dompdf` para `ProgramaPdfTest`), resolver colisión de helper `gruposDe()` en `tests/Feature/Docente/`, y correr suites combinadas + `ORACLE_DESA_TEST=true` + `npm run build`.
- [ ] **Ajuste prioritario post-merge en portal estudiante (`Student\AgendaController`):** validar `estado_inscripcion = 'INSCRITO'` y `!$curso->estaCerrado()` en `store()`, `storeEntrega()` y `destroyEntrega()` (hoy ni `main` ni `permisos-fase-2` lo restringen).

---

## 7. Backlog futuro (no prioritario): Ciclo de vida del rol `Estudiante` (Fase 3)

> Especificación de negocio: [ciclo_vida_curso_y_permisos.md](../permisos/ciclo_vida_curso_y_permisos.md) · Plan técnico: [plan-fase-3-ciclo-vida-y-permisos-estudiante.md](../../investigacion/permisos/plan-fase-3-ciclo-vida-y-permisos-estudiante.md).

- [ ] **Unificar rol único `Estudiante` que vence al finalizar/cerrar y enrutar mutaciones por RelBAC (Fase 3):** consolidar permisos de interacción estudiantil en `Estudiante`, eliminar `'Estudiante Participa en Actividad'`, limpiar asignaciones en `GLOBAL`, sincronizar `usuario_rol_asignacion` en `InscripcionCursoService::update()` / `Admin\InscripcionCursoController` / `IntranetService`, mantener lectura histórica perpetua vía `inscripcion_curso` (incluso si el usuario pasa luego a ser docente) y definir lectura para `RETIRADO` / `SUSPENDIDO` / `ANULADO`.
