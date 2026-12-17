# Plan Técnico (Fase 3): Ciclo de Vida del Rol `Estudiante`, Lectura Histórica Trazable y RelBAC

> **Estado:** Plan diferido (**NO prioritario ahora**; ejecutar después de integrar `origin/feat/permisos-fase-2-sin-ficha-docente` en `main`).
> **Documento de negocio asociado:** [ciclo_vida_curso_y_permisos.md](../../Business_Logic/permisos/ciclo_vida_curso_y_permisos.md)

---

## 1. Contexto Actual (Post-`main` + `permisos-fase-2`) y Vacíos Restantes

Tras el trabajo de Actas/Cierre en `main` y Permisos Fase 2 (`permisos-fase-2`), la plataforma ya cubre:
- En `main`: congelamiento al cerrar (`BloqueaSiCursoCerrado`), revocación operativa de `usuario_rol_asignacion` / `usuario_permiso_especial` en el árbol del curso al cerrar y lectura histórica para el equipo docente.
- En `permisos-fase-2`: portal docente sin ficha (`AccesoPortalDocente`, `SeccionesCurso`), sellado de syllabus, deprecación de `cursos/unidades:*` y lectura histórica de alumno vía `InscripcionCurso::deLectura()` / `estaActiva()` / `solo_lectura`.

No obstante, al auditar el **portal estudiante** y la **proyección del rol `Estudiante`** en `main`, siguen pendientes 4 vacíos estructurales para Fase 3:

1. **Mutaciones estudiantiles fuera de RelBAC (y hueco de estado en `AgendaController`):**
   - `Student\AgendaController` (`store`, `storeEntrega`, `destroyEntrega`) y `Student\MensajeriaController` validan pertenencia (`IntegranteGrupo` / componente) pero no consultan `PermissionValidator`/Policies; además `Student\AgendaController` no valida `estado_inscripcion` ni curso cerrado *(marcado como ajuste prioritario post-merge en [TODO.md](../../Business_Logic/actas/TODO.md))*.
2. **Catálogo estudiantil incompleto y rol fantasma:**
   - En `scripts/roles_config.php`, el rol `Estudiante` solo incluye lectura básica (`cursos:ver`, `componentes:ver`, `cursos/programas:ver_ultimo`), sin los permisos formales de interacción estudiantil, y sigue existiendo `'Estudiante Participa en Actividad'` (`scripts/roles_config.php:286`) sin consumidores.
3. **Sincronización parcial de `usuario_rol_asignacion` al cambiar `estado_inscripcion`:**
   - `InscripcionCursoService` (`app/Services/InscripcionCursoService.php`) asigna el rol `Estudiante` en `create()` y lo revoca en `delete()`, pero su método `update()` no sincroniza cambios de estado.
   - `Admin\InscripcionCursoController` (`~L394`) e `IntranetService` (`~L961`, `L967`) actualizan `estado_inscripcion` directamente sin sincronizar `usuario_rol_asignacion`.
4. **Acoplamiento potencial de la lectura histórica al rol activo o perfil actual:**
   - Cuando un curso cierra o finaliza, el rol `Estudiante` debe **vencer/revocarse**, manteniendo el acceso de solo lectura de forma trazable a través de `inscripcion_curso`, incluso si el usuario deja de ser estudiante activo y pasa luego a ser docente o colaborador.

**Objetivo de Fase 3:** Usar **un único rol `Estudiante`** en `curso.id_contexto` (vigente solo mientras la inscripción está `INSCRITO` en curso activo), **vencer ese rol** cuando el curso termina/cierra o la inscripción pasa de estado, sostener la **lectura histórica perpetua en `inscripcion_curso`** y enrutar toda mutación estudiantil por las 3 fronteras (RelBAC + pertenencia + dominio).

---

## 2. Arquitectura Confirmada

En lugar de crear roles por actividad ni un segundo rol `Estudiante Histórico`, el ciclo de vida proyecta **un único rol `Estudiante` por `(usuario, curso)` en `curso.id_contexto`**:

| Estado de `inscripcion_curso` | Rol `Estudiante` en `curso.id_contexto` | Lectura histórica | Capacidades de mutación |
| :--- | :--- | :--- | :--- |
| **`INSCRITO`** (curso activo) | **Activo** (`esta_activo = true`) | **Sí** | **Sí**, validadas por RelBAC + propiedad + dominio (`actividades:subir_entregas`, participación en agenda, mensajería estudiantil). |
| **`APROBADO` / `REPROBADO`** (o curso cerrado) | **Vencido / revocado** (`esta_activo = false`, `fecha_fin_real = now()`) | **Sí, perpetua** vía trazabilidad de `inscripcion_curso` (independiente de si el usuario pasa luego a ser profesor) | **No** (rol vencido y curso/inscripción en solo lectura). |
| **`RETIRADO` / `SUSPENDIDO` / `ANULADO`** | **Vencido / revocado** | **[Abierto — definir en Fase 3]** *(si se bloquea lectura completa o se muestra estado mínimo informativo; la fila se conserva siempre)* | **No** |

### Separación de 3 capas en cada endpoint de interacción estudiantil
1. **RelBAC (capacidad formal vigente):** `PermissionValidator` / Policy verifica el permiso de interacción sobre el rol `Estudiante` activo en la jerarquía `curso -> componente -> actividad`, respetando precedencia `DENY` para sanciones individuales.
2. **Propiedad e inscripción:** el controlador/policy verifica `inscripcion_curso` vigente (`estaActiva()`) y pertenencia (`IntegranteGrupo` / `InscripcionComponente`).
3. **Invariante de dominio:** curso abierto (`!$curso->estaCerrado()`), `!yaFueEvaluado()`, `fecha_limite + holgura`.

---

## 3. Plan de Implementación por Etapas

### Etapa A — Catálogo Único del Rol `Estudiante` y Limpieza
1. **Incorporar permisos explícitos de interacción estudiantil** en `scripts/permissions_config.php`:
   - Mantener `actividades:subir_entregas` (ya existe y hereda desde `curso` hacia `actividad`).
   - Definir permisos formales para las mutaciones hoy descubiertas sin choque con `AccesoPortalDocente` / `SeccionesCurso`:
     - Participación en agenda de actividad (ej. `actividades/agenda:participar`).
     - Envío de mensajes estudiantiles en componente/curso (ej. `componentes/mensajeria:enviar` o equivalente estudiantil).
2. **Depurar `scripts/roles_config.php`:**
   - Eliminar el rol fantasma `'Estudiante Participa en Actividad'`.
   - Consolidar en el rol único `'Estudiante'` sus permisos de lectura + interacción estudiantil (sin permisos de gestión docente ni `cursos/unidades:*`).
3. **Regenerar y sanear asignaciones heredadas:**
   - Ejecutar `php scripts/generate_models.php` / `php artisan permissions:sync --verify`.
   - Migración o comando de limpieza que detecte y revoque/elimine cualquier asignación de `'Estudiante'` en contexto `GLOBAL` (solo debe existir en contexto `curso`).

### Etapa B — Puerta Única de Sincronización y Vencimiento del Rol (`estado_inscripcion` -> RelBAC)
1. **Centralizar transiciones en `InscripcionCursoService::syncRelbacProjection(InscripcionCurso $inscripcion)`:**
   - Si `estado_inscripcion === 'INSCRITO'` y `!$curso->estaCerrado()` -> asignar o reactivar el rol `'Estudiante'` en `curso.id_contexto`.
   - Si `estado_inscripcion !== 'INSCRITO'` (incluyendo `APROBADO`, `REPROBADO`, `RETIRADO`, `SUSPENDIDO`, `ANULADO`) o `$curso->estaCerrado()` -> vencer/revocar el rol `'Estudiante'` (`esta_activo = false`, `fecha_fin_real = now()`), conservando historial sin borrar filas.
2. **Eliminar updates directos que hoy se saltan el servicio:**
   - Completar `InscripcionCursoService::update()` para disparar `syncRelbacProjection()`.
   - Enrutar `Admin\InscripcionCursoController` (`~L394`) e `IntranetService` (`~L961`, `L967`) a través de `InscripcionCursoService` (evitando `update()` masivo silencioso sin sincronización).
3. **Conectar cierre de curso y egreso:**
   - Garantizar que `Curso::cerrarPorFirmaExterna()` / transición de cierre venza también los roles `Estudiante` del curso y pase las inscripciones activas al estado final que corresponda sin borrar su trazabilidad histórica.
4. **Resolver decisión abierta de `RETIRADO` / `SUSPENDIDO` / `ANULADO`:**
   - Confirmar al iniciar Fase 3 si estos estados tienen bloqueo total de lectura en portal estudiante o vista informativa acotada antes de ajustar `InscripcionCurso::deLectura()` / `CourseController::index()`.

### Etapa C — Adopción de RelBAC en Interacción + Lectura Histórica Desacoplada del Rol Vigente
1. **Interacción (escritura — exigir las 3 fronteras):**
   - `app/Http/Controllers/Student/AgendaController.php`:
     - `storeEntrega()` y `destroyEntrega()`: exigir permiso `actividades:subir_entregas` (sensible a `DENY`), inscripción `INSCRITO`, pertenencia a `IntegranteGrupo`, `!$curso->estaCerrado()`, `!yaFueEvaluado()` y `fecha_limite`.
     - `store()` (consultas en agenda): exigir permiso de participación en agenda, inscripción `INSCRITO`, `IntegranteGrupo` y `!$curso->estaCerrado()`.
   - `app/Http/Controllers/Student/MensajeriaController.php`:
     - Exigir permiso estudiantil de envío de mensajes, inscripción `INSCRITO`, pertenencia al componente y `!$curso->estaCerrado()`.
2. **Lectura histórica trazable aunque el usuario cambie de rol o perfil:**
   - Verificar que todas las pantallas de consulta histórica (`Student\CourseController`, `ActivityController`, `ProgramaController`, `CalendarioController`, `DashboardController`, `ProgramaPdfController`, `CursoPolicy::verArchivosBiblioteca()`) autoricen lectura exclusivamente desde la trazabilidad de `inscripcion_curso` válida (`INSCRITO`, `APROBADO`, `REPROBADO`), **sin exigir que el rol `Estudiante` siga activo** y **sin bloquear a usuarios que posteriormente hayan adquirido rol/ficha docente**.
3. **Frontend (UI solo lectura cuando vence el rol o cierra el curso):**
   - Asegurar que el flag combinado de solo lectura (`solo_lectura || curso.esta_cerrado || sinPermisoInteraccion`) oculte/deshabilite formularios de entrega, agenda y mensajería cuando el rol venció o existe un `DENY`.

### Etapa D — Verificación Formal y Auditoría Automatizada
1. **Comando `php artisan permissions:verify-inscripciones` (`--fix` opcional):**
   - Verificar `0` asignaciones de `Estudiante` en `GLOBAL`.
   - Verificar que exactamente las filas `INSCRITO` en cursos abiertos tengan rol `Estudiante` activo, y que cursos cerrados o inscripciones finalizadas/retiradas tengan el rol vencido (`esta_activo = false`) sin perder `inscripcion_curso`.
2. **Suite PHPUnit de Fase 3:**
   - Alumno `INSCRITO` en curso activo puede leer y mutar; con `DENY` en un permiso específico conserva lectura pero recibe `403` en esa mutación (sin afectar otros cursos).
   - Alumno cuyo curso cerró o pasó a `APROBADO`/`REPROBADO` tiene el rol `Estudiante` vencido, conserva `200` en lectura histórica completa y recibe `403` en entregas, agenda y mensajería.
   - Usuario ex-estudiante (con rol `Estudiante` vencido) que luego adquiere rol docente en otro curso sigue accediendo en solo lectura a sus cursos históricos aprobados/cerrados, sin interferencias en su portal docente.
   - Cambio de estado por `Admin\InscripcionCursoController` e `IntranetService` sincroniza/vence/reactiva el rol automáticamente.

---

## 4. Criterios de Aceptación (DoD — Fase 3)

- [ ] Existe un único rol `Estudiante` (sin `Estudiante Participa en Actividad` ni asignaciones en `GLOBAL`), y `permissions:sync --verify` pasa en verde.
- [ ] Todo cambio de `estado_inscripcion` y cierre de curso pasa por la puerta única que activa o vence `Estudiante` en `usuario_rol_asignacion`.
- [ ] Todo endpoint de escritura en `Student\AgendaController` y `Student\MensajeriaController` valida las 3 fronteras (RelBAC + inscripción/propiedad + curso abierto/dominio).
- [ ] Un estudiante con curso terminado/cerrado mantiene lectura histórica trazable vía `inscripcion_curso` incluso tras convertirse en docente en otros cursos.
- [ ] Definida e implementada la regla explícita de lectura para `RETIRADO` / `SUSPENDIDO` / `ANULADO`.
- [ ] `php artisan permissions:verify-inscripciones` reporta `0` discrepancias y la suite PHPUnit + build frontend pasan en verde.
