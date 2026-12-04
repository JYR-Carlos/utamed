# 07. Respuesta a la revisión de la Fase 2

Respuesta a las notas de revisión de la rama `feat/permisos-fase-2-sin-ficha-docente`, que se hicieron sobre `094916fe`. Atiende los cuatro puntos, cada uno en su propio commit sobre la misma rama:

| Punto | Commit |
| :--- | :--- |
| 1. Delegar la nómina | `e7008437` |
| 2. Deprecar `cursos/unidades:*` | `603d5106` |
| 3. Biblioteca del alumno colaborador | `692bc392` |
| 4. Lectura histórica del alumno | `ce5b399e` |

Además se agregaron un runbook para llevar todo el bloque de permisos a producción (`bf10c54b`) y la detección de roles globales en el script de auditoría.

---

## 1. La nómina vuelve a la matriz delegable

**Como se sugirió**, con un ajuste: la matriz expone **sólo `componentes/inscripciones:ver`**, en el grupo «Estudiantes», y la pantalla de delegación lo rotula «Ver nómina de estudiantes».

- Dado en el contexto del curso, el permiso alcanza a todos sus componentes. Dado en un componente, alcanza sólo a ése. Con él se cubren los dos niveles, y agregar `cursos/inscripciones:ver` daría dos casillas para lo mismo.
- `inscribir_alumnos` y `eliminar_inscripciones` siguen fuera de la delegación.
- Ver la nómina ahora abre el portal docente (`AccesoPortalDocente`), porque tiene una pantalla propia. Por la misma razón cuenta como permiso de gestión: no se le puede dar a un alumno en el curso que cursa.

Archivos: `CoursePermissionGraph`, `AccesoPortalDocente`, `resources/js/utils/permisos.ts`.

## 2. `cursos/unidades:*` deprecado por completo

**Como se sugirió**, con dos diferencias de método.

Se quitaron:
- el bloque `cursos.unidades` de `permissions_config.php`;
- esos permisos de los roles Docente Titular, Docente Visualizador, Ayudante Visualizar Curso y Estudiante;
- el mapeo `curso.unidad` de `generate_models.php`;
- los casos `CURSOS_UNIDADES_*` del enum y sus entradas en `permission-context-metadata.php`;
- `IsDocenteTitular`, `UnidadPolicy`, `BaseUnidadPolicy` y `DocenteUnidadController`, que no tenían rutas, alias ni otros consumidores, junto con su registro en `AuthServiceProvider`;
- las menciones en los comentarios de `AccesoPortalDocente` y `CoursePermissionGraph`.

Las dos diferencias:

- **`Permissions.php` y los metadatos se editaron a mano, sin correr `generate_models.php`.** El generador también reescribe los modelos y las policies base a partir de la base de datos local. El resultado es el mismo que daría el generador para estos dos archivos.
- **En vez de `php artisan permissions:sync`, una migración: `28_deprecar_permisos_cursos_unidades`.** El sync sólo inserta en el catálogo, nunca borra. El código lee los slugs de la base de datos con `Permissions::from()`, así que una fila que el enum ya no conozca hace que respondan 500 las pantallas de roles, de equipo del curso y de delegación.
  - Lleva el número 28 porque la rama de actas ocupa la 26 y la 27 y llega antes a `main`.
  - La migración borra, en este orden por las FK `RESTRICT`, los permisos de los roles, los permisos especiales y el catálogo.
  - Antes de borrar un permiso especial lo deja en el log.
  - `down()` repone el catálogo y los permisos de los roles, pero no los permisos especiales.
  - Código y migración tienen que desplegarse juntos.

La auditoría de producción del 2026-12-01 no encontró ningún permiso especial con esos slugs, así que la migración no le quita nada a nadie.

## 3. Biblioteca: dos puertas

**Como se sugirió.** `CursoPolicy::verArchivosBiblioteca()` abre la Biblioteca por cualquiera de dos caminos:

1. **El alumno del curso**, con inscripción de lectura: INSCRITO, APROBADO o REPROBADO (punto 4).
2. **La sección Biblioteca del curso** (`SeccionesCurso::BIBLIOTECA`), que respeta los permisos delegados en el curso y sus componentes sin exigir ficha docente.

Se conservó una protección. Quien es sólo alumno (sin ficha docente) pasa la segunda puerta únicamente en los cursos de su portal docente, es decir, donde recibió permisos de gestión. Así, un rol «Estudiante» puesto por error en el contexto global, que trae `cursos:ver`, sigue sin abrir la Biblioteca de todos los cursos (OBS-46).

Sobre la nota de corregir esas asignaciones: en producción el rol Estudiante sólo está asignado en contextos de curso y de componente; no hay ninguno en el contexto global. La protección queda como red por si algún ambiente lo trae.

Test: `SubidaBibliografiaPermisoTest` cubre los dos casos. El alumno que colabora en otro curso descarga los archivos, cuando antes recibía 403. El rol Estudiante global sigue sin abrir cursos ajenos.

## 4. Lectura histórica y escritura sólo mientras cursa

**Como se sugirió.** `InscripcionCurso` define:
- la constante `ESTADOS_LECTURA` (INSCRITO, APROBADO, REPROBADO), con su scope `deLectura()`;
- la constante `ESTADO_ACTIVO` (INSCRITO), con su scope `activa()` y el método `estaActiva()`.

**Lectura.** Todas las pantallas de la lista pasaron de `'INSCRITO'` a `deLectura()`:
- ficha y listado del curso;
- actividad;
- programa y su PDF;
- dashboard;
- calendario;
- perfil;
- buzón;
- resumen de actividades;
- Biblioteca.

`UserCoursesService` también filtra así el menú lateral.

**Escritura.** Sólo INSCRITO. Con el curso terminado, estas acciones responden 403:
- en `AgendaController`, las consultas (`store`) y la entrega y su retiro (`storeEntrega` y `destroyEntrega`). Las tres validan, en un único método, que el alumno integre el grupo y tenga la inscripción activa;
- en `MensajeriaController`, el envío de mensajes del curso.

**«Mis cursos».** Ya no lista RETIRADO, SUSPENDIDO ni ANULADO, que antes llevaban a un 403. Los cursos APROBADO y REPROBADO aparecen con su etiqueta.

**Pantallas.** La ficha y la actividad reciben `solo_lectura`: no muestran los botones de subir ni de eliminar entrega, ni el campo para escribir en la agenda o la mensajería. En su lugar aparece una nota que explica por qué.

Los grupos individuales se siguen creando sólo para inscripciones activas.

Hoy nada escribe APROBADO ni REPROBADO; este comportamiento empieza a regir cuando lleguen las actas.

Test: `CursoTerminadoSoloLecturaTest`.

---

## Producción

`produccion` no tiene el bloque de permisos: lo sacó el revert `5a589bea` (2026-11-26). Para llevarlo hay que revertir ese revert y unir `main`, como se explica en `produccion/RUNBOOK_BLOQUE_PERMISOS.md`.

El runbook ensaya las migraciones 24, 25 y 28 sobre una copia de producción, corre la auditoría antes y después, y fija los criterios para desplegar.

La auditoría de producción encontró **una asignación de «Docente Titular» en el contexto global**:
- Con el bloque desplegado, esa persona podría abrir, calificar y gestionar cualquier curso entrando por URL.
- No aparece en ningún listado, porque el portal docente no lista cursos desde el contexto global.
- `scripts/auditar_permisos_prod.php` ahora la identifica, en la sección 1b (roles en contexto global) y 1c (permisos especiales en contexto global).
- El runbook la trata como **bloqueante**: hay que quitar esa asignación, o moverla a los cursos que correspondan, antes de desplegar.
