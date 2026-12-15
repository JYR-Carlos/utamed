# Mapa de Archivos Modificados y Creados — FEAT-05.6 (Curso Cerrado Solo Lectura y EXAMEN Estudiante)

- **Feature / Tarjeta Trello:** `FEAT-05.6` (#241)
- **Rama:** `feat/actas-policies-y-revision-cola`
- **Criterio de exenciones (`EnsureCursoAbierto`):** Se mantienen habilitadas las lecturas, exportaciones PDF/CSV, verificación externa del acta, marcado de lectura de agenda (`marcarLeida`) y la acción de **copiar/replicar desde** un curso cerrado tomado como origen (`copiar` / `replicar`). Todas las escrituras sobre el curso cerrado quedan bloqueadas tanto en backend (`EnsureCursoAbierto`, policies y servicios) como deshabilitadas/ocultadas en la UI bajo un banner informativo unificado (`CursoCerradoBanner`).

---

## Resumen Cuantitativo

- **Backend (Servicios, Resources y Presenters):** 6 archivos modificados
- **Backend (Controladores):** 18 archivos modificados
- **Frontend (Banner compartido y Tipos TypeScript):** 1 archivo nuevo + 7 archivos modificados
- **Frontend (Docente, Ayudante y Jefe de Carrera):** 26 archivos modificados
- **Frontend (Administración):** 14 archivos modificados
- **Frontend (Portal Estudiante y Calendario):** 24 archivos modificados
- **Tests y Documentación:** 1 test nuevo + 2 archivos de documentación (`TODO.md` + este mapa)

---

## 1. Backend — Servicios, Resources y Presenters

| Estado | Archivo | Cambio aplicado |
| :--- | :--- | :--- |
| Modificado | `app/Services/UserCoursesService.php` | Selecciona `estado_interno`, `estado_acta` y `fecha_cierre` y expone `esta_cerrado` y `fecha_cierre` en `getDocenteCourses()`, `getEstudianteCourses()` y `getAyudanteCourses()`. |
| Modificado | `app/Http/Resources/CursoResource.php` | Expone `fecha_cierre` en ISO8601 junto a `esta_cerrado`. |
| Modificado | `app/Services/SyllabusViewerPresenter.php` | Añade `esta_cerrado` y `fecha_cierre` en `cabeceraCurso()`. |
| Modificado | `app/Services/SyllabusWizardPresenter.php` | Retorna `[]` en `seccionesEditables()` cuando `$curso->estaCerrado()`. |
| Modificado | `app/Services/Student/ResumenActividadesEstudiante.php` | Añade `$soloAbiertos` a `componentesDelEstudiante()`; filtra cursos cerrados en `proximasAVencer()` preservando `calendarioDelPeriodo()`. |
| Modificado | `app/Services/MensajeriaService.php` | Defensa en profundidad: invoca `asegurarAbierto()` sobre el curso en `enviarIndividual()` y `enviarDifusion()`. |

---

## 2. Backend — Controladores

### Docente, Ayudante y Jefe de Carrera

| Estado | Archivo | Cambio aplicado |
| :--- | :--- | :--- |
| Modificado | `app/Http/Controllers/Docente/DocenteCursoController.php` | Incluye `esta_cerrado` y `fecha_cierre` en `index()`, `show()`, `docentes()`, `biblioteca()`, `gestion()` y `gestionGrupos()`, forzando `editable: false` si está cerrado. |
| Modificado | `app/Http/Controllers/Docente/DocenteActivityController.php` | Expone `esta_cerrado`/`fecha_cierre` en `propsListaActividades()`, `centroCalificaciones()`, `agendaGrupo()` y `showMensajesCurso()`, y restringe `puede_editar_rubrica` en `showEvaluacion()`. |
| Modificado | `app/Http/Controllers/Docente/AsistenciaController.php` | Expone `esta_cerrado`/`fecha_cierre` en `centro()` y `curso_esta_cerrado`/`fecha_cierre` en `index()`. |
| Modificado | `app/Http/Controllers/Concerns/GestionaMensajeriaStaff.php` | Expone `esta_cerrado` y `fecha_cierre` en `datosCurso()` (compartido entre Docente y Ayudante). |
| Modificado | `app/Http/Controllers/Docente/DelegacionPermisosController.php` | Expone `esta_cerrado` y `fecha_cierre` en `index()`. |
| Modificado | `app/Http/Controllers/Docente/DocenteUnidadController.php` | Expone `esta_cerrado` en el payload de `curso` en `index()`. |
| Modificado | `app/Http/Controllers/Docente/CursoPermisosController.php` | Agrega `esta_cerrado` en `syllabusIndex()` y `componenteIndex()`. |
| Modificado | `app/Http/Controllers/Administrativo/ProgramaController.php` | En `show()` limita `canEdit` cuando está cerrado; en `edit()` redirige a `show` con flash error; mantiene `show()` y `pdf()` operativas. |
| Modificado | `app/Http/Controllers/Ayudante/CourseController.php` | Expone `esta_cerrado` y `fecha_cierre` en `index()` y `show()`. |
| Modificado | `app/Http/Controllers/Ayudante/ProgramaController.php` | Redirige en `edit()` y fuerza `esta_cerrado`, `fecha_cierre` y `mode => 'view'` en `renderProgramaView()` cuando el curso está cerrado. |
| Modificado | `app/Http/Controllers/Docente/JefeCarreraController.php` | Incluye `esta_cerrado` y `fecha_cierre` en `mapCursoSeguimiento()`. |

### Administración

| Estado | Archivo | Cambio aplicado |
| :--- | :--- | :--- |
| Modificado | `app/Http/Controllers/Admin/CursoController.php` | Filtra `->abiertos()` en `previewSincronizarMasivo()`. |
| Modificado | `app/Http/Controllers/Admin/InscripcionCursoController.php` | Incluye `esta_cerrado` y `fecha_cierre` en `index()` (selector y roster) y restringe `create()` con `Curso::abiertos()`. |
| Modificado | `app/Http/Controllers/Admin/ProgramaController.php` | Añade `estaCerrado`/`fechaCierre` en `indexByCurso()`, `esta_cerrado` en `index()`, y `esta_cerrado`/`fecha_cierre` en `syllabusIndex()`. |

### Portal Estudiante

| Estado | Archivo | Cambio aplicado |
| :--- | :--- | :--- |
| Modificado | `app/Http/Controllers/Student/CourseController.php` | Expone `esta_cerrado` y `fecha_cierre` en `formatCurso()` y `show()`. |
| Modificado | `app/Http/Controllers/Student/ActivityController.php` | Expone `esta_cerrado`, `fecha_cierre` y `es_examen` en `show()`, y habilita `rubrica()` para `esEvaluacionNumerica()` (`EXAMEN` responde HTTP `200`). |
| Modificado | `app/Http/Controllers/Student/AgendaController.php` | Manejo null-safe `$actividad->fecha_limite?->copy()` en `storeEntrega()` y `destroyEntrega()`, y re-lanza `CursoCerradoException` fuera del `try/catch`. |
| Modificado | `app/Http/Controllers/Student/DashboardController.php` | Expone `esta_cerrado` y `fecha_cierre` en el listado de cursos del dashboard. |

---

## 3. Frontend — Banner Compartido y Tipos TypeScript

| Estado | Archivo | Cambio aplicado |
| :--- | :--- | :--- |
| Nuevo | `resources/js/components/curso/CursoCerradoBanner.svelte` | Banner reutilizable de solo lectura con variantes `'inst'` (Staff/Admin) y `'dm'` (Estudiante), fecha de cierre y enlace opcional al acta. |
| Modificado | `resources/js/types/index.d.ts` | Añade `esta_cerrado` y `fecha_cierre` en `Curso` y `SidebarCourse`. |
| Modificado | `resources/js/types/admin.types.ts` | Añade `esta_cerrado` y `fecha_cierre` en `Curso`. |
| Modificado | `resources/js/types/centro-docente.ts` | Añade `esta_cerrado` y `fecha_cierre` en `CursoCentro`. |
| Modificado | `resources/js/modules/resources/inscripcion/types/inscripcion.types.ts` | Añade `esta_cerrado` y `fecha_cierre` en `CursoItem`. |
| Modificado | `resources/js/lib/actividadAlumno.ts` | Añade `es_examen?: boolean` a `ActividadAlumno`. |
| Modificado | `resources/js/lib/plazoAlumno.ts` | Añade `es_examen?: boolean` a `ActividadPorVencer`. |
| Modificado | `resources/js/modules/resources/calendario/types.ts` | Extiende `CalendarEvento.tipo_actividad` para incluir `'EXAMEN'`. |

---

## 4. Frontend — Docente, Ayudante y Jefe de Carrera

| Estado | Archivo | Cambio aplicado |
| :--- | :--- | :--- |
| Modificado | `resources/js/layouts/CursoDocenteLayout.svelte` | Renderiza `CursoCerradoBanner` transversal y badge `Cerrado` en cabecera del layout de curso (con prop `ocultarBannerCerrado`). |
| Modificado | `resources/js/pages/docente/Acta.svelte` | Pasa `ocultarBannerCerrado={true}` al layout para evitar duplicar el aviso propio del panel de acta. |
| Modificado | `resources/js/pages/docente/Actividades.svelte` | Oculta/deshabilita creación, edición, visibilidad, holguras, eliminación, gestión de grupos y propagación cuando el curso está cerrado (preservando copia hacia otros cursos). |
| Modificado | `resources/js/pages/docente/Activities/components/ActividadDetalle.svelte` | Pasa modo solo lectura a gestión de grupos, enunciado, notas individuales y edición de rúbrica. |
| Modificado | `resources/js/pages/docente/Activities/Agenda/AgendaDocente.svelte` | Bloquea calificación, feedback, cambios de nota y oculta formulario de respuesta manteniendo lectura de hilo y verificación de lectura. |
| Modificado | `resources/js/pages/docente/Activities/Agenda/AgendaGrupoModal.svelte` | Propaga `soloLectura` desde `curso.esta_cerrado`. |
| Modificado | `resources/js/pages/docente/Activities/components/EntregasModal.svelte` | Mantiene descarga/previsualización en modo solo lectura. |
| Modificado | `resources/js/pages/docente/Activities/RubricaEditor.svelte` | Fuerza vista `preview` no editable cuando `soloLectura` está activo. |
| Modificado | `resources/js/pages/docente/Calificaciones.svelte` | Muestra banner y badge de curso cerrado e inhabilita guardado de evaluaciones y ajustes en línea. |
| Modificado | `resources/js/pages/docente/Asistencia.svelte` | Muestra banner/badge de curso cerrado y bloquea creación, edición y eliminación de sesiones manteniendo exportación CSV. |
| Modificado | `resources/js/pages/docente/components/AsistenciaPanel.svelte` | Prop `soloLectura` que oculta controles de nueva clase, marcado masivo y acciones de fila. |
| Modificado | `resources/js/pages/docente/CursoDetalle.svelte` | Indica estado cerrado en resumen del curso. |
| Modificado | `resources/js/components/mensajeria/BandejaStaff.svelte` | Bloquea envío de mensajes individuales y difusiones mostrando aviso de solo lectura. |
| Modificado | `resources/js/pages/docente/Mensajeria.svelte` | Pasa `soloLectura` desde `curso.esta_cerrado` a `BandejaStaff`. |
| Modificado | `resources/js/pages/ayudante/Mensajeria.svelte` | Pasa `soloLectura` desde `curso.esta_cerrado` a `BandejaStaff`. |
| Modificado | `resources/js/pages/docente/MensajesCurso.svelte` | Deshabilita envío de mensajes/feedback al hilo de actividades cuando el curso está cerrado. |
| Modificado | `resources/js/pages/docente/Gestion.svelte` | Oculta mutaciones administrativas y muestra acceso/estado de acta cerrada. |
| Modificado | `resources/js/pages/docente/GestionGrupos.svelte` | Oculta creación, asignación y eliminación de grupos en curso cerrado. |
| Modificado | `resources/js/pages/docente/DocentesCurso.svelte` | Bloquea cambios de docentes/ayudantes del equipo en modo solo lectura. |
| Modificado | `resources/js/pages/docente/DelegacionPermisosCurso.svelte` | Bloquea cambios masivos y toggles cuando `curso.esta_cerrado === true`. |
| Modificado | `resources/js/components/docente/permisos/GrupoPermisosMatriz.svelte` | Respeta `soloLectura` deshabilitando interruptores de permisos. |
| Modificado | `resources/js/components/docente/permisos/ModulosProgramaCell.svelte` | Deshabilita selección de módulos de syllabus en solo lectura. |
| Modificado | `resources/js/pages/docente/Programa.svelte` | Bloquea edición, envío y aprobaciones locales mediante `!estaCerrado` (evita bypass por permisos cacheados) y mantiene exportación PDF. |
| Modificado | `resources/js/pages/docente/SyllabusWizard.svelte` | Muestra banner cerrado e impide guardar cambios si se abre un syllabus de curso cerrado. |
| Modificado | `resources/js/pages/docente/Biblioteca.svelte` | Oculta subida/eliminación de bibliografía en cursos cerrados manteniendo descargas. |
| Modificado | `resources/js/pages/ayudante/Courses/Show.svelte` | Muestra banner de curso cerrado e inhabilita escritura desde la ficha de ayudante. |
| Modificado | `resources/js/pages/jefe-carrera/Seguimiento.svelte` | Marca cursos cerrados en seguimiento de Jefe de Carrera como solo lectura. |

---

## 5. Frontend — Administración

| Estado | Archivo | Cambio aplicado |
| :--- | :--- | :--- |
| Modificado | `resources/js/components/custom/admin/DataTable.svelte` | Añade soporte para `isEditDisabled` por fila. |
| Modificado | `resources/js/modules/resources/curso/components/cursoListAdmin.svelte` | Deshabilita botón editar y eliminación para cursos cerrados, manteniendo botón/acción copiar como origen e inspección de equipo/acta. |
| Modificado | `resources/js/pages/admin/Cursos.svelte` | Muestra banner cerrado en vistas/acciones de edición y bloquea mutaciones sobre cursos cerrados. |
| Modificado | `resources/js/modules/resources/curso/components/cursoSlideOver.svelte` | Muestra `CursoCerradoBanner` y oculta edición de ficha y equipo manteniendo enlaces al acta y copia. |
| Modificado | `resources/js/modules/resources/curso/components/courseTeamModal.svelte` | Mantiene lectura del equipo y deshabilita asignaciones/eliminaciones en curso cerrado. |
| Modificado | `resources/js/pages/admin/InscripcionesCursos.svelte` | Muestra banner de solo lectura e impide nuevas inscripciones o cambios de estado en el curso seleccionado cerrado. |
| Modificado | `resources/js/modules/resources/inscripcion/components/rosterTable.svelte` | Oculta transiciones de estado (`RETIRADO`, `SUSPENDIDO`, etc.) cuando el curso está cerrado. |
| Modificado | `resources/js/modules/resources/inscripcion/components/cursoSelector.svelte` | Indica badge de curso cerrado en selector administrativo de cursos. |
| Modificado | `resources/js/pages/admin/EditInscripcionCurso.svelte` | Muestra banner de curso cerrado y deshabilita edición directa de la inscripción. |
| Modificado | `resources/js/pages/admin/Syllabus.svelte` | Deshabilita edición/instanciación hacia cursos cerrados manteniendo réplica desde origen cerrado. |
| Modificado | `resources/js/pages/admin/Programas_New.svelte` | Integra estado cerrado en listado/acciones de programas. |
| Modificado | `resources/js/modules/resources/programa/components/ProgramasListView.svelte` | Deshabilita aprobación/rechazo/edición de programas en cursos cerrados. |
| Modificado | `resources/js/modules/resources/programa/components/ProgramaActionButtons.svelte` | Deshabilita botones de mutación según estado cerrado del curso. |
| Modificado | `resources/js/pages/admin/Programas.svelte` | Marca programas de cursos cerrados como solo lectura. |

---

## 6. Frontend — Portal Estudiante (`EXAMEN` y Solo Lectura) y Calendario

| Estado | Archivo | Cambio aplicado |
| :--- | :--- | :--- |
| Modificado | `resources/js/components/student/dm/TipoActividad.svelte` | Incorpora prop `esExamen` y estilo diferenciado (`Examen`) sin caer en `Formativa`. |
| Modificado | `resources/js/components/student/dm/LeyendaActividad.svelte` | Añade ítem `Examen` en la leyenda de colores. |
| Modificado | `resources/js/pages/student/Activities/ActividadesView.svelte` | Propaga `esExamen` al listado, tarjetas, pestañas y filtros del curso. |
| Modificado | `resources/js/pages/student/Courses/components/CursoProximasEntregas.svelte` | Muestra badge `Examen` en próximas entregas. |
| Modificado | `resources/js/pages/student/Courses/components/CursoCalendario.svelte` | Colorea y etiqueta eventos de tipo `EXAMEN` en calendario del curso. |
| Modificado | `resources/js/components/student/inicio/SemanaAlumno.svelte` | Muestra badge `Examen` en vista semanal del dashboard alumno. |
| Modificado | `resources/js/components/student/inicio/DestacadaDelDia.svelte` | Etiqueta `Examen` en tarjeta destacada del día. |
| Modificado | `resources/js/components/student/inicio/VencidasModal.svelte` | Distingue `Examen` en modal de plazos vencidos. |
| Modificado | `resources/js/pages/student/Activities/components/ActividadEncabezado.svelte` | Muestra badge `Examen` en cabecera de actividad del alumno. |
| Modificado | `resources/js/modules/resources/calendario/components/EventPill.svelte` | Distingue visualmente píldoras de `EXAMEN` en el módulo de calendario compartido. |
| Modificado | `resources/js/modules/resources/calendario/components/ItemCard.svelte` | Etiqueta `Examen` en tarjetas de evento del módulo calendario. |
| Modificado | `resources/js/pages/student/Courses/Show.svelte` | Renderiza `CursoCerradoBanner` (`variante="dm"`) y propaga `estaCerrado` a `CursoMensajeria`. |
| Modificado | `resources/js/pages/student/Courses/components/CursoEncabezado.svelte` | Agrega píldora `Curso cerrado · Solo lectura` bajo el encabezado nocturno del curso. |
| Modificado | `resources/js/pages/student/Courses/components/CursoMensajeria.svelte` | Oculta el formulario de envío y muestra aviso de solo lectura en conversaciones cerradas. |
| Modificado | `resources/js/pages/student/Activities/Index.svelte` | Renderiza `CursoCerradoBanner`, soporta `es_examen`, bloquea entregas/consultas/edición/borrado y oculta modal de entrega cuando el curso está cerrado. |
| Modificado | `resources/js/pages/student/Activities/components/ActividadEntrega.svelte` | Ajusta píldora de estado, oculta botones de carga/reemplazo/borrado y reemplaza invitación de escritura en cursos cerrados. |
| Modificado | `resources/js/pages/student/Activities/components/ActividadAgendaResumen.svelte` | Cambia CTA a `Ver consultas` y copy de estado en cursos cerrados. |
| Modificado | `resources/js/pages/student/Activities/Agenda/Agenda.svelte` | Reemplaza el formulario de envío por aviso de solo lectura manteniendo el historial visible. |
| Modificado | `resources/js/pages/student/Activities/Agenda/AgendaHiloAlumno.svelte` | Ajusta estado vacío para no invitar a escribir cuando `soloLectura` es verdadero. |
| Modificado | `resources/js/pages/student/Activities/Agenda/Entrega.svelte` | Valida `$page.props.flash?.error` antes de marcar `paso = 'exito'` frente a redirecciones Inertia bloqueadas (HTTP `423` -> `302`). |
| Modificado | `resources/js/pages/student/Courses/Index.svelte` | Agrega píldora `Solo lectura` en cursos cerrados del semestre actual y tipa `esta_cerrado`. |
| Modificado | `resources/js/components/student/inicio/TarjetaCurso.svelte` | Agrega píldora `Solo lectura` cuando `esta_cerrado === true`. |
| Modificado | `resources/js/pages/student/Dashboard.svelte` | Tipa `esta_cerrado`/`fecha_cierre` en props y pasa `esta_cerrado` a `TarjetaCurso`. |
| Modificado | `resources/js/pages/student/Mensajes.svelte` | Filtra cursos cerrados del selector "¿Quieres escribir un mensaje nuevo?". |

---

## 7. Tests y Documentación

| Estado | Archivo | Cambio aplicado |
| :--- | :--- | :--- |
| Nuevo | `tests/Feature/Curso/ModoSoloLecturaYExamenEstudianteTest.php` | Cobertura Pest para exposición de `esta_cerrado`/`fecha_cierre` (Docente, Admin, Ayudante, Estudiante), visibilidad/nota/rúbrica `200`/entrega sin fecha de `EXAMEN` en Estudiante y bloqueo en `MensajeriaService::enviarIndividual()`. |
| Modificado | `docs/Business_Logic/actas/TODO.md` | Marca como completados (`[x]`) los dos ítems finales de `FEAT-05.6` en la sección 5. |
| Nuevo | `docs/Business_Logic/actas/archivos_modificados_curso_cerrado.md` | Documento de trazabilidad con el mapa completo de archivos tocados/creados para revisión. |

---

## Verificación Ejecutada

1. **Pest — Suite `tests/Feature/Curso/` (puerto PostgreSQL `15432`, sin modificar `phpunit.xml`):**
   - `75 passed (1043 assertions)` en `7.77s`, incluyendo los 3 tests de `ModoSoloLecturaYExamenEstudianteTest` (`292 assertions`).
2. **Pest — Suite combinada `tests/Feature/Curso/ tests/Feature/Student/` (puerto PostgreSQL `15432`):**
   - `124 passed, 4 skipped, 14 failed` sobre BD de desarrollo: todas las suites de `Curso/` y las pruebas independientes de `Student/` pasaron sin fallos. Las 14 fallas corresponden únicamente a fixtures preexistentes de `ActividadFeedbackTest` (2), `EvaluacionFormativaEstudianteTest` (2), `ResumenActividadesEstudianteTest` (8) y `VistoAgendaTest` (2) que intentan borrar/asumir estado limpio sobre filas vivas preexistentes en la BD de desarrollo (`evaluacion.fk_agenda` y `lectura_agenda` en `15432`).
3. **Frontend Vite Build (`npm run build`):**
   - Exited `0` (`built in 35.75s`).
4. **Svelte / TypeScript Check (`npm run svelte:check`):**
   - `0` errores nuevos en archivos creados o modificados por `FEAT-05.6` (quedan 15 errores preexistentes del repositorio en bloques no modificados).
