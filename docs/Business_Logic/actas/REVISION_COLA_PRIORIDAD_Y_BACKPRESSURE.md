# Revisión Técnica: Cola/Workers, Backpressure y UI Planificada de Actas (`FEAT-05`)

> **Estado:** Propuesta para evaluación posterior (secciones §1–§4, §7 y §8 no implementadas aún; §6 ya aplicado en la rama).  
> **Ámbito:** Ejecución en segundo plano de `App\Jobs\Curso\RecalcularPreActaCursoJob`, precondiciones del worker en servidor, y diseño planificado de interfaz y notificaciones para pre-actas, cierre con `1.0`s, envío a Intranet y monitoreo de cola.

---

## 1. Contexto y Diagnóstico

1. **Cómo compiten los procesos hoy:**
   - En `.env` y `config/queue.php`, la aplicación usa `QUEUE_CONNECTION=database` y `CACHE_STORE=database`.
   - Las lecturas y navegación HTTP (`GET` Inertia/API) van directo por Apache/PHP-FPM hacia PostgreSQL; **no pasan por la cola de Laravel**.
   - Por lo tanto, usar una priority queue nativa (`--queue=high,default,low`) solo ordena trabajos encolados entre sí (por ejemplo, correos de `ForgotPassword` antes que `RecalcularPreActaCursoJob`), pero **no impide** que un worker `queue:work` compita por CPU, I/O o locks de PostgreSQL con usuarios navegando.

2. **Prerrequisito de infraestructura (pendiente en `produccion/despliegue.sh`):**
   - Laravel no mantiene un worker corriendo por sí solo al atender peticiones HTTP.
   - En desarrollo local, `composer run dev` levanta `php artisan queue:listen --tries=1`, pero `php artisan serve` aislado no.
   - En producción (`/var/www/prod_utamed`, usuario `www-data`), se debe configurar un servicio persistente (`systemd` o `supervisor`) corriendo `queue:work` y agregar `php artisan queue:restart` al final de `produccion/despliegue.sh` para que los workers recarguen código tras cada deploy.

---

## 1.1. Precondiciones a Revisar en el Servidor antes de Configurar el Worker

Antes de crear la unidad `systemd` o el programa en `supervisor` en el servidor de producción (`146.83.111.155`), verificar:

1. **Gestor de procesos disponible:** confirmar si el servidor usa `systemd` (`systemctl status`) o `supervisor` (`supervisorctl status`), y si ya existe algún worker corriendo para otros servicios o `ForgotPassword`.
2. **Binario y extensiones de PHP CLI vs. Apache/PHP-FPM:** verificar `php -v` y `php -m` en CLI para asegurar que `pdo_pgsql`, `pgsql`, `oci8` (si aplica en workers), `mbstring`, etc., coincidan con el PHP que atiende la web y la versión de Composer (`^8.2`).
3. **Permisos y usuario de ejecución:** el worker debe correr como `www-data` (mismo usuario que `WEB_USER` en `produccion/despliegue.sh`) con lectura/escritura sobre `/var/www/shared_utamed/storage` (logs, `framework/cache`) y `/var/www/prod_utamed/bootstrap/cache`.
4. **Variables `.env` de producción (`/var/www/prod_utamed/.env`):**
   - `QUEUE_CONNECTION=database`
   - `CACHE_STORE=database` (imprescindible para que web y worker compartan los locks de `ShouldBeUniqueUntilProcessing`)
   - `DB_QUEUE_RETRY_AFTER=90` (mayor que `--timeout=60` del worker para evitar ejecuciones duplicadas si un job tarda)
5. **Tablas de cola migradas:** confirmar en PostgreSQL (`5432`, BD `utamed_1ra_fase`) que existan las tablas `jobs` (`02_create_jobs_table.php`) y `failed_jobs`, y revisar si hay jobs antiguos acumulados antes de encender el worker.
6. **Capacidad del host y PostgreSQL:** revisar número de vCPUs (`nproc`), RAM disponible y `max_connections` en PostgreSQL (`17`) para dimensionar la cantidad de workers sin saturar conexiones ni CPU.
7. **Integración en `produccion/despliegue.sh`:** agregar `sudo_cmd -u "$WEB_USER" php artisan queue:restart` en el paso `[9/9]` (después de `optimize:clear` / `migrate`) para que el daemon reinicie limpiamente con el código nuevo en cada despliegue.

---

## 2. Propuesta Nivel 1 — Cola `low`, Worker Único y Prioridad de SO (Recomendado evaluar primero)

Sin modificar lógica compleja del Job, se aísla la carga pesada separando colas y limitando recursos a nivel de sistema operativo:

1. **Asignar cola dedicada al recálculo:**
   - En `RecalcularPreActaCursoJob::__construct()` (o al despachar en `RecalcularPreActaCursoListener`), enviar a la cola `'low'` (`$this->onQueue('low')`).
   - Dejar correos y tareas ligeras en `'high,default'`.

2. **Separar workers para evitar starvation entre colas:**
   - Un único worker con `--queue=high,default,low` aplica prioridad estricta y puede provocar starvation en `low` si `high` nunca se vacía.
   - En su lugar, levantar **dos procesos independientes** en `systemd`/`supervisor`:
     - **Worker rápido:** `php artisan queue:work --queue=high,default --sleep=1`
     - **Worker pesado (1 solo proceso):**
       ```bash
       nice -n 15 ionice -c 3 php artisan queue:work --queue=low --sleep=2 --tries=3 --timeout=60
       ```

3. **Efecto esperado:**
   - Si la app está ociosa, el kernel Linux entrega CPU/I/O libre al worker `low` y procesa de inmediato.
   - Si hay ráfagas de navegación/lecturas en Apache/PHP-FPM/PostgreSQL, el kernel prioriza el tráfico web y el worker `low` solo ocupa como máximo 1 núcleo (1 curso simultáneo, serializado de forma natural).

---

## 3. Propuesta Nivel 2 — Backpressure en Aplicación + Anti-Starving Explícito (Solo si Nivel 1 no basta)

Implementar únicamente si en monitoreo de producción se detecta contención real en PostgreSQL o degradación de latencia durante recálculos masivos:

1. **Detección de carga al inicio de `RecalcularPreActaCursoJob::handle()`:**
   - Medir carga activa antes de tomar `lockForUpdate()`, por ejemplo:
     - Conexiones activas no ociosas en PostgreSQL (`SELECT count(*) FROM pg_stat_activity WHERE datname = current_database() AND state = 'active'`), o
     - Carga promedio del host (`sys_getloadavg()[0]`).
   - Si supera el umbral configurado (y el sistema no está ocioso), postergar con:
     ```php
     $this->release($delaySegundos); // ej. 15s
     return;
     ```

2. **Manejo obligatorio de reintentos (`retryUntil` vs `$tries`):**
   - Actualmente `RecalcularPreActaCursoJob` define `public int $tries = 3;`.
   - Cada llamada a `$this->release()` consume 1 intento; con `$tries = 3`, tres postergaciones por carga enviarían el job a `failed_jobs` por `MaxAttemptsExceededException`.
   - Si se adopta `release()` por backpressure, se debe reemplazar el límite fijo o combinarlo con `retryUntil(): DateTimeInterface` (por ejemplo, ventana de 15–30 minutos) y distinguir fallos reales de postergaciones por carga.

3. **Mecanismo anti-starving:**
   - Garantizar un techo máximo de postergación (por número de intentos `$this->attempts() >= $maxPostergaciones` o por antigüedad desde `created_at` del job, ej. 5 minutos).
   - Al alcanzar ese techo, el job ignora el umbral de carga y se ejecuta obligatoriamente para evitar que un curso quede indefinidamente sin pre-acta actualizada.
   - Recordar que `ActaEnvioService::enviar()` ya ejecuta un recálculo síncrono previo antes de emitir a Oracle, por lo que una postergación temporal nunca provoca envíos con datos desactualizados.

---

## 4. Criterios para Decidir la Implementación

| Indicador a observar en producción | Acción recomendada |
| :--- | :--- |
| Latencia p95 de lecturas HTTP estable y `CalculoActaCursoService` < 500 ms por curso | Mantener **Nivel 1** (`--queue=low` + 1 worker con `nice`/`ionice`). |
| Picos de CPU > 80% o esperas en PostgreSQL (`active` queries altas) coincidiendo con cierres masivos de semestre | Evaluar **Nivel 2** (`release()` con umbral + `retryUntil()` + techo anti-starving). |

---

## 5. Cobertura de Pruebas Existente y Checklist Pendiente

### Ya cubierto en la rama (`tests/Feature/Curso/PreActaReactividadTest.php`)
* **Tests 4 y 5:** coalescing de ráfagas heterogéneas en 1 único job por curso e independencia entre cursos distintos (`uniqueId`).
* **Test 6:** validación de `ShouldBeUniqueUntilProcessing` sobre tabla `jobs` real (`database`).
* **Test 9:** convergencia E2E completa sobre cola `database` real — ráfaga inicial (`4.5 → 5.2` colapsada en 1 job) + nueva mutación durante `handle()` (`6.4`) → verifica que la 1ª corrida calcula `5.2` (no `4.5`) y deja 1 job pendiente, y que la 2ª corrida vacía la cola (`0`), converge `promedio_final` a `6.4` (`EXIMIDO`) y actualiza `hash_preacta_actual`.

### Pendiente si se aprueba la implementación de Nivel 1 / Nivel 2
* [ ] Revisar en el servidor las precondiciones de la sección §1.1, configurar el daemon `systemd`/`supervisor` para `queue:work` y agregar `php artisan queue:restart` en `produccion/despliegue.sh`.
* [ ] Si se separa la cola `low`, actualizar `RecalcularPreActaCursoJob` (`onQueue('low')`) y configurar el worker dedicado con `nice -n 15 ionice -c 3`.
* [ ] Si se implementa Nivel 2 (backpressure), validar interacción entre `$this->release(...)` y `ShouldBeUniqueUntilProcessing` (`uniqueId = "preacta-curso-{$idCurso}"`) en cola `database`.
* [ ] Si se implementa Nivel 2, agregar test Pest de backpressure: umbral superado → `release()`, y superado el tope anti-starving → ejecución obligatoria y emisión de `PreActaRecalculada`.

---

## 6. Cambios Implementados

1. **Bloqueo de cursos cerrados en Policies (sin afectar otros modelos)**
   * **Problema encontrado:** `HasBasePolicyMethods::before()` mantenía el bypass incondicional para `SuperAdmin`, permitiendo que `Gate`/`can()` autorizara mutaciones sobre cursos cerrados a nivel de Policy; además, modificar `HasBasePolicyMethods::before()` directamente agregaba sobrecarga a las 13 policies ajenas a curso.
   * **Solución propuesta:** crear el trait `app/Policies/Traits/BloqueaSiCursoCerrado.php` (apoyado en `BloqueablePorCursoCerrado::idCursoParaBloqueo()`) y aplicarlo únicamente en las 9 policies ligadas a curso (`CursoPolicy`, `ComponentePolicy`, `ClasePolicy`, `AsistenciaPolicy`, `UnidadPolicy`, `ProgramaPolicy`, `InscripcionCursoPolicy`, `InscripcionComponentePolicy`, `DocenteComponentePolicy`), dejando `HasBasePolicyMethods::before()` intacto y cubriendo el caso con una nueva prueba en `tests/Feature/Curso/CursoLockTest.php`.

2. **Validación E2E de convergencia en cola `database`**
   * **Problema encontrado:** el Test 6 de `tests/Feature/Curso/PreActaReactividadTest.php` verificaba el conteo de filas en `jobs` tras `ShouldBeUniqueUntilProcessing`, pero no ejecutaba el segundo job de convergencia ni comprobaba con notas reales en BD que `promedio_final` y `hash_preacta_actual` convergieran al último valor.
   * **Solución propuesta:** agregar el **Test 9** en `tests/Feature/Curso/PreActaReactividadTest.php` simulando ráfaga inicial (`4.5 → 5.2`) más mutación durante `handle()` (`6.4`), ejecutando ambas corridas de `queue:work --once` hasta vaciar la cola y verificar la convergencia final.

3. **Separación de verbos en `CursoPolicy` (`viewTeam` vs `manageTeam`)**
   * **Problema encontrado:** `manageTeam` se utilizaba tanto para lecturas/copia como origen (`GET docentes`, `team.index`, `team.permissions`, `searchAssistants`, `syllabusIndex`, `CopiaActividadesController::opciones/copiar` origen) como para mutaciones (`store`, `destroy`, `syncMemberPermissions`, `syllabusSync`, `updateHolgura`, destino de copia), obligando a dejar `manageTeam` habilitado en cursos cerrados.
   * **Solución aplicada:** agregar `CursoPolicy::viewTeam()` para lecturas y curso origen de copia (permitido en cursos cerrados), bloquear `manageTeam` en `BloqueaSiCursoCerrado::before()`, actualizar las rutas/controladores de solo lectura a `viewTeam`, y condicionar `puede_delegar` en `DocenteCursoController::show()` para cursos cerrados.

4. **Idempotencia de SuperAdmin por permiso `'*'` en tests (`PreActaDisparadoresTest` y `CursoLockTest`)**
   * **Problema encontrado:** `PreActaDisparadoresTest` buscaba el rol mediante `LOWER(nombre) LIKE '%super%admin%'`, lo que en bases de datos con roles residuales (`"Super Admin"` sin permisos) asignaba un rol sin `'*'` y provocaba `403` en 6 tests.
   * **Solución aplicada:** otorgar el permiso global `Permissions::GLOBAL_WILDCARD` (`'*'`) vía `UsuarioPermisoEspecial` sobre `GlobalContextService::getContextId()` en lugar de depender del nombre del rol.

5. **Auditoría de las 9 Policies ligadas a curso y corrección de infractores**
   * **Resultado:** se revisaron `CursoPolicy`, `ComponentePolicy`, `ClasePolicy`, `AsistenciaPolicy`, `UnidadPolicy`, `ProgramaPolicy`, `InscripcionCursoPolicy`, `InscripcionComponentePolicy` y `DocenteComponentePolicy`, confirmando que todas ejecutan la cadena completa `BloqueaSiCursoCerrado::before()` → `HasBasePolicyMethods::before()` → `PermissionValidator::validate()` sin saltarse validaciones.
   * **Infractores corregidos:** `Admin\ComponenteController::store` ahora autoriza `['create', [Componente::class, $curso]]`; `Admin\InscripcionCursoController::storeBulk` y `create` (cuando recibe `id_curso`) ahora autorizan `createForCurso` con el `id_curso`; y se eliminó el método huérfano legacy `Administrativo\ProgramaController::store()` (reemplazado por `Admin\ProgramaController::store`).

6. **Creación de `ActaPolicy` para Pre-Actas y Actas (`FEAT-05`)**
   * **Solución aplicada:** creada `app/Policies/ActaPolicy.php` (registrada en `AuthServiceProvider` para `Acta::class`) con `BloqueaSiCursoCerrado` + `HasBasePolicyMethods` + `PermissionValidator`, exponiendo verbos de lectura/sincronización externa permitidos en cursos cerrados (`view`, `verificarEstadoExterno`) y verbos de mutación bloqueados en cursos cerrados (`recalcular`, `rellenarMinimas`, `enviar`), soportando tanto instancia `Acta` (vía `Acta::idCursoParaBloqueo()`) como `[Acta::class, $curso]`, cubierta por `tests/Feature/Curso/ActaPolicyTest.php`.

---

## 7. UI Planificada de Pre-Actas, Cierre, Cola y Notificaciones (Por Definir e Implementar)

> **Base backend ya disponible:** `ActaEnvioService::validarPrecondiciones($curso)`, `ActaEnvioService::enviar(...)`, `OracleActaStatusService::sincronizarEstadoExterno(...)`, `Curso::rellenarNotasFaltantesConMinima(...)`, eventos `PreActaRecalculada` / `ActaFirmaExternaDetectada`, tablas `jobs` / `failed_jobs` / `curso.acta` / `curso.acta_envio` / `curso.acta_evento_log`.

### 7.1. Botones y Ventanas de Acción (Docente Titular y Administrador)

1. **Pestaña / Vista de Pre-Acta del Curso (Docente Titular y Admin):**
   * Tabla por estudiante (`INSCRITO`): `PP`, `NP`, `nota_examen`, indicador de `examen_anulado` (con motivo), `% asistencia`, `PF`, `situacion_acta` (`INCOMPLETO`, `EXIMIDO`, `A_EXAMEN`, `APROBADO_EXAMEN`, `REPROBADO_*`) y contador de `notas_pendientes_count`.
   * Cabecera con estado actual del acta (`NO_ENVIADO`, `PREACTA_CALCULADA`, `ENVIADO`, `DESACTUALIZADO`, `FIRMADO_INTRANET`) y badge de bloqueo definitivo cuando `estado_interno === CERRADO` (deshabilita botones de escritura).
   * Pre-chequeo en vivo usando `ActaEnvioService::validarPrecondiciones($curso)` para mostrar si falta ponderación `100%`, notas sumativas, notas de examen o RUT titular válido.
   * Historial colapsable / drawer de versiones enviadas (`curso.acta_envio`: `v1, v2...`, fecha, actor, `enviado_por_admin`) y bitácora (`curso.acta_evento_log`).

2. **Botón y Modal *"Rellenar notas faltantes con 1.0"* (Docente y Admin con confirmación *"¿Estás seguro?"*):**
   * Disponible tanto para el **Docente titular** como para el **Admin** (actuando en representación de `titulares_firmantes_ids`).
   * Al pulsar, abre una ventana de confirmación (**"¿Estás seguro?"**) que detalla antes de confirmar:
     - Cuántas calificaciones sumativas visibles sin nota y cuántos estudiantes en `A_EXAMEN` sin nota de examen recibirán **`1.0`** (`nota_cierre_automatica = true`).
     - Aviso de trazabilidad: el cambio quedará en `agenda.historial_nota` y `curso.acta_evento_log` (indicando *"Ejecutado por Admin en representación de..."* cuando corresponda).
     - Recordatorio de que las notas rellenadas siguen siendo editables mientras el acta no se firme oficialmente en Intranet.

3. **Botón y Modal *"Enviar / Reenviar Acta a Intranet"* (Docente y Admin con confirmación *"¿Estás seguro?"*):**
   * Etiqueta contextual: *"Enviar Acta"* si `version_actual === 0`, o *"Reenviar Acta (vN+1)"* cuando `estado_acta === DESACTUALIZADO`.
   * Si `validarPrecondiciones()` devuelve `sugiere_relleno_minimas = true`, muestra el detalle de faltantes y un acceso directo al modal de *"Rellenar con 1.0"* (en vez de permitir un envío que fallará).
   * Ventana de confirmación (**"¿Estás seguro?"**) antes de emitir:
     - Resumen cuantitativo por situación final (eximidos, aprobados, reprobados por nota/inasistencia/examen).
     - Titular principal (`rut_titular_principal` para `CBA_USUARIO` en Oracle) y lista completa de `titulares_firmantes_ids`, señalando explícitamente si un Admin envía **en representación**.
   * Botón complementario *"Verificar firma en Intranet"* (`OracleActaStatusService::sincronizarEstadoExterno`) para consultar en vivo si el acta ya fue cerrada externamente.

4. **Botón y Ventana *"Ver trabajos encolados"* (Monitor de Cola):**
   * Modal o panel accesible desde Administración (y/o indicador resumido en la vista del curso para el docente):
     - Lista trabajos en `jobs` (`RecalcularPreActaCursoJob`, `ForgotPassword`, etc.) con cola (`default` / `low`), estado (`pendiente` vs `procesando` vía `reserved_at`), curso asociado, `attempts` y hora de encolado.
     - Pestaña o bloque de `failed_jobs` mostrando errores al procesar y acción de reintentar/descartar para Admin.

---

### 7.2. Notificaciones de Estado (Feedback de Envíos y Trabajos)

1. **Envío exitoso (`ACTA_ENVIADA` / `ACTA_REENVIADA`):**
   * Banner/toast de confirmación con número de versión (`v1`, `v2...`), `cba_id_oracle`, hora de envío y nota de representación si lo ejecutó un Admin.
2. **Errores al enviar:**
   * **`ActaNoEnviableException` (HTTP `422`):** alerta detallada con cada motivo de `errores` (componentes que no suman `100%`, lista/cantidad de sumativas o exámenes faltantes, falta de RUT válido) y botón rápido *"Rellenar faltantes con 1.0"* cuando `sugiere_relleno_minimas` sea `true`.
   * **`OracleActaUnavailableException` (HTTP `503`):** alerta clara de que Intranet/Oracle no respondió o excedió el timeout (`ORACLE_DB_TIMEOUT`), dejando constancia de que no se cerró el curso ni se perdió información local.
   * **`RECHAZADO_FIRMADA` / `CursoCerradoException` (HTTP `423`):** aviso de que el acta ya fue firmada oficialmente en Intranet, transición inmediata de la UI a modo solo lectura (`CERRADO`).
3. **Errores al procesar en cola (`failed_jobs` / `RecalcularPreActaCursoJob::failed()`):**
   * Alerta visible en el monitor de trabajos (y notificación al Admin/actor) indicando qué curso falló al recalcular, mensaje de error y botón para reintentar.
4. **Estado de trabajos en segundo plano:**
   * Indicador en vivo en la cabecera de Pre-Acta (ej. *"Recalculando pre-acta en cola..."* mientras exista un registro pendiente/en curso para `preacta-curso-{$idCurso}` en `jobs` o lock activo en `cache_locks`).

---

### 7.3. Notificaciones de Actualización (Asincronía e Intranet)

1. **Bandeja / Centro de Notificaciones persistentes (BD, tabla `notifications` de Laravel):**
   * **Actualizaciones tras revisión con Intranet / Oracle:**
     - Al detectar firma oficial externa (`ActaFirmaExternaDetectada`): notifica a los docentes titulares y Admin responsables (*"El curso [Código - Nombre] fue cerrado definitivamente tras detectarse firma oficial en Intranet"*).
     - Al sincronizar notas o nómina desde Intranet (o cuando un cambio externo/administrativo deja el acta `DESACTUALIZADO`): registra aviso indicando qué curso/nota o inscripción se actualizó tras la revisión de Intranet y si requiere reenvío del acta.
   * **Finalización de recálculos en segundo plano (`PreActaRecalculada`):**
     - Notificación por curso o consolidada para el actor cuando el worker termina lotes de cálculo: ej. *"Se terminaron de calcular las pre-actas de los siguientes cursos: [lista con código, nombre y estado resultante (`PREACTA_CALCULADA` / `DESACTUALIZADO`)]"*.
2. **Mecanismo de entrega a la UI:**
   * En primera instancia mediante **bandeja persistente en BD + recarga parcial Inertia / polling ligero** cuando existan trabajos pendientes para el usuario/curso (sin exigir infraestructura WebSocket desde el día 1; extensible a Laravel Reverb/Echo si se requiere tiempo real estricto).

---

## 8. Revisión de Autorización, Policies y Permisos UPE/URA en Cursos Cerrados (Para Evaluación Posterior)

1. **Chequeos directos a `PermissionValidator` en controladores y UI:**
   * Actualmente existen puntos que consultan directamente permisos primitivos vía `$user->can(Permissions::..., $recurso)` o `PermissionValidator::resolveEffectiveSlugsFor(...)` (ej. `DocenteActivityController`, `DocenteCursoController::show`) sin pasar por una Policy.
   * Aunque hoy las escrituras HTTP quedan frenadas por `EnsureCursoAbierto`, conviene migrar progresivamente estos chequeos a verbos específicos en Policies para evitar condicionales dispersas y reflejar fielmente en la UI el estado compuesto del curso.
   * **Principio arquitectónico acordado:** `PermissionValidator` y `Usuario::can(Permissions::...)` se mantienen como capa **RBAC primitiva** (no se integra lógica de negocio de actas/cierre dentro del motor validador); son las **Policies** las que combinan la validación primitiva de permisos con las reglas de estado compuesto del dominio (`estaCerrado()`, `FIRMADO_INTRANET`, etc.).

2. **Ciclo de vida de permisos UPE (`UsuarioPermisoEspecial`) y URA (`UsuarioRolAsignacion`) al cerrar curso (Capa de Persistencia/BD vs. Visión Pragmática):**
   * **Estado actual (visión pragmática):** `Curso::cerrarPorFirmaExterna()` hoy no modifica UPE ni URA; los permisos previos al cierre permanecen activos en BD y las acciones bloqueadas se frenan en Policies + `EnsureCursoAbierto` + `BloqueablePorCursoCerrado`.
   * **Requisito objetivo de ciclo de vida (por implementar en alcance posterior):** los permisos construyen el flujo de vida de las personas con los recursos de la plataforma; al cerrarse un curso (`CERRADO` / `FIRMADO_INTRANET`), el proceso de cierre **debe cancelar/revocar la vigencia de los permisos operativos (UPE y URA)** en el contexto del curso y sus descendientes (estudiantes y docentes), **sin perder el acceso de lectura histórica**. La lectura histórica debe resolverse explícitamente mediante validaciones compuestas en las Policies a partir del historial de participación (`inscripcion_curso`, `docente_componente`, `id_docente_titular`), de forma análoga a `CursoPolicy::verArchivosBiblioteca()`.
   * **Seguridad en capa de persistencia/BD (alcance mayor, pendiente de evaluación):** hoy `UsuarioPermisoEspecial` y `UsuarioRolAsignacion` no usan `BloqueablePorCursoCerrado`, y existen vías genéricas por `id_contexto` (`Admin\UsuarioController::syncPermissions`, `Admin\AssignmentWizardController`) además de `Model::where(...)->update(...)` masivos (`CourseTeamController`, `UsuarioController`) que saltan eventos Eloquent y `EnsureCursoAbierto`. Si más adelante se congela también cualquier nueva mutación de UPE/URA sobre contextos de un curso cerrado (`curso`, `componente`, `actividad`), deberá cubrir tanto los eventos Eloquent como los `update()` masivos.
