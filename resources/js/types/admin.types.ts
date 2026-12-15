/**
 * Type definitions for the admin module
 * Contains interfaces for all administrative entities, form data, and pagination
 *
 * @module admin.types
 */

import type { FormDataConvertible } from '@inertiajs/core';
import type { DataSyllabus, SeccionPrograma } from './syllabus.types';

/**
 * Facultad (Faculty) entity
 * Represents an academic faculty within the university
 */
export interface Facultad {
  /** Unique identifier for the faculty */
  id_facultad: number;
  /** Name of the faculty */
  nombre: string;
  /** Associated permission context identifier */
  id_contexto?: number;
  /** Associated departments (eager loaded) */
  departamentos?: Departamento[];
  /** Creation timestamp */
  fecha_creacion?: string;
  /** Last modification timestamp */
  fecha_modificacion?: string;
  /** Soft delete timestamp */
  fecha_eliminacion?: string;
}

/**
 * Departamento (Department) entity
 * Represents an academic department within a faculty
 */
export interface Departamento {
  /** Unique identifier for the department */
  id_departamento: number;
  /** Foreign key to the parent faculty */
  id_facultad: number;
  /** Name of the department */
  nombre: string;
  /** Related faculty object (eager loaded) */
  facultad?: Facultad;
  /** Active carreras nested (eager loaded for row expansion) */
  carreras?: Carrera[];
  /** Count of active (non-deleted) carreras — computed by controller */
  carreras_count?: number;
  /** Creation timestamp */
  fecha_creacion?: string;
  /** Last modification timestamp */
  fecha_modificacion?: string;
  /** Soft delete timestamp */
  fecha_eliminacion?: string;
}

export interface Carrera {
  id_carrera: number;
  nombre: string;
  jornada?: string;
  sede?: string;
  modalidad?: string;
  id_departamento: number;
  id_facultad: number;
  id_contexto?: number;
  departamento?: Departamento;
  fecha_creacion?: string;
  fecha_modificacion?: string;
  fecha_eliminacion?: string | null;
  /** Computed by the controller: count of plans without fecha_eliminacion */
  planes_activos_count?: number;
  /** Computed: true if a user with rol='Jefe de Carrera' has an active assignment in this carrera's context (tipo_contexto.categoria='carrera') */
  has_director?: boolean;
}

export interface Plan {
  id_plan: number;
  id_carrera: number;
  agno_plan: number;
  version_plan: number;
  creditos_sct_totales?: number;
  carrera?: Carrera;
  fecha_creacion?: string;
  fecha_modificacion?: string;
  fecha_eliminacion?: string;
  fecha_ultima_sincronizacion?: string | null;
}

/**
 * Asignatura (Subject/Course) entity
 * Represents an academic subject with its credit and hour distribution
 */
export interface Asignatura {
  /** Unique identifier for the subject */
  id_asignatura: number;
  /** Subject code (e.g., "MED101") */
  cod_asignatura: string;
  /** Subject name */
  nombre: string;
  /** Subject description */
  descripcion?: string;
  /** SCT (Sistema de Créditos Transferibles) credits */
  creditos_sct?: number;
  /** Lecture hours */
  horas_catedra?: number;
  /** Workshop hours */
  horas_taller?: number;
  /** Laboratory hours */
  horas_laboratorio?: number;
  /** Directed study hours */
  horas_dirigidas?: number;
  /** Autonomous study hours */
  horas_autonomas?: number;
  /** Number of study plans using this subject (withCount) */
  planes_count?: number;
  /** Creation timestamp */
  fecha_creacion?: string;
  /** Last modification timestamp */
  fecha_modificacion?: string;
  /** Soft delete timestamp */
  fecha_eliminacion?: string;
}

export interface AsignacionPlan {
  id_asignacion_plan: number;
  id_plan: number;
  id_asignatura: number;
  agno_planificado: number;
  semestre_planificado: number;
  tipo_ramo?: string;
  asignatura?: Asignatura;
  plan?: Plan;
  fecha_creacion?: string;
  fecha_modificacion?: string;
  fecha_eliminacion?: string;
  fecha_ultima_sincronizacion?: string | null;
}

export interface AsignacionPlanFormData {
  id_asignatura: number;
  agno_planificado: number;
  semestre_planificado: number;
  tipo_ramo?: string;
}

export interface MallaData {
  [key: string]: AsignacionPlan[]; // key format: "año-semestre"
}

export interface Programa {
  /** Unique identifier for the programa */
  id_programa: number;
  /** Course this programa belongs to */
  id_curso: number;
  /** Whether this is a template programa (draft) */
  es_plantilla?: boolean;
  /** Whether this is the current active programa */
  es_actual?: boolean;
  /**
   * Programa lifecycle state. Known values in {@link ProgramaEstado};
   * kept widened to `string` to tolerate other server-side states.
   */
  estado: ProgramaEstado | string;
  /** Version number (increments on regeneration) */
  version_programa: number;
  /** @deprecated Legacy/alternate version field used as fallback by some controllers */
  version?: number;
  /** ISO timestamp of creation */
  fecha_creacion: string;
  /** User who created the programa */
  creado_por: number;
  /** User who reviewed the programa */
  revisado_por?: number;
  /** Motivo de rechazo (cuando el programa fue devuelto para revisión) */
  razon_rechazo?: string | null;
  /** ISO timestamp del rechazo */
  fecha_rechazo?: string | null;
  /**
   * Secciones renderizadas del programa (consumidas por ProgramaDocument).
   */
  secciones?: SeccionPrograma[];
  /** Estructura JSONB del syllabus (ver App\Syllabus en el backend). */
  data_syllabus?: DataSyllabus;
  /** Completeness percentage (0-100) */
  completenessPercentage?: number;
  /** Creator user information */
  creator?: { id_usuario: number; nombre_completo: string };
}

/** Estados conocidos del ciclo de vida de un Programa. */
export type ProgramaEstado = 'BORRADOR' | 'BASICO_COMPLETO' | 'ENVIADO' | 'COMPLETO' | 'APROBADO';

export interface Curso {
  id_curso: number;
  cod_curso: number;
  nombre?: string;
  /** Periodo en que se dicta (no el año/semestre de la malla). */
  agno_real?: number | null;
  semestre_real?: number | null;
  asignatura_nombre?: string;
  cod_asignatura?: string;
  creditos_sct?: number;
  horas_catedra?: number;
  horas_taller?: number;
  horas_laboratorio?: number;
  horas_dirigidas?: number;
  horas_autonomas?: number;
  carrera_nombre?: string;
  id_carrera?: number;
  docente_nombre?: string;
  docente_email?: string;
  docente_cargo?: string;
  fecha_inicio?: string;
  fecha_fin?: string;
  indice_grupo?: number;
  letra_grupo?: string;
  es_plantilla?: boolean;
  id_asignacion_plan: number;
  id_contexto: number;
  id_docente_titular?: number;
  id_curso_padre?: number;
  version_plantilla?: number;
  numero_semestre?: number;
  es_colegiado?: boolean;
  /** Asignatura embebida (algunos controladores la incluyen dentro del curso) */
  asignatura?: Asignatura | null;
  asignacionPlan?: AsignacionPlan;
  componentes?: Componente[];
  fecha_creacion?: string;
  fecha_modificacion?: string;
  fecha_eliminacion?: string;
  fecha_ultima_sincronizacion?: string | null;
  // Programa information
  has_programa?: boolean;
  programa_estado?: string;
  id_programa?: number;
  // Pre-Acta y cierre
  estado_acta?: string | null;
  acta_version_actual?: number;
  esta_cerrado?: boolean;
  fecha_cierre?: string | null;
  // Fechas límite de entrega
  fecha_limite_entrega_basico?: string | null;
  fecha_limite_entrega_syllabus?: string | null;
}

/**
 * TipoComponente (Component Type) entity
 * Represents the type of a course component (e.g., Cátedra, Problemas, Laboratorio)
 */
export interface TipoComponente {
  /** Unique identifier for the component type */
  id_tipo_componente: number;
  /** Type name (e.g., "Cátedra", "Problemas", "Laboratorio") */
  tipo: string; /** Priority in the hierarchy: C\u00c1TEDRA(1) > TALLER(2) > LABORATORIO(3) */
  prioridad?: number; /** Creation timestamp */
  fecha_creacion?: string;
  /** Last modification timestamp */
  fecha_modificacion?: string;
}

/**
 * Docente asignado a un componente, incluyendo datos del pivot docente_componente.
 */
export interface DocenteAsignadoComponente {
  id_docente_componente: number;
  id_docente: number;
  es_titular: boolean;
  nombre_completo?: string;
  nombre1?: string;
  apellido1?: string;
  cargo?: string;
}

/**
 * Componente (Course Component) entity
 * Represents a specific component of a course (e.g., lecture, lab, workshop)
 */
export interface Componente {
  /** Unique identifier for the component */
  id_componente: number;
  /** Foreign key to the parent course */
  id_curso: number;
  /** Foreign key to the component type */
  id_tipo_componente: number;
  /** Related component type object (eager loaded) */
  tipo_componente?: TipoComponente;
  /** Assigned instructors via docente_componente pivot (eager loaded) */
  docentes?: DocenteAsignadoComponente[];
  /** Percentage required to pass */
  porcentaje_aprobacion?: number;
  /** Whether attendance is required */
  aprobacion_obligatoria?: boolean;
  /** Whether this component generates a grade record */
  genera_acta?: boolean;
  /** Minimum attendance percentage */
  porcentaje_asistencia_obligatoria?: number;
  /** Código oficial del componente en Intranet (Oracle CUR_CODIGO) */
  intranet_cur_codigo?: number | null;
}

/** @deprecated Use Componente instead */
export type Seccion = Componente;
/** @deprecated Use TipoComponente instead */
export type TipoSeccion = TipoComponente;

export interface Usuario {
  id_usuario: number;
  username: string;
  rut?: string;
  nombre1?: string;
  nombre2?: string;
  apellido1?: string;
  apellido2?: string;
  email?: string;
  esta_activo?: boolean;
  fecha_creacion?: string;
}

export interface Estudiante {
  id_estudiante: number;
  id_usuario: number;
  agno_ingreso?: number;
  id_carrera?: number;
  carrera?: Carrera;
  usuario?: Usuario;
  /** @deprecated Use usuario.rut */
  rut?: string;
  /** @deprecated Use usuario.nombre1 */
  nombre1?: string;
  /** @deprecated Use usuario.nombre2 */
  nombre2?: string;
  /** @deprecated Use usuario.apellido1 */
  apellido1?: string;
  /** @deprecated Use usuario.apellido2 */
  apellido2?: string;
  /** @deprecated Use usuario.email */
  email?: string;
}

export interface Docente {
  id_docente: number;
  id_usuario?: number;
  rut?: string;
  nombre1?: string;
  nombre2?: string;
  apellido1?: string;
  apellido2?: string;
  nombre_completo?: string;
  email?: string;
  grado?: string;
  titulo?: string;
  cargo?: string;
  usuario?: Usuario;
  /** true = tiene un rol activo en el contexto de la carrera consultada; null = no se consultó ninguna carrera */
  pertenece_carrera?: boolean | null;
}

export interface Administrador {
  id_usuario: number;
  rut: string;
  nombre1: string;
  nombre2?: string;
  apellido1: string;
  apellido2?: string;
  email?: string;
  username: string;
  esta_activo: boolean;
}

// ─── Unified contract emitted by UsuarioResource ─────────────────────────────

/**
 * Flat user data sub-object serialized by UsuarioResource.
 * Matches the output of UsuarioResource::serializeUsuario().
 */
export interface UsuarioData {
  id_usuario: number;
  username: string;
  email?: string;
  rut?: string;
  nombre1?: string;
  nombre2?: string;
  apellido1?: string;
  apellido2?: string;
  esta_activo: boolean;
  fecha_verificacion_email?: string;
}

/**
 * Estudiante sub-object serialized by UsuarioResource.
 * Matches the output of UsuarioResource::serializeEstudiante().
 */
export interface EstudianteData {
  id_estudiante: number;
  id_usuario: number;
  agno_ingreso?: number;
  id_carrera?: number;
  carrera?: {
    id_carrera: number;
    nombre: string;
  };
}

/**
 * Docente sub-object serialized by UsuarioResource.
 * Matches the output of UsuarioResource::serializeDocente().
 */
export interface DocenteData {
  id_docente: number;
  id_usuario: number;
  grado?: string;
  titulo?: string;
  cargo?: string;
}

/**
 * Unified user item produced by UsuarioResource for every user type.
 * Shape is identical regardless of tipo (estudiante / docente / administrador).
 *
 * - `usuario`    always present
 * - `estudiante` present if the user has a student profile, null otherwise
 * - `docente`    present if the user has a teacher profile, null otherwise
 */
export interface UsuarioItem {
  usuario: UsuarioData;
  estudiante: EstudianteData | null;
  docente: DocenteData | null;
}

/**
 * Generic paginated response from Laravel
 * Used for all paginated data tables and lists
 *
 * @template T - The type of data being paginated
 */
export interface PaginatedResponse<T> {
  /** Array of data items for the current page */
  data: T[];
  /** Current page number */
  current_page: number;
  /** Total number of pages */
  last_page: number;
  /** Number of items per page */
  per_page: number;
  /** Total number of items across all pages */
  total: number;
  /** Index of first item on current page */
  from: number;
  /** Index of last item on current page */
  to: number;
  /** URL for the previous page */
  prev_page_url?: string;
  /** URL for the next page */
  next_page_url?: string;
  /** Pagination links for navigation */
  links: {
    url?: string;
    label: string;
    active: boolean;
  }[];
}

/**
 * Form data for creating/updating a Facultad
 * Used in FormModal components for faculty management
 */
export interface FacultadFormData {
  /** Faculty name */
  nombre: string;
  /** Allow additional form fields */
  [key: string]: FormDataConvertible;
}

export interface DepartamentoFormData {
  nombre: string;
  id_facultad: number;
  [key: string]: FormDataConvertible;
}

export interface CarreraFormData {
  nombre: string;
  jornada?: string;
  sede?: string;
  modalidad?: string;
  id_departamento: number;
  id_facultad: number;
  [key: string]: FormDataConvertible;
}

export interface PlanFormData {
  id_carrera: number;
  agno_plan: number;
  version_plan: number;
  creditos_sct_totales?: number;
  [key: string]: FormDataConvertible;
}

/**
 * Form data for creating/updating an Asignatura
 * Contains all editable fields for subject management
 */
export interface AsignaturaFormData {
  /** Subject code */
  cod_asignatura: string;
  /** Subject name */
  nombre: string;
  /** Subject description */
  descripcion?: string;
  /** SCT credits */
  creditos_sct?: number;
  /** Lecture hours */
  horas_catedra?: number;
  /** Workshop hours */
  horas_taller?: number;
  /** Laboratory hours */
  horas_laboratorio?: number;
  /** Directed study hours */
  horas_dirigidas?: number;
  /** Autonomous study hours */
  horas_autonomas?: number;
  /**
   * Edit type, required only when updating an existing subject:
   * 'correctiva' updates the record in place, 'version' soft-deletes the
   * previous record and creates a new versioned one.
   */
  tipo_edicion?: 'correctiva' | 'version';
  /** Allow additional form fields */
  [key: string]: FormDataConvertible;
}

export interface AsignacionPlanFormData {
  id_asignatura: number;
  agno_planificado: number;
  semestre_planificado: number;
  tipo_ramo?: string;
  [key: string]: FormDataConvertible;
}

export interface CursoFormData {
  id_asignatura: number;
  id_plan: number;
  /** Código interno; al crear lo asigna el backend si se omite. */
  cod_curso?: number;
  nombre?: string;
  fecha_inicio?: string;
  numero_semestre?: number;
  agno_real?: number;
  semestre_real?: number;
  id_docente_sugerido?: number;
  /** Letra de grupo (índice numérico); si se omite, el backend calcula la próxima disponible */
  indice_grupo?: number;
  // Componente settings
  id_tipo_componente_principal?: number;
  tipos_componente_ids?: number[];
  /** Docente asignado a cada componente (clave: id_tipo_componente, valor: id_docente) */
  /** id_tipo_componente → docentes que lo dictan (2+ = colegiado). */
  docentes_por_componente?: Record<number, number[]>;
  /** Si cada componente genera acta (clave: id_tipo_componente, valor: boolean) */
  genera_acta_por_componente?: Record<number, boolean>;
  aprobacion_obligatoria?: boolean;
  porcentaje_aprobacion?: number;
  porcentaje_asistencia_obligatoria?: number;
  /** Inscribir alumnos automáticamente desde la Intranet tras crear el curso */
  inscribir_automaticamente?: boolean;
  /** Códigos de acta (CUR_CODIGO) por tipo de componente recuperados desde Intranet */
  cur_codigos_por_componente?: Record<number, number | null>;
  [key: string]: FormDataConvertible;
}

/** Una componente detectada por el preview, con su procedencia. */
export interface ComponenteDetectada {
  id_tipo_componente: number;
  tipo: string;
  origen: 'INTRANET' | 'PLAN';
  cur_codigo?: number | null;
}

/** Componente registrada localmente en el curso que no figura en la oferta de Intranet. */
export interface ComponenteSobranteLocal {
  id_componente: number;
  id_tipo_componente: number;
  tipo: string;
  cod_uta?: number | null;
}

/** Respuesta de /admin/cursos/preview-componentes y .../sincronizar-intranet/preview. */
export interface ResultadoPreviewComponentes {
  origen: 'INTRANET' | 'PLAN';
  componentes: ComponenteDetectada[];
  id_tipo_componente_principal: number | null;
  advertencias: string[];
  componentes_sobrantes?: ComponenteSobranteLocal[];
}

/** Resumen de log de sincronización para observabilidad y rollback */
export interface LogSincronizacionResumen {
  id_log: number;
  fecha_sincronizacion: string;
  tipo_sincronizacion: string;
  estado: 'APLICADA' | 'REVERTIDA';
  usuario_nombre: string;
  es_reversible: boolean;
}

/** Respuesta de POST .../sincronizar-intranet/revertir */
export interface ResultadoReversionSincronizacion {
  id_log: number;
  exitosa: boolean;
  componentes_eliminadas: string[];
  componentes_restauradas: string[];
  inscripciones_eliminadas: number;
  inscripciones_restauradas: number;
  advertencias: string[];
  mensaje?: string;
}

/** Respuesta de POST .../sincronizar-intranet (ejecución, ya confirmada). */
export interface ResultadoSincronizacionComponentes {
  id_log?: number;
  origen: 'INTRANET' | 'PLAN';
  componentes_creadas: string[];
  componentes_existentes: string[];
  advertencias: string[];
  /** Sólo cuando se pidió inscribir alumnos desde la Intranet. */
  inscripcion?: {
    inscritos: number;
    ya_inscritos: number;
    alumnos_creados: number;
    errores: number;
  } | null;
  componentes_sobrantes?: ComponenteSobranteLocal[];
}

export interface EstudianteFormData {
  rut: string;
  nombre1: string;
  nombre2?: string;
  apellido1: string;
  apellido2?: string;
  email?: string;
  agno_ingreso?: number;
  id_carrera?: number;
  username: string;
  password: string;
  [key: string]: FormDataConvertible;
}

export interface DocenteFormData {
  rut: string;
  nombre1: string;
  nombre2?: string;
  apellido1: string;
  apellido2?: string;
  email?: string;
  grado?: string;
  titulo?: string;
  cargo?: string;
  username: string;
  password: string;
  [key: string]: FormDataConvertible;
}

export interface AdministradorFormData {
  rut: string;
  nombre1: string;
  nombre2?: string;
  apellido1: string;
  apellido2?: string;
  email?: string;
  username: string;
  password: string;
  [key: string]: FormDataConvertible;
}

export interface ComponenteFormState {
  id_tipo_componente: number;
  /** Docente inicial (solo para creación; será es_titular=true automáticamente) */
  id_docente?: number;
}
