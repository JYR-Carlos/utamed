# Plan de Revisión e Integración de Ramas (`main` ↔ `permisos-fase-2` ↔ `oracle-acta-writer`)

> **Propósito:** Evitar trabajo duplicado, regresiones silenciosas y conflictos mal resueltos antes de integrar `origin/feat/permisos-fase-2-sin-ficha-docente` (`JYR-Carlos`), `origin/main` (`CHOP4NCHO`) y el cierre de `origin/feat/oracle-acta-writer` (`dyri0n`).

---

## 1. Mapa Exacto de Autores, Ramas y Estado al `2026-12-17`

| Línea / Rama | Autor principal | Punta actual | Alcance real contenido |
| :--- | :--- | :--- | :--- |
| `origin/main` | **`CHOP4NCHO`** (+ merge completo `dyri0n` hasta `58990ff0`, + fix `217190c9` `JYR-Carlos`) | `58990ff0` | Todo `FEAT-05.3..5.6`, `OracleActaExternaWriter` + `OracleActaExternaChecker` 0-drift (`08a993e0`, `58990ff0`), Opción A grupal, recálculo intermedio, **revocación operativa URA/UPE + lectura histórica**, `ActividadPolicy`, modo solo lectura global, `FIX-19` (`d457fba7` bando docente por tipo en agenda), `FIX-16` (`dc801c27` `ConfirmDialog` sin `confirm()`/`alert()`) y `queue:restart`. |
| `origin/feat/oracle-acta-writer` | **`dyri0n`** | `e2fa9aac` | Equivalente funcional ya integrado en `main` hasta `58990ff0` (`08a993e0` = `2dc28344`, `58990ff0` = `e2fa9aac`). |
| `origin/feat/permisos-fase-2-sin-ficha-docente` | **`JYR-Carlos`** | `f40fe21e` | Base de Actas cortada en `0705883e` (`CHOP4NCHO`) **más el bloque completo de Permisos Fase 2** (`PERM-01..14`, `SEC-01`, `FIX-21`): portal docente sin ficha (`AccesoPortalDocente`), secciones por permiso (`SeccionesCurso`), registro de ayudantes (`AyudantesCurso` + mig. `29`), sellado de syllabus (`Programa::estaSellado()`), lectura histórica estudiante (`ESTADOS_LECTURA` / `solo_lectura`), deprecación `cursos/unidades:*` (mig. `28`), runbook y scripts de auditoría. |
| `feat/permisos-fase-2-revision` | **`dyri0n`** (sobre `f40fe21e`) | `f0f22f03` | Copia de revisión de la rama de `JYR-Carlos` con la **Sección 6** de hallazgos y sincronización agregada en `docs/Business_Logic/actas/TODO.md`. |

---

## 2. Para `JYR-Carlos`: Qué YA implementó `CHOP4NCHO` en `origin/main` (NO volver a implementarlo)

Antes de tocar backlog, `TODO.md` o nuevas tareas sobre `permisos-fase-2`, tener claro que **`CHOP4NCHO` ya implementó en `origin/main`** los siguientes puntos:

1. **Ciclo de vida de URA/UPE al cerrar curso + lectura histórica (`b39d5d16`, tests en `06655855`):**
   - `Curso::cerrarPorFirmaExterna()` ejecuta `revocarPermisosOperativosAlCerrar()`, revocando `UsuarioRolAsignacion` y `UsuarioPermisoEspecial` en todo el árbol `WITH RECURSIVE ctx_tree` del curso y descendientes (`esta_activo = false`, `fecha_fin_real = now()`, manteniendo `fue_eliminado = false` / `fue_borrado = false`) e invalidando `PermissionCache`.
   - Expone `Curso::esTitularDeCurso()`, `dictaComponenteEnCurso()`, `esAyudanteEnCurso()`, `permiteLecturaHistorica()`, `contextoIdsAyudanteVisibles()` y suite `tests/Feature/Curso/CierrePermisosYPoliciesTest.php`.
2. **Creación de `ActividadPolicy` y migración de `$user->can()` directos (`b39d5d16`):**
   - Nueva `app/Policies/ActividadPolicy.php` registrada en `AppServiceProvider::boot()` (`Gate::policy(Actividad::class, ActividadPolicy::class)`).
   - Verbos migrados a Policies en `DocenteActivityController`, `DocenteCursoController::show()` (`CursoPolicy::delegarPermisos()`) y `AsistenciaController` (`ComponentePolicy`), conectados a `BloqueaSiCursoCerrado`.
3. **Modo solo lectura global cuando el curso está `CERRADO` + vista `EXAMEN` en Estudiante (`34f45a98`):**
   - Componente reutilizable `resources/js/components/curso/CursoCerradoBanner.svelte`.
   - Exposición de `esta_cerrado` y `fecha_cierre` en controladores/servicios de Admin, Docente, Ayudante, Jefe de Carrera y Estudiante + guarda en `MensajeriaService`.
   - Vistas de estudiante adaptadas para `EXAMEN` y entregas sin `fecha_limite`, cubiertas por `ModoSoloLecturaYExamenEstudianteTest`.
4. **Relleno automático de notas `1.0` completado (`754c5fc1`, `b39d5d16`, `06655855`):**
   - **Opción A sumativas grupales sin grupo asignado** (`754c5fc1`): `Curso::rellenarNotasFaltantesConMinima()` crea grupo individual de respaldo vía `GrupoIndividualService::asegurarGrupo()`.
   - **Recálculo intermedio antes de `EXAMEN`** (`b39d5d16`): ejecuta `CalculoActaCursoService::recalcularParaCurso()` entre sumativas y `EXAMEN` (cubierto en `AuditoriaYRellenoNotasTest`).
5. **UI Admin de Actas, Monitor de Cola e idempotencia (`754c5fc1`, `93290078`, `9c7d5f7d`, `06655855`):**
   - Panel `/admin/cursos/{curso}/acta` (`admin/Acta.svelte` + `ActaPanel.svelte`), monitor `/admin/actas/cola` (`admin/ActaCola.svelte`), representación legal, titulares completos y fixtures `*` en `tests/Feature/Curso/`.
6. **Fix `FIX-21` de `JYR-Carlos` (`217190c9`):**
   - El fix `fix(inscripciones): el admin con ficha docente usa la administración como cualquier admin` ya está en `main` (`217190c9`) y en `permisos-fase-2` (`897e77d2`).
7. **Deploy (`0834fe52`):**
   - `php artisan queue:restart` ya agregado en `produccion/despliegue.sh`. Tareas de servidor (`146.83.111.155`), daemon `queue:work` y cron semanal quedaron diferidos a `FEAT-17`.

---

## 3. Para `CHOP4NCHO`: Qué falta en `origin/main` de los cierres de `dyri0n` y de `JYR-Carlos`

### 3.1. Cierre de `feat/oracle-acta-writer` (`dyri0n` -> YA integrado en `main`)
✅ **Resuelto en `origin/main`:** los 2 commits finales de `dyri0n` ya fueron integrados en `main` como **`08a993e0`** (`OracleActaExternaChecker` 0-drift sobre `RegCabActa`) y **`58990ff0`** (test #10 de recuperación `cba_id_oracle` + `TODO.md`). También se sumaron en `main` **`d457fba7`** (`FIX-19`, clasificación `es_de_docente` sin depender de `$usuario->docente`) y **`dc801c27`** (`FIX-16`, `ConfirmDialog` en 6 componentes — notar que `EquipoDocenteSlideOver.svelte` eliminado en `permisos-fase-2` y `courseTeamModal.svelte` recibieron ese ajuste).

### 3.2. Qué trae `JYR-Carlos` en `feat/permisos-fase-2-sin-ficha-docente` que `main` aún NO tiene
- **Portal docente sin ficha docente (`PERM-08..10`):** `AccesoPortalDocente`, `SeccionesCurso` (visibilidad granular de pestañas/tarjetas por permiso), `NoGestionaCursoInscrito`, `PortalDocenteSinFichaTest`, `SeccionesCursoTest`.
- **Ayudantes del curso (`PERM-14`):** `AyudantesCursoController`, `AyudantesCurso`, `ListaPermisosAyudante.svelte`, `AyudantesCurso.svelte`, migración `29_ampliar_rol_ayudante.php`, `RegistroAyudanteTest`.
- **Regla de evaluación de examen vs envío de acta:** `AutorizaSobreActividad` + `ExamenLoCalificaQuienEvaluaTest` (`1484e27a`).
- **Sellado de syllabus aprobado (`SEC-01`):** `Programa::estaSellado()`, `Programa::asegurarEditable()`, `ProgramaPolicy` (bloquea edición/borrado/aprobación/rechazo incluso a SuperAdmin cuando está aprobado/publicado), `GuardadoBorradorTest`, `SyllabusSelladoTest`.
- **Lectura histórica alumno (`ESTADOS_LECTURA` / `solo_lectura`):** `InscripcionCurso::deLectura()`, `estaActiva()`, ocultamiento de `RETIRADO`/`SUSPENDIDO`/`ANULADO` en listado, `CursoTerminadoSoloLecturaTest`.
- **Deprecación `cursos/unidades:*`:** migración `28_deprecar_permisos_cursos_unidades.php`, eliminación de `DocenteUnidadController`, `UnidadPolicy`, `BaseUnidadPolicy`, `IsDocenteTitular` y limpieza de enum/metadatos.
- **Producción y auditoría:** `produccion/RUNBOOK_BLOQUE_PERMISOS.md`, `scripts/auditar_permisos_prod.php`, `EscenarioProduccionPermisosSeeder`/`Test`, `AtajoCrearProgramaTest`.

---

## 4. Hallazgos previos de revisión sobre la rama de `JYR-Carlos` (anotados en `feat/permisos-fase-2-revision` `f0f22f03`)

Antes o durante la integración, **`JYR-Carlos`** debe revisar estos puntos propios de `f40fe21e`:

1. **Bug de contexto en `app/Policies/ProgramaPolicy.php:180` (`puedeResolverPrograma`):**
   ```php
   if ($curso && $this->validator()->validate($user, Permissions::CURSOS_PROGRAMAS_AGREGAR)) {
   ```
   Omite el 3er parámetro `$curso` (evalúa en contexto **global** en lugar del curso). Adicionalmente, confirmar regla de negocio: quien solo tiene `cursos/programas:agregar` en un curso **no debería** poder auto-aprobar/rechazar su propio syllabus (`approve`/`reject`).
2. **Brechas en `PERM-14` (Ayudantes):**
   - `AyudantesCursoController` (`index`, `buscar`, `store`, `destroy`) autoriza manualmente vía `alcanceDe()` sin Policy ni `PermissionValidator`.
   - `SeccionesCurso::gestion()['ayudantes']` (`app/Services/Docente/SeccionesCurso.php:194-199`) no verifica `!$curso->estaCerrado()` (a diferencia de `'delegacion'`), por lo que seguiría mostrando la tarjeta editable aunque `curso.abierto` bloquee las escrituras.
   - `AyudantesCurso::quitar()` (`app/Services/Docente/AyudantesCurso.php:222-245`) ejecuta `update()` masivo directo sobre `UsuarioRolAsignacion` y `UsuarioPermisoEspecial` saltándose eventos Eloquent y busca rol por nombre literal `'Ayudante'`.
3. **Tests/dependencias detectadas en `f40fe21e`:**
   - `tests/Feature/Syllabus/ProgramaPdfTest.php`: fallan 3 tests por `Class "Barryvdh\DomPDF\Facade\Pdf" not found` (`barryvdh/laravel-dompdf` está en `composer.json` pero falta `composer install` en entorno).
   - Colisión global de helper `gruposDe()` al correr `tests/Feature/Docente/` como suite completa (`CopiarGruposTest.php:114` vs `EliminarYCambiarModalidadActividadTest.php:99`).
   - `ContextResolverTest`: 2 tests omitidos (`clearCache` / `invalidateCache` sin implementar).
   - `ActaHttpEndpointsTest.php:600-602` (heredado de `0705883e`, donde `main` ya lo resolvió/revisar): `GET /admin/actas/cola` retornaba `200` a `$this->titularUser` en lugar de redirigir por `is_admin`.

---

## 5. Análisis Detallado de Fusión: Colisiones Silenciosas y 28 Conflictos (`origin/main` vs `permisos-fase-2`)

Al simular `git merge-tree origin/main origin/feat/permisos-fase-2-sin-ficha-docente` (ancestro común `36a77723` / `0705883e`), aparecen **dos categorías críticas**: **auto-merges que rompen lógica en silencio** y **28 conflictos explícitos de Git**.

### 5.1. Peligro Alto — Archivos donde Git hace `Auto-merging` pero SÍ hay colisión lógica

| Archivo (auto-mergeado sin conflicto Git) | Qué cambió **`CHOP4NCHO`** en `main` | Qué cambió **`JYR-Carlos`** en `permisos-fase-2` | Qué se rompe si se deja el auto-merge y cómo resolverlo |
| :--- | :--- | :--- | :--- |
| `app/Http/Middleware/IsDocente.php` | Agregó fallback de cursos cerrados buscando `$user->docente->id_docente` (`b39d5d16`). | Eliminó la exigencia de ficha docente usando `AccesoPortalDocente` (`aa6fb8bc`). | Al revocar URA/UPE al cierre, un colaborador **sin ficha docente** quedaría rebotado por `IsDocente` al intentar lectura histórica. **Resolución:** trasladar la elegibilidad histórica también al esquema de `AccesoPortalDocente` (o `permiteLecturaHistorica()`), no depender solo de `$user->docente`. |
| `app/Http/Controllers/Student/ActivityController.php`, `AgendaController.php`, `CourseController.php`, `DashboardController.php` | Exponen `esta_cerrado` y `fecha_cierre` (`34f45a98`) por `Curso::estaCerrado()`. | Usan `ESTADOS_LECTURA`, `estaActiva()` y exponen `solo_lectura` (`70fc9740`) por estado de inscripción (`APROBADO`/`REPROBADO`). | Quedan **dos banderas paralelas** (`solo_lectura` por inscripción y `esta_cerrado` por curso). **Resolución:** unificar regla explícita: en Student es solo lectura si `!$inscripcion->estaActiva() \|\| $curso->estaCerrado()`, manteniendo ambos campos coherentes para vistas `CourseTerminado` y `CursoCerradoBanner`. |
| `app/Http/Controllers/Admin/ProgramaController.php`, `Docente/JefeCarreraController.php` | Exponen `esta_cerrado` / bloquean acciones si curso cerrado (`34f45a98`). | Aplican `Programa::estaSellado()` y `ProgramaPolicy` sin bypass SuperAdmin (`34ce0e66`). | Verificar que ninguna rama deje abierta la edición de un syllabus **ni** si está `estaSellado()` **ni** si el curso está `estaCerrado()`. |
| `app/Providers/AppServiceProvider.php` | Registra `Gate::policy(Actividad::class, ActividadPolicy::class)` (`b39d5d16`). | Registra singletons/servicios de `AccesoPortalDocente` / `SeccionesCurso` (`1969f5aa`). | Conservar **ambos** registros en `register()`/`boot()`. |

### 5.2. Matriz de los 28 Conflictos Explícitos (`git merge-tree`) y Criterio de Resolución

#### Bloque A — Unidades deprecadas (`modify/delete`) — **Mantener eliminación de `JYR-Carlos`**
- `app/Policies/UnidadPolicy.php` *(eliminado en `permisos-fase-2`, modificado en `main` `b39d5d16`)*
- `app/Http/Controllers/Docente/DocenteUnidadController.php` *(eliminado en `permisos-fase-2`, modificado en `main` `34f45a98`)*
- **Criterio:** conservar la eliminación de ambos archivos (`git rm`) junto con `28_deprecar_permisos_cursos_unidades.php`. **Revisión obligatoria al limpiar:** retirar cualquier referencia residual a `UnidadPolicy` en `app/Policies/Traits/BloqueaSiCursoCerrado.php` / tests si quedó de `b39d5d16`.

#### Bloque B — Fusión crítica de Autorización de Actividades (`AutorizaSobreActividad` vs `ActividadPolicy`)
- `app/Http/Controllers/Docente/DocenteActivityController.php` *(conflicto)*
- **Qué pasó en paralelo:**
  - **`JYR-Carlos`** creó `AutorizaSobreActividad` (`capacidadesEnActividad()`, `puedeEnActividad()`), donde explica que en el árbol de contextos **`Actividad` cuelga del `Curso` (no solo del `Componente`)** y evalúa **ambas cadenas a la vez** (`contextosDeActividad()` = `[actividad.id_contexto, componente.id_contexto]`) para que un `DENY` o permiso específico en la actividad o en el componente gane siempre.
  - **`CHOP4NCHO`** creó `app/Policies/ActividadPolicy.php` (`b39d5d16`) con `BloqueaSiCursoCerrado` + `permiteLecturaHistorica()` y migró `DocenteActivityController` a `$this->authorize(..., $actividad)`, pero en `ActividadPolicy::tienePermisoEnContexto()` solo evalúa `$componente ?? $curso` (omite `actividad.id_contexto` y pasa `incluirEstudiantesYAyudantes: false`).
- **Criterio obligatorio de integración:**
  1. Mantener `ActividadPolicy` (cumple `BloqueaSiCursoCerrado` y elimina `$user->can()` directo del controlador).
  2. Inyectar dentro de `ActividadPolicy` la lógica multi-contexto de `AutorizaSobreActividad::contextosDeActividad()` (evaluando `actividad.id_contexto` **y** `componente.id_contexto` a la vez vía `PermissionValidator::hasAny($user, $permisos, null, $contextos)`) y decidir/cubrir lectura histórica de ayudantes en actividades cerradas.
  3. Mantener `capacidadesEnActividad()` leyendo de `ActividadPolicy` (`Gate::allows`) + `!$curso->estaCerrado()` para que la vista nunca desincronice respecto al servidor, y validar con test combinado que `ExamenLoCalificaQuienEvaluaTest` + `CierrePermisosYPoliciesTest` pasen juntos.

#### Bloque C — Políticas, Portales y Controladores Docente / Ayudante / Admin (conflictos de contenido)
- `app/Policies/CursoPolicy.php`: conservar **todo** lo agregado en `main` (`delegarPermisos()`, `permiteLecturaHistorica()`, `viewPrograma()` con lectura histórica, `verArchivosBiblioteca()` con `tieneInscripcionHistorica`) + compatibilizar `verArchivosBiblioteca()` con el fix de `JYR-Carlos` para colaborador alumno sin ficha (`AccesoPortalDocente` en lugar de exigir `$user->docente === null` rígido).
- `app/Http/Controllers/Docente/DocenteCursoController.php` + `app/Services/UserCoursesService.php`: conservar `SeccionesCurso` y `AccesoPortalDocente` de `JYR-Carlos` + exponer `esta_cerrado`/`fecha_cierre` de `CHOP4NCHO` + lectura histórica al cerrar URA/UPE. Cuidado en `UserCoursesService` / `Curso::contextoIdsAyudanteVisibles()`: no romper ayudas en componente vs curso completo y evitar depender solo del nombre `'ayudante'` si ya existe `AyudantesCurso`.
- `app/Http/Controllers/Docente/AsistenciaController.php`: conservar autorización vía `ComponentePolicy` (`CHOP4NCHO`) + permisos granulares / ayuda de componente (`JYR-Carlos`) + `esta_cerrado`.
- `app/Http/Controllers/Ayudante/CourseController.php`, `DashboardController.php`, `ProgramaController.php`: combinar lectura histórica al cerrarse curso (`b39d5d16` + `34f45a98`) con el cálculo de permisos y sellado de programa (`34ce0e66`, `8d8875d6`, `c88a392d`).
- `app/Http/Controllers/Admin/InscripcionCursoController.php`: la base ya es idéntica (`217190c9` = `897e77d2`); solo añadir el `esta_cerrado` de `34f45a98`.
- `app/Http/Controllers/Administrativo/ProgramaController.php`: validar si sigue siendo endpoint utilizado; si se conserva, aplicar tanto `Programa::estaSellado()` como `esta_cerrado` (`$curso->estaCerrado()`).
- `docs/Business_Logic/actas/TODO.md`: fusionar estados completados de `main` (`0834fe52`) + Sección 6 de `feat/permisos-fase-2-revision` (`f0f22f03`).

#### Bloque D — Frontend Svelte + Tipos (16 conflictos en UI)
- `resources/js/types/index.d.ts`: combinar `esta_cerrado`, `fecha_cierre` (`CHOP4NCHO`) con `solo_lectura` y tipos de secciones/ayudantes (`JYR-Carlos`).
- `resources/js/modules/resources/curso/components/courseTeamModal.svelte`: mantener refactor de `JYR-Carlos` (`c88a392d` moviendo ayudantes fuera del modal admin genérico) + agregar banner/guards `esta_cerrado` + `ConfirmDialog` (`34f45a98`, `dc801c27`). *(Nota: `EquipoDocenteSlideOver.svelte` fue eliminado en `permisos-fase-2`, mantener eliminado.)*
- `resources/js/pages/docente/{CursoDetalle,Gestion,Actividades,Programa,GestionGrupos,MensajesCurso}.svelte`, `AgendaDocente.svelte`, `ActividadDetalle.svelte`, `EntregasModal.svelte`, `AsistenciaPanel.svelte` y `ayudante/Courses/Show.svelte`: mantener lógica de `permisos` / `secciones` / `estaSellado` de `JYR-Carlos` y aplicar `<CursoCerradoBanner>` + bloqueo de botones por `curso.esta_cerrado` de `CHOP4NCHO`.
- `resources/js/pages/student/{Courses/Index,Activities/Index,Activities/Agenda/Agenda}.svelte`, `ActividadAgendaResumen.svelte`, `CursoMensajeria.svelte`: mantener chips/vistas de `EXAMEN` (`34f45a98`) y `esBandoDocente` (`d457fba7`) junto con el estado de lectura histórica (`APROBADO`/`REPROBADO` + `esta_cerrado`).

---

## 6. Secuencia Recomendada de Integración (Paso a Paso)

1. **Paso 1 — Completado en `main`:** `08a993e0` y `58990ff0` de **`dyri0n`** ya están integrados en `origin/main` (`58990ff0`).
2. **Paso 2 (`JYR-Carlos`) — Saneamiento previo en `permisos-fase-2` (opcional hacerlo justo al integrar):**
   - Corregir `ProgramaPolicy::puedeResolverPrograma()` (pasar `$curso` y validar regla de auto-aprobación).
   - Revisar `AyudantesCursoController` (usar Policy o check de `estaCerrado()`) y ocultar tarjeta `'ayudantes'` editable en `SeccionesCurso::gestion()` cuando `$curso->estaCerrado()`.
3. **Paso 3 (`JYR-Carlos` + `CHOP4NCHO`) — Rama de integración (`main` + `permisos-fase-2`):**
   - Crear rama de integración desde `main` actualizado y hacer merge de `origin/feat/permisos-fase-2-sin-ficha-docente`.
   - Resolver los 28 conflictos + las 4 colisiones silenciosas siguiendo la Sección 5 (en especial **fusionar `AutorizaSobreActividad` dentro de `ActividadPolicy`**, adaptar `IsDocente` sin ficha para lectura histórica, unificar `solo_lectura || esta_cerrado` en Student, y mantener eliminadas `UnidadPolicy` / `DocenteUnidadController` / `EquipoDocenteSlideOver.svelte`).
   - Verificar orden limpio de migraciones: `24`, `25`, `26`, `27`, `28` y `29` (no hay colisión de numeración).
4. **Paso 4 — Validación completa antes de dar el merge por listo:**
   - Instalar dependencias faltantes (`composer install` para `barryvdh/laravel-dompdf`) y corregir colisión `gruposDe()` en `tests/Feature/Docente/`.
   - Ejecutar en conjunto:
     - `tests/Unit/Intranet/`, `tests/Unit/Permissions/`, `tests/Unit/Agenda/`
     - `tests/Feature/Curso/` (`ActaPolicyTest`, `ActaHttpEndpointsTest`, `AuditoriaYRellenoNotasTest`, `CierreExternoYActasTest`, `CierrePermisosYPoliciesTest`, `ModoSoloLecturaYExamenEstudianteTest`)
     - `tests/Feature/Permissions/` (`PortalDocenteSinFichaTest`, `SeccionesCursoTest`, `RegistroAyudanteTest`, `ExamenLoCalificaQuienEvaluaTest`, `EscenarioProduccionPermisosTest`)
     - `tests/Feature/Syllabus/` (`SyllabusSelladoTest`, `GuardadoBorradorTest`, `ProgramaPdfTest`)
     - `tests/Feature/Student/` (`CursoTerminadoSoloLecturaTest`, `AgendaBandoDobleRolTest`)
     - `ORACLE_DESA_TEST=true` (`OracleActaDesaIntegrationTest.php`)
     - `npm run svelte:check` / `npm run build`
5. **Paso 5 — Pendientes reales que quedan recién después del merge (no duplicar antes):**
   - Evaluar Lock PG durante I/O Oracle en `ActaEnvioService::enviar()` y correr regresión global completa (`php artisan test`).
   - Evaluar blindaje masivo Eloquent/`update()` de UPE/URA en cursos cerrados.
   - Ejecutar runbook `produccion/RUNBOOK_BLOQUE_PERMISOS.md` (`scripts/auditar_permisos_prod.php` — resolver Docente Titular global bloqueante antes de desplegar permisos), `php artisan actas:backfill-examenes`, y tareas de servidor (`FEAT-17`: `queue:work`, `ORACLE_ACTAS_WRITER_DRIVER=oracle`, prueba real `F_OBTENERFOLIODOCTO`).
