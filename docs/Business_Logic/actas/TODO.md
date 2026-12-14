# TODO — Actas y Pre-Actas (`FEAT-05`)

> Referencia de detalle técnico: `docs/Business_Logic/actas/REVISION_COLA_PRIORIDAD_Y_BACKPRESSURE.md`

---

## 1. Backend / Lógica de Actas

- [ ] **`Curso::rellenarNotasFaltantesConMinima()` — Recálculo intermedio antes de `EXAMEN`:** ejecutar `CalculoActaCursoService::recalcularParaCurso($this, $actor)` entre la pasada de sumativas y la pasada de `EXAMEN` para que alumnos `INCOMPLETO` que pasen a `A_EXAMEN` (o con `RecalcularPreActaCursoJob` aún en cola) se rellenen en una sola ejecución, con su test.
- [x] **`Curso::rellenarNotasFaltantesConMinima()` — Sumativas grupales sin grupo asignado:** ya resuelto con **Opción A** (definición confirmada).
- [ ] **Lock PG durante I/O Oracle en `ActaEnvioService::enviar()`:** evaluar si se mantiene `lockForUpdate()` durante la llamada a `ActaExternaWriter::enviar()` (hasta `ORACLE_DB_TIMEOUT = 10s`) o se migra a `Cache::lock(...)` + transacción PostgreSQL corta.
- [ ] **Regresión global:** ejecutar `php artisan test` completo fuera de `tests/Feature/Curso/` (donde ya pasan 70 tests / 681 assertions) para descartar regresiones en otros módulos.
- [ ] **Cron semanal (postergado):** implementar comando `actas:verificar-estado-externo` para sincronización masiva periódica contra Oracle.

---

## 2. Integración Externa (Oracle / Intranet)

- [x] **Adaptador físico `ActaExternaWriter` y Checker unificado (0-drift):** implementados modelos Eloquent externos (`RegCabActa`, `RegDetActa`, `RegHistoriaDenota`, `DocPeriodo`, `RegFolioDcto`), `OracleActaExternaWriter`, refactorización de `OracleActaExternaChecker` sobre `RegCabActa` y test de recuperación de `cba_id_oracle` tras fallo PG en rama `feat/oracle-acta-writer`, validados contra `_DESA` (falta integrar rama, activar `ORACLE_ACTAS_WRITER_DRIVER=oracle` y verificar `F_OBTENERFOLIODOCTO` en producción).
- [x] **Hook "Enviada a Registraduría":** descartado (no necesario según revisión con TI/negocio).

---

## 3. Infraestructura, Producción y Workers

- [ ] **Precondiciones del servidor (`146.83.111.155`):** verificar `systemd`/`supervisor`, PHP CLI y extensiones (`pdo_pgsql`, `pgsql`, `oci8`, `mbstring`), permisos `www-data`, `.env` (`QUEUE_CONNECTION=database`, `CACHE_STORE=database`, `DB_QUEUE_RETRY_AFTER=90`), tablas `jobs`/`failed_jobs` y capacidad CPU/RAM/PostgreSQL.
- [ ] **Worker persistente y deploy:** configurar daemon `queue:work` en producción y agregar `php artisan queue:restart` en `produccion/despliegue.sh` (paso `[9/9]`).
- [ ] **Nivel 1 (cola `low`):** decidir si se envía `RecalcularPreActaCursoJob` a `onQueue('low')` con worker dedicado (`nice -n 15 ionice -c 3`).
- [ ] **Nivel 2 (backpressure, solo si producción lo requiere):** agregar `release()` por carga + `retryUntil()` (reemplazando `$tries = 3`) + techo anti-starving + test Pest.

---

## 4. Autorización, Policies y Ciclo de Vida de Permisos

- [ ] **Ciclo de vida de UPE/URA al cerrar curso:** al cerrar un curso (`CERRADO` / `FIRMADO_INTRANET`), cancelar/revocar la vigencia de permisos operativos (`UsuarioPermisoEspecial` y `UsuarioRolAsignacion`) en el contexto del curso y sus descendientes, asegurando que la lectura histórica quede resuelta explícitamente en las Policies (`inscripcion_curso`, `docente_componente`, `id_docente_titular`).
- [ ] **Blindaje de persistencia UPE/URA en cursos cerrados (alcance mayor):** evaluar bloqueo de nuevas mutaciones sobre UPE/URA en contextos de curso cerrado cubriendo tanto eventos Eloquent como `where()->update()` masivos (`Admin\UsuarioController::syncPermissions`, `CourseTeamController`, `AssignmentWizardController`).
- [ ] **Migración de chequeos directos a `PermissionValidator`:** llevar progresivamente los chequeos de escritura/UI que hoy llaman `$user->can(Permissions::...)` directo (`DocenteActivityController`, `DocenteCursoController::show`) a verbos de Policy.
- [ ] **Idempotencia en tests restantes:** migrar los tests de `tests/Feature/Curso/` que aún usan `Rol::firstOrCreate(['nombre' => 'SuperAdmin'])` a fixtures basados en `Permissions::GLOBAL_WILDCARD` (`'*'`).

---

## 5. UI y Endpoints de Pre-Actas (`§7`)

> **Alcance de UI:** No se implementará bandeja de notificaciones persistentes (`notifications`); el feedback de operaciones y cola se resuelve inline/toast/sondeo en la vista del acta y monitor de cola.

- [x] **Controladores y rutas HTTP de Actas (`FEAT-05.3`):** endpoints JSON-first expuestos en `ActaCursoController` (`/docente` y `/admin`, protegidos por `ActaPolicy`: `view`, `recalcular`, `rellenarMinimas`, `enviar`, `verificarEstadoExterno`) y monitor de cola en `ActaColaController` (`/admin/actas/cola`).
- [x] **UI Docente de Pre-Actas, Cierre y Emisión (`FEAT-05.4`):** acceso en `docente/Gestion.svelte` (vía `ActaPolicy::view`), negociación Inertia/JSON en `ActaCursoController::show()`, vista `docente/Acta.svelte` (cabecera, precondiciones, tabla filtrable de inscritos, historial `acta_envio`, bitácora `acta_evento_log`, sondeo de cola con `sondear()`), modales `ActaRellenarMinimasModal.svelte` / `ActaEnviarModal.svelte` y feedback visual de `200`/`202`/`422`/`423`/`503`/`500`.
- [x] **Soporte de `EXAMEN` en UI Docente y enunciados:** chip/filtro/visualización de `EXAMEN` en `Actividades.svelte` y `Calificaciones.svelte`, edición de `EXAMEN` sin unidad obligatoria en `actividadForm.svelte`, evaluación numérica directa sin rúbrica en `AgendaDocente.svelte`, y soporte de `id_unidad = null` en `ActivityArchiveHandler` (`examen`). *(Queda pendiente ejecutar `php artisan actas:backfill-examenes` en entornos con cursos antiguos.)*
- [ ] **UI Admin de Actas y Monitor de Cola (`FEAT-05.5`):** acceso desde cursos en Admin (`/admin/cursos/{curso}/acta` con aviso explícito de representación legal) y pantalla/modal para `/admin/actas/cola` (`jobs` y `failed_jobs` con reintentar/descartar y filtro `solo_actas`).
- [ ] **Modo solo lectura en UI cuando el curso está `CERRADO` (`FEAT-05.5`):** banner informativo y deshabilitación/ocultamiento de acciones de escritura en las demás vistas del curso (Actividades, Evaluación, Rúbrica, Asistencia, Mensajería, Gestión, Admin) para evitar choques inesperados con HTTP `423`.
- [ ] **Consistencia visual de `EXAMEN` en Estudiante (`FEAT-05.5`):** verificar y adaptar vistas de Estudiante (`student/Courses/`) para mostrar la actividad `EXAMEN` (cuando sea visible) con su etiqueta y calificación correctas.

---

## 6. Revisión de `feat/permisos-fase-2-sin-ficha-docente` (`feat/permisos-fase-2-revision`)

- [ ] **Bug de contexto en `ProgramaPolicy::puedeResolverPrograma()` (`app/Policies/ProgramaPolicy.php:180`):** `$this->validator()->validate($user, Permissions::CURSOS_PROGRAMAS_AGREGAR)` omite `$curso` y termina validando en contexto global; corregir el alcance y confirmar si quien agrega programa en un curso debe poder aprobarlo/rechazarlo.
- [ ] **Ayudantes (`PERM-14`) — Policy, curso cerrado y persistencia:**
  - `AyudantesCursoController` (`index`, `buscar`, `store`, `destroy`) autoriza manualmente vía `alcanceDe()` sin pasar por Policy + `PermissionValidator`.
  - `SeccionesCurso::gestion()['ayudantes']` no evalúa `!$curso->estaCerrado()` (a diferencia de `'delegacion'`), exponiendo la tarjeta editable en UI aunque `curso.abierto` bloquee mutaciones.
  - `AyudantesCurso::quitar()` hace `update()` masivo directo sobre `UsuarioRolAsignacion` y `UsuarioPermisoEspecial` saltándose eventos Eloquent, y busca el rol por nombre literal `'Ayudante'`.
- [ ] **Fallos y colisiones en tests / dependencias (`permisos-fase-2`):**
  - `ProgramaPdfTest`: 3 fallos por `Class "Barryvdh\DomPDF\Facade\Pdf" not found` (`barryvdh/laravel-dompdf` falta en `vendor/` respecto de `composer.json`).
  - Colisión global de helper `gruposDe()` entre `tests/Feature/Docente/CopiarGruposTest.php:114` y `tests/Feature/Docente/EliminarYCambiarModalidadActividadTest.php:99`.
  - `ContextResolverTest`: 2 tests omitidos (`clearCache` / `invalidateCache` sin implementar).
- [ ] **Auditoría pendiente de commits `6c7d5f7d..f40fe21e`:** revisar `Admin/Administrativo/Ayudante\ProgramaController`, `InscripcionCursoController`, `Ayudante/CourseController` / `DashboardController`, `Admin\CourseTeamController`, migración `29_ampliar_rol_ayudante.php`, y seeders `BaseCursosSeeder` / `RolesDeComponenteSeeder`.
- [ ] **Fallo previo en `ActaHttpEndpointsTest.php:600-602` (`0705883e`):** `GET /admin/actas/cola` responde `200` a `$this->titularUser` en lugar de redirigir a `dashboard` por `is_admin`.
