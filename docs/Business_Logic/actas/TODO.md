# TODO — Actas y Pre-Actas (`FEAT-05`)

> Referencia de detalle técnico: `docs/Business_Logic/actas/REVISION_COLA_PRIORIDAD_Y_BACKPRESSURE.md`

---

## 1. Backend / Lógica de Actas

- [ ] **`Curso::rellenarNotasFaltantesConMinima()` — Recálculo intermedio antes de `EXAMEN`:** ejecutar `CalculoActaCursoService::recalcularParaCurso($this, $actor)` entre la pasada de sumativas y la pasada de `EXAMEN` para que alumnos `INCOMPLETO` que pasen a `A_EXAMEN` (o con `RecalcularPreActaCursoJob` aún en cola) se rellenen en una sola ejecución, con su test.
- [ ] **`Curso::rellenarNotasFaltantesConMinima()` — Sumativas grupales sin grupo asignado:** definir e implementar criterio para alumnos `INSCRITO` sin fila en `integrante_grupo` dentro de actividades `es_grupal = true` (Opción A: crear grupo individual de respaldo con `1.0` y auditarlo; u Opción B: bloquear en pre-chequeo/UI exigiendo asignar grupos antes de rellenar).
- [ ] **Lock PG durante I/O Oracle en `ActaEnvioService::enviar()`:** evaluar si se mantiene `lockForUpdate()` durante la llamada a `ActaExternaWriter::enviar()` (hasta `ORACLE_DB_TIMEOUT = 10s`) o se migra a `Cache::lock(...)` + transacción PostgreSQL corta.
- [ ] **Regresión global:** ejecutar `php artisan test` completo fuera de `tests/Feature/Curso/` para descartar regresiones en otros módulos.
- [ ] **Cron semanal (postergado):** implementar comando `actas:verificar-estado-externo` para sincronización masiva periódica contra Oracle.

---

## 2. Integración Externa (Oracle / Intranet)

- [ ] **Adaptador físico `ActaExternaWriter`:** implementar la escritura real en las 5 tablas Oracle (FEAT-05 Sub-bloques 2–4) y reemplazar el binding `UnconfiguredActaExternaWriter` en `AppServiceProvider`.
- [ ] **Hook "Enviada a Registraduría":** confirmar con TI columna/tabla en Oracle y habilitar `ORACLE_ACTAS_REGISTRADURIA_ENABLED=true` con su estrategia (`column` o `table`).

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

## 5. UI, Endpoints y Notificaciones de Pre-Actas (`§7`)

- [x] **Controladores y rutas HTTP de Actas (`FEAT-05.3`):** endpoints JSON-first expuestos en `ActaCursoController` (`/docente` y `/admin`, protegidos por `ActaPolicy`: `view`, `recalcular`, `rellenarMinimas`, `enviar`, `verificarEstadoExterno`) y monitor de cola en `ActaColaController` (`/admin/actas/cola`).
- [ ] **Vista de Pre-Acta del curso:** tabla por estudiante (`PP`, `NP`, `nota_examen`, `examen_anulado`, `% asistencia`, `PF`, `situacion_acta`, pendientes), cabecera de estado, pre-chequeo en vivo (`validarPrecondiciones`), historial de envíos (`acta_envio`) y bitácora (`acta_evento_log`).
- [ ] **Modales de acción y monitor de cola:** confirmación para *"Rellenar notas faltantes con 1.0"*, *"Enviar / Reenviar Acta a Intranet"*, botón *"Verificar firma en Intranet"* y modal *"Ver trabajos encolados"* (`jobs` / `failed_jobs`).
- [ ] **Feedback y notificaciones:** manejo visual de `422` (`ActaNoEnviableException`), `503` (`OracleActaUnavailableException`) y `423` (`CursoCerradoException`), indicador de recálculo en cola y bandeja persistente en BD para `PreActaRecalculada` y `ActaFirmaExternaDetectada`.
