/**
 * Tipos, máquina de estados y helpers del módulo Inscripción.
 *
 * Una inscripción vincula estudiante↔curso y evoluciona por estados; las
 * transiciones manuales permitidas están en TRANSITIONS (APROBADO/REPROBADO
 * no aparecen como origen porque los fija el cierre académico, no el admin).
 */
export type EstadoInscripcion =
  | 'INSCRITO'
  | 'RETIRADO'
  | 'ANULADO'
  | 'SUSPENDIDO'
  | 'APROBADO'
  | 'REPROBADO';

export interface CursoItem {
  id_curso: number;
  cod_curso: string;
  nombre?: string;
  asignatura_nombre?: string;
  letra_grupo?: string | null;
  carrera_nombre?: string;
  agno_real?: number;
  semestre_real?: number;
  esta_cerrado?: boolean;
  fecha_cierre?: string | null;
  /**
   * Estudiantes con inscripción vigente (estado INSCRITO). Lo calcula
   * InscripcionCursoController::index() con withCount; es el dato por el
   * que se elige un curso en el selector.
   */
  inscritos_count?: number;
}

export interface RosterItem {
  id_inscripcion_curso: number;
  id_curso: number;
  id_estudiante: number;
  ins_id?: number | string | null;
  cod_inscripcion_uta: string | null;
  fecha_inscripcion: string;
  estado_inscripcion: EstadoInscripcion;
  num_intento: number;
  promedio_parcial: number | null;
  curso?: CursoItem;
  estudiante?: {
    id_estudiante: number;
    usuario?: { nombre1: string; apellido1: string; username: string };
  };
  /** Solo UI: fila con cambio de estado en curso (spinner + rollback). */
  _saving?: boolean;
  /** Solo UI: estado previo para revertir si el PATCH falla. */
  _prevEstado?: EstadoInscripcion;
}

export interface EstudianteDisponible {
  id_estudiante: number;
  usuario?: { nombre1: string; apellido1: string; username: string; rut?: string | null };
}

// ── State machine config ────────────────────────────────────────────────────

/** Transiciones manuales permitidas por estado (menú de acciones del roster). */
export const TRANSITIONS: Partial<
  Record<EstadoInscripcion, { label: string; next: EstadoInscripcion; icon: string }[]>
> = {
  INSCRITO: [
    { label: 'Marcar Retirado', next: 'RETIRADO', icon: '⏸' },
    { label: 'Anular inscripción', next: 'ANULADO', icon: '✕' },
  ],
  RETIRADO: [
    { label: 'Reinscribir', next: 'INSCRITO', icon: '↩' },
    { label: 'Anular inscripción', next: 'ANULADO', icon: '✕' },
  ],
  ANULADO: [{ label: 'Reinscribir', next: 'INSCRITO', icon: '↩' }],
  SUSPENDIDO: [
    { label: 'Reinscribir', next: 'INSCRITO', icon: '↩' },
    { label: 'Retirar', next: 'RETIRADO', icon: '⏸' },
  ],
};

/** Presentación por estado: etiqueta, clases del badge y estilo de fila. */
export const ESTADO_CFG: Record<EstadoInscripcion, { label: string; cls: string; rowCls: string }> =
  {
    INSCRITO: {
      label: 'Inscrito',
      cls: 'bg-emerald-50 text-emerald-700 ring-1 ring-emerald-200',
      rowCls: 'normal',
    },
    RETIRADO: {
      label: 'Retirado',
      cls: 'bg-amber-50 text-amber-700 ring-1 ring-amber-200',
      rowCls: 'dimmed',
    },
    ANULADO: {
      label: 'Anulado',
      cls: 'bg-gray-100 text-gray-400 ring-1 ring-gray-200',
      rowCls: 'voided',
    },
    SUSPENDIDO: {
      label: 'Suspendido',
      cls: 'bg-violet-50 text-violet-700 ring-1 ring-violet-200',
      rowCls: 'dimmed',
    },
    APROBADO: {
      label: 'Aprobado',
      cls: 'bg-teal-50 text-teal-700 ring-1 ring-teal-200',
      rowCls: 'normal',
    },
    REPROBADO: {
      label: 'Reprobado',
      cls: 'bg-red-50 text-red-600 ring-1 ring-red-200',
      rowCls: 'normal',
    },
  };

// ── Helpers ─────────────────────────────────────────────────────────────────

export function studentName(item: RosterItem): string {
  const u = item.estudiante?.usuario;
  if (!u) return `Estudiante #${item.id_estudiante}`;
  const partes = [u.apellido1, (u as any).apellido2, u.nombre1, (u as any).nombre2].filter(Boolean);
  return partes.join(' ') || `Estudiante #${item.id_estudiante}`;
}

export function studentUsername(item: RosterItem): string {
  return item.estudiante?.usuario?.username ?? '';
}

export function initials(item: RosterItem): string {
  const u = item.estudiante?.usuario;
  return ((u?.apellido1?.[0] ?? '') + (u?.nombre1?.[0] ?? '')).toUpperCase() || '?';
}

export function disponibleName(e: EstudianteDisponible): string {
  const u = e.usuario;
  if (!u) return `#${e.id_estudiante}`;
  const partes = [u.apellido1, (u as any).apellido2, u.nombre1, (u as any).nombre2].filter(Boolean);
  return partes.join(' ') || `#${e.id_estudiante}`;
}

export function cursoDisplayName(c: CursoItem): string {
  return c.nombre || c.asignatura_nombre || c.cod_curso;
}

/**
 * Formatea el código de inscripción Intranet (INS_ID) agrupando dígitos
 * de a 3 separados por espacio desde la derecha (ej: "467 083", "1 234 567").
 * Si no existe, es 0 o está vacío, devuelve '—'.
 */
export function formatInsId(id: number | string | null | undefined): string {
  if (id == null || id === '' || id === 0 || id === '0') return '—';
  const s = String(id).replace(/\D/g, '');
  if (!s || s === '0') return '—';
  return s.replace(/\B(?=(\d{3})+(?!\d))/g, ' ');
}
