# Ciclo de Vida Documental del Curso y Proyección en Permisos (RelBAC)

> **Estado:** Especificación de arquitectura y lógica de negocio objetivo (**Fase 3 — diferida post-integración `main` ↔ `permisos-fase-2`**).
> **Lo ya implementado en `main`:** congelamiento al cierre (`BloqueaSiCursoCerrado`) y revocación operativa de `usuario_rol_asignacion` / `usuario_permiso_especial` para el equipo docente con lectura histórica.
> **Lo pendiente (este documento):** unificar la proyección formal del ciclo de vida del **estudiante** (`Estudiante` vigente vs vencido/revocado + lectura histórica trazable por `inscripcion_curso`) y enrutar sus mutaciones por RelBAC.
> Se complementa con el modelo de cierre y actas oficiales en [actas.md](../actas/actas.md).

---

## 1. Principios Rectores

El modelo de autorización de UTAMED descansa sobre tres principios no negociables:

1. **Identidad única sin estamentos rígidos:**
   No existen "roles de persona" excluyentes a nivel de sistema. Toda persona es simplemente un `Usuario` que puede actuar con distintos sombreros según el contexto y a lo largo del tiempo: el mismo usuario puede ser estudiante en el Curso A y docente en el Curso B, o cursar hoy una asignatura y años después convertirse en profesor. La restricción de conflicto de interés impide gestionar o evaluar un curso donde mantiene una inscripción estudiantil activa.

2. **Estrictitud y verificabilidad formal en acciones vivas:**
   Toda capacidad operativa de mutación o colaboración sobre un curso, componente o actividad debe estar declarada formalmente en el sistema de permisos (RelBAC). Ningún controlador debe otorgar poderes implícitos de escritura u operación basados únicamente en pertenecer a una tabla sin consultar al motor de permisos.

3. **Un solo rol operativo que vence; la historia vive en la inscripción:**
   El ciclo de vida documental de un curso y de cada inscripción vive en el dominio académico (`curso.estado_interno`, firma oficial del acta en Intranet y `inscripcion_curso.estado_inscripcion`). Mientras un estudiante cursa activamente, se le proyecta **un único rol (`Estudiante`)** en el contexto del curso. Cuando el curso termina, se cierra o cambia el estado de la inscripción, **ese rol vence/se revoca**; la consulta histórica perpetua en modo solo lectura queda respaldada de forma trazable por su registro en `inscripcion_curso`.

---

## 2. Jerarquía de Contextos y Eficiencia de Proyección

En UTAMED la jerarquía de contextos académicos es:

```text
Facultad -> Departamento -> Carrera -> Plan -> Curso -> Componente -> Actividad
```

Debido a esta herencia jerárquica:

- Una **única asignación del rol `Estudiante` a nivel de `Curso`** (`curso.id_contexto`) proyecta formalmente los permisos operativos del estudiante hacia el curso y hacia todos sus componentes y actividades descendientes.
- **No se requieren asignaciones de rol por actividad** ni múltiples variantes de rol estudiantil: se mantiene a lo más una fila activa de `Estudiante` en `usuario_rol_asignacion` por cada par `(usuario, curso)`.
- Las excepciones puntuales (por ejemplo, restringir temporalmente una capacidad específica en un curso o actividad concreta) se expresan mediante entradas `DENY` en `usuario_permiso_especial`, que tienen precedencia estricta sobre el rol heredado.

---

## 3. Ciclo de Vida Documental del Curso

Un curso atraviesa dos grandes etapas documentales, determinadas por su relación con la Intranet oficial de la UTA (ver [actas.md](../actas/actas.md)):

```mermaid
stateDiagram-v2
    [*] --> Activo: Creación / Apertura del curso
    Activo --> Activo: Borradores y reenvíos de acta en Intranet
    Activo --> Cerrado: Firma oficial del acta en Intranet (Registraduría)
    Cerrado --> [*]: Archivo histórico perpetuo (solo lectura)
```

### Etapa 1: Curso Activo (Cuaderno de trabajo vivo)
- Mientras el acta del curso no cuente con firma oficial en Intranet, el curso permanece abierto (`estado_interno = 'activo'`).
- El equipo docente y los colaboradores operan según los permisos asignados o delegados en el curso y sus componentes.
- Los estudiantes con inscripción vigente (`INSCRITO`) mantienen el rol `Estudiante` activo en `curso.id_contexto` e interactúan según RelBAC y las reglas de cada actividad.

### Etapa 2: Curso Cerrado (Archivo histórico inmutable)
- En el instante en que el acta queda firmada oficialmente en Intranet y pasa a Registraduría, el curso se considera **definitivamente cerrado** (`estado_interno = 'cerrado'`).
- **Congelamiento absoluto:** nadie —ni estudiantes, ni docentes, ni colaboradores, ni siquiera un SuperAdmin en las Policies protegidas— puede modificar notas, asistencias, entregas, mensajes, agenda ni syllabus del curso.
- **Vencimiento de permisos vivos:** los roles y permisos operativos en `usuario_rol_asignacion` y `usuario_permiso_especial` asociados al árbol del curso se marcan vencidos/inactivos (`esta_activo = false`, `fecha_fin_real = now()`), conservando los registros sin borrado físico.
- El curso queda preservado como **documento histórico de solo lectura** (consultable para trazabilidad académica y utilizable como plantilla limpia para clonar a un período futuro).

---

## 4. Ciclo de Vida de la Inscripción y Proyección en RelBAC

Cada inscripción (`inscripcion_curso`) representa el vínculo histórico y académico de un usuario con un curso específico:

```mermaid
stateDiagram-v2
    [*] --> INSCRITO: Inscripción (Intranet o Admin)
    INSCRITO --> RETIRADO: Retiro / Baja en Intranet
    RETIRADO --> INSCRITO: Re-inscripción (reversible)
    INSCRITO --> SUSPENDIDO: Suspensión administrativa
    SUSPENDIDO --> INSCRITO: Reactivación
    INSCRITO --> ANULADO: Anulación de inscripción
    INSCRITO --> APROBADO: Cierre de curso (aprueba)
    INSCRITO --> REPROBADO: Cierre de curso (reprueba)
```

### Matriz de Proyección Estado -> Rol `Estudiante` y Acceso Histórico

| Estado de `inscripcion_curso` | Rol `Estudiante` en `curso.id_contexto` | Lectura histórica propia | Interacción (mutación de estado) | Observaciones de negocio |
| :--- | :--- | :--- | :--- | :--- |
| **`INSCRITO`** (curso activo) | **Activo** (`Estudiante`) | **Sí** (curso, syllabus, biblioteca, sus notas, su asistencia, sus entregas y mensajes) | **Sí** (subir/gestionar entregas, participar en agenda, enviar mensajes al equipo del componente) | Puede ser restringido individualmente mediante `DENY` en `usuario_permiso_especial` sin retirar al alumno. |
| **`APROBADO` / `REPROBADO`** (o curso cerrado) | **Vencido / revocado** (`esta_activo = false`, `fecha_fin_real = now()`) | **Sí, perpetua y trazable vía `inscripcion_curso`** | **No** (cero permisos activos de escritura o envío) | El acceso histórico sigue funcionando aunque el usuario pierda su vigencia estudiantil y pase a actuar luego como docente o colaborador en la plataforma. |
| **`RETIRADO` / `SUSPENDIDO` / `ANULADO`** | **Vencido / revocado** | **Por definir en Fase 3** *(bloqueo total vs lectura mínima informativa)* | **No** | La fila de `inscripcion_curso` nunca se borra físicamente: conserva trazabilidad y permite reactivar el rol `Estudiante` si el alumno vuelve a `INSCRITO`. |

### Asimetría con el Equipo Docente y Colaboradores

- **Estudiante (datos propios e historia académica):**
  - El rol `Estudiante` gobierna su **vigencia operativa** mientras está `INSCRITO` en un curso activo (incluyendo posibles restricciones puntuales vía `DENY`).
  - Al finalizar el curso (`APROBADO`/`REPROBADO` o cierre), el rol `Estudiante` **vence**, pero su **lectura histórica** permanece trazable desde `inscripcion_curso` (independiente de si el usuario adquiere después otro rol o ficha docente en la institución).
- **Equipo Docente / Colaboradores (datos de terceros):**
  - Tanto la lectura de cursos/estudiantes asignados como la escritura están gobernadas por RelBAC en el curso o componente correspondiente.
  - Al cerrar definitivamente el curso, las capacidades de mutación quedan congeladas y los permisos operativos se revocan, preservando únicamente la consulta histórica de cursos en los que participaron.

---

## 5. Las 3 Fronteras de Validación

Para mantener el sistema simple, estricto y sin sobrecargar RelBAC con lógica documental que no es de permisos, cada petición estudiantil que muta estado se valida en **tres capas bien separadas**:

| Capa | Pregunta que responde | Dónde vive | Ejemplo concreto (Subir entrega) |
| :--- | :--- | :--- | :--- |
| **1. Autorización formal (RelBAC)** | *¿Este usuario tiene vigente el rol `Estudiante` con esta capacidad en este contexto?* | `PermissionValidator` / Policies (`usuario_rol_asignacion` + `usuario_permiso_especial`) | El usuario posee `actividades:subir_entregas` en el contexto del curso/actividad y no tiene un `DENY` activo. |
| **2. Propiedad / Pertenencia e inscripción** | *¿Este registro concreto le pertenece a este estudiante inscrito?* | Policy / Controlador | La inscripción está en `INSCRITO` y el usuario pertenece al `IntegranteGrupo` de esa entrega. |
| **3. Invariante documental / de dominio** | *¿El estado del curso o de la actividad permite cambios en este momento?* | Reglas de dominio (`Curso`, `Actividad`, `ActividadAsignadaGrupo`) | El curso no está cerrado definitivamente, la entrega no ha sido evaluada (`!yaFueEvaluado()`) y el plazo (`fecha_limite + holgura`) sigue vigente. |

En **lectura histórica** (cursos cerrados o aprobados/reprobados, cuando el rol `Estudiante` ya venció), el acceso en modo solo lectura se autoriza de forma trazable comprobando el vínculo histórico válido en `inscripcion_curso`, sin requerir un rol `Estudiante` vigente ni bloquear por transiciones posteriores del usuario hacia docencia u otro perfil.

### Casos que NO son permisos del estudiante
- **Recibir notas o registros de asistencia:** el estudiante es sujeto pasivo de estas operaciones. Quien necesita el permiso formal es quien ejecuta la mutación (docente o colaborador con `actividades:evaluar` o `componentes/asistencia:registrar`). La elegibilidad del estudiante para ser evaluado la determina su inscripción activa (`INSCRITO`).

---

## 6. Invariantes de Integridad del Modelo

1. **Aislamiento de contexto (`No GLOBAL`):**
   El rol `Estudiante` **nunca** se asigna en contexto `GLOBAL`; existe exclusivamente en el contexto de un `Curso` específico (`curso.id_contexto`).
2. **Separación semántica de permisos:**
   Los permisos de participación estudiantil no deben colisionar con permisos de gestión docente ni habilitar accidentalmente el portal docente en cursos donde el usuario solo es alumno.
3. **Puerta única de transición:**
   Todo cambio de `estado_inscripcion` (manual por administración, por sincronización con Intranet o por cierre de curso) debe pasar por un único punto de transición que activa o vence la proyección del rol `Estudiante` en `usuario_rol_asignacion`. No se permiten actualizaciones directas a la columna que omitan la sincronización.
4. **Independencia frente a cambio de perfil futuro:**
   El vencimiento del rol `Estudiante` y una eventual promoción posterior del usuario a docente o administrativo no deben destruir su acceso de lectura histórica a las asignaturas registradas en su `inscripcion_curso`.
5. **Verificabilidad automatizable:**
   El sistema debe poder auditar en cualquier momento que las inscripciones `INSCRITO` en cursos activos tienen su rol `Estudiante` vigente y que los cursos cerrados o inscripciones finalizadas/dadas de baja tienen el rol vencido/revocado sin deriva.
