import type { Tono } from '@/lib/inst';

export type EstadoActaCodigo =
  | 'NO_ENVIADO'
  | 'PREACTA_CALCULADA'
  | 'ENVIADO'
  | 'DESACTUALIZADO'
  | 'FIRMADO_INTRANET';

export type SituacionActaCodigo =
  | 'INCOMPLETO'
  | 'EXIMIDO'
  | 'A_EXAMEN'
  | 'APROBADO_EXAMEN'
  | 'REPROBADO_EXAMEN'
  | 'REPROBADO_NOTA'
  | 'REPROBADO_INASISTENCIA';

export interface ActaCursoResumen {
  id_curso: number;
  cod_curso: string | null;
  nombre: string;
  etiqueta?: string | null;
  letra_grupo: string | null;
  agno_real: number | null;
  semestre_real: number | null;
  cod_asignatura: string | null;
  nombre_asignatura: string | null;
  estado_interno: string;
  estado_acta: string;
  esta_cerrado: boolean;
  fecha_cierre: string | null;
}

export interface ActaDetalle {
  id_acta: number;
  id_componente: number | null;
  cba_id_oracle: number | null;
  cur_codigo_oracle: number | null;
  estado_acta: string;
  version_actual: number;
  hash_preacta_actual: string | null;
  hash_ultimo_envio: string | null;
  fecha_primer_envio: string | null;
  fecha_ultimo_envio: string | null;
  fecha_ultima_preacta: string | null;
  fecha_firma_externa: string | null;
  fecha_envio_registraduria: string | null;
  fecha_ultima_verificacion_externa: string | null;
}

export interface ComponenteEvaluablePrecondicion {
  id_componente: number;
  tipo_componente: string;
  suma_ponderaciones: number;
  valido: boolean;
  actividades_visibles_count: number;
}

export interface ActaPrecondicionesErrores {
  componente_acta?: { mensaje: string; ids?: number[] };
  titular_firmante?: { mensaje: string };
  sin_inscritos?: { mensaje: string };
  preacta_inconsistente?: { mensaje: string };
  sumativas_ponderacion?: Array<{
    id_componente: number;
    tipo_componente: string;
    suma_actual: number;
    esperado: number;
    actividades_sumativas_visibles_count: number;
  }>;
  notas_sumativas_faltantes?: Array<{
    id_estudiante: number;
    nombre_completo: string;
    notas_pendientes_count: number;
    actividades_faltantes?: Array<{ id_actividad?: number; nombre?: string }>;
  }>;
  examenes_pendientes?: Array<{
    id_estudiante: number;
    nombre_completo: string;
    nota_presentacion: number | null;
  }>;
  [key: string]: unknown;
}

export interface ActaTitularFirmante {
  id_usuario: number;
  id_docente: number | null;
  nombre_completo: string;
  rut: string | null;
  es_principal: boolean;
}

export interface ActaPrecondiciones {
  enviable: boolean;
  sugiere_relleno_minimas: boolean;
  componente_acta_id: number | null;
  cur_codigo_oracle: number | null;
  rut_titular_principal: string | null;
  titulares_firmantes_ids: number[];
  titulares_firmantes?: ActaTitularFirmante[];
  componentes_evaluables: ComponenteEvaluablePrecondicion[];
  total_inscritos: number;
  errores: ActaPrecondicionesErrores;
}

export interface ActaEstudianteFila {
  id_inscripcion_curso: number;
  id_estudiante: number;
  rut: string | null;
  nombre_completo: string;
  promedio_parcial: number | null;
  nota_presentacion: number | null;
  nota_examen: number | null;
  examen_anulado: boolean;
  motivo_anulacion_examen: string | null;
  porcentaje_asistencia: number | null;
  promedio_final: number | null;
  situacion_acta: string | null;
  tiene_rojo_sumativo: boolean;
  notas_pendientes_count: number;
  fecha_calculo_preacta: string | null;
}

export interface ActaActor {
  id_usuario: number;
  nombre_completo: string;
}

export interface ActaEnvioItem {
  id_acta_envio: number;
  version: number;
  estado_envio: string;
  cba_id_oracle: number | null;
  hash_contenido: string;
  enviado_por_admin: boolean;
  titulares_firmantes_ids: number[];
  actor: ActaActor | null;
  fecha_envio: string | null;
  error_detalle: string | null;
}

export interface ActaEventoItem {
  id_acta_evento_log: number;
  tipo_evento: string;
  estado_anterior: string | null;
  estado_nuevo: string | null;
  ejecutado_por_admin: boolean;
  mensaje: string | null;
  actor: ActaActor | null;
  fecha_evento: string | null;
}

export interface ActaColaCurso {
  tiene_pendientes: boolean;
  en_proceso: boolean;
  pendientes_count: number;
  fallidos_count: number;
  pendientes: Array<{
    id: number;
    uuid: string | null;
    queue: string;
    job: string;
    estado: 'pendiente' | 'procesando';
    attempts: number;
    created_at: string;
  }>;
  fallidos: Array<{
    id: number;
    uuid: string;
    queue: string;
    job: string;
    error_resumen: string;
    failed_at: string | null;
  }>;
}

export interface ActaPermisos {
  puede_recalcular: boolean;
  puede_rellenar_minimas: boolean;
  puede_enviar: boolean;
  puede_verificar_estado: boolean;
}

export interface ActaShowPayload {
  curso: ActaCursoResumen;
  acta: ActaDetalle | null;
  precondiciones: ActaPrecondiciones;
  estudiantes: ActaEstudianteFila[];
  envios: ActaEnvioItem[];
  eventos: ActaEventoItem[];
  cola: ActaColaCurso;
  permisos: ActaPermisos;
  es_admin_representacion?: boolean;
}

export interface ActaColaCursoResumen {
  id_curso: number;
  cod_curso: string | null;
  nombre: string;
  etiqueta: string;
}

export interface ActaColaGlobalPendiente {
  id: number;
  uuid: string | null;
  queue: string;
  job: string;
  es_acta: boolean;
  id_curso: number | null;
  curso: ActaColaCursoResumen | null;
  estado: 'pendiente' | 'procesando';
  attempts: number;
  created_at: string;
  reserved_at: string | null;
  available_at: string;
}

export interface ActaColaGlobalFallido {
  id: number;
  uuid: string;
  queue: string;
  connection: string;
  job: string;
  es_acta: boolean;
  id_curso: number | null;
  curso: ActaColaCursoResumen | null;
  error_resumen: string;
  failed_at: string | null;
}

export interface ActaColaGlobalPayload {
  solo_actas: boolean;
  resumen: {
    pendientes: number;
    procesando: number;
    fallidos: number;
  };
  pendientes: ActaColaGlobalPendiente[];
  fallidos: ActaColaGlobalFallido[];
}

export interface EtiquetaTono {
  texto: string;
  tono: Tono;
}

export function etiquetaEstadoActa(
  estadoActa: string | null | undefined,
  versionActual = 0,
  estaCerrado = false,
): EtiquetaTono {
  if (estaCerrado || estadoActa === 'FIRMADO_INTRANET') {
    return { texto: 'Firmada en Intranet · Cerrado', tono: 'solido' };
  }

  switch (estadoActa) {
    case 'PREACTA_CALCULADA':
      return { texto: 'Pre-acta calculada', tono: 'info' };
    case 'ENVIADO':
      return {
        texto: versionActual > 0 ? `Enviada (v${versionActual})` : 'Enviada',
        tono: 'ok',
      };
    case 'DESACTUALIZADO':
      return { texto: 'Desactualizada · requiere reenvío', tono: 'warn' };
    case 'NO_ENVIADO':
    default:
      return { texto: 'Sin enviar', tono: 'off' };
  }
}

export function etiquetaSituacionActa(situacion: string | null | undefined): EtiquetaTono {
  switch (situacion) {
    case 'EXIMIDO':
      return { texto: 'Eximido', tono: 'ok' };
    case 'APROBADO_EXAMEN':
      return { texto: 'Aprobado (examen)', tono: 'ok' };
    case 'A_EXAMEN':
      return { texto: 'A examen', tono: 'warn' };
    case 'REPROBADO_EXAMEN':
      return { texto: 'Reprobado (examen)', tono: 'error' };
    case 'REPROBADO_NOTA':
      return { texto: 'Reprobado (nota)', tono: 'error' };
    case 'REPROBADO_INASISTENCIA':
      return { texto: 'Reprobado (asistencia)', tono: 'error' };
    case 'INCOMPLETO':
    default:
      return { texto: 'Incompleto', tono: 'off' };
  }
}

export function etiquetaTipoEventoActa(tipo: string): EtiquetaTono {
  switch (tipo) {
    case 'ACTA_ENVIADA':
      return { texto: 'Acta enviada', tono: 'ok' };
    case 'ACTA_REENVIADA':
      return { texto: 'Acta reenviada', tono: 'ok' };
    case 'ACTA_ENVIO_FALLIDO':
      return { texto: 'Envío fallido', tono: 'error' };
    case 'ACTA_DESACTUALIZADA':
      return { texto: 'Acta desactualizada', tono: 'warn' };
    case 'ACTA_FIRMADA_INTRANET':
      return { texto: 'Firmada en Intranet', tono: 'solido' };
    case 'RECHAZADO_FIRMADA':
      return { texto: 'Bloqueada por firma', tono: 'error' };
    case 'RELLENO_NOTAS_MINIMAS':
      return { texto: 'Relleno con 1.0', tono: 'info' };
    case 'EXAMEN_ANULADO':
      return { texto: 'Examen anulado', tono: 'warn' };
    case 'EXAMEN_REHABILITADO':
      return { texto: 'Examen rehabilitado', tono: 'info' };
    default:
      return { texto: tipo, tono: 'off' };
  }
}

export function etiquetaMotivoAnulacion(motivo: string | null | undefined): string {
  switch (motivo) {
    case 'REPROBADO_POR_INASISTENCIA':
      return 'Anulado por inasistencia';
    case 'REPROBADO_POR_NOTA_MINIMA':
      return 'Anulado por nota de presentación (< 3.2)';
    case 'EXIMIDO_SIN_EXAMEN':
      return 'Anulado por eximición';
    default:
      return motivo?.trim() ? motivo : 'Anulado automáticamente';
  }
}

export function formatearNota(valor: number | null | undefined, decimales = 1): string {
  if (valor === null || valor === undefined || Number.isNaN(valor)) return '—';
  return valor.toFixed(decimales);
}

export function formatearPorcentaje(valor: number | null | undefined): string {
  if (valor === null || valor === undefined || Number.isNaN(valor)) return '—';
  return `${Math.round(valor)}%`;
}

export function formatearFechaHora(iso: string | null | undefined): string {
  if (!iso) return '—';
  const fecha = new Date(iso);
  if (Number.isNaN(fecha.getTime())) return iso;
  return fecha.toLocaleString('es-CL', {
    day: '2-digit',
    month: 'short',
    year: 'numeric',
    hour: '2-digit',
    minute: '2-digit',
  });
}

export function resumirPrecondiciones(errores: ActaPrecondicionesErrores): string[] {
  const mensajes: string[] = [];

  if (errores.componente_acta?.mensaje) {
    mensajes.push(errores.componente_acta.mensaje);
  }
  if (errores.titular_firmante?.mensaje) {
    mensajes.push(errores.titular_firmante.mensaje);
  }
  if (errores.sin_inscritos?.mensaje) {
    mensajes.push(errores.sin_inscritos.mensaje);
  }
  if (errores.preacta_inconsistente?.mensaje) {
    mensajes.push(errores.preacta_inconsistente.mensaje);
  }
  if (errores.sumativas_ponderacion?.length) {
    const detalle = errores.sumativas_ponderacion
      .map((c) => `${c.tipo_componente} (${c.suma_actual}% / ${c.esperado}%)`)
      .join(', ');
    mensajes.push(`Las evaluaciones sumativas visibles deben sumar 100%: ${detalle}.`);
  }
  if (errores.notas_sumativas_faltantes?.length) {
    mensajes.push(
      `${errores.notas_sumativas_faltantes.length} estudiante(s) tienen evaluaciones sumativas pendientes de nota.`,
    );
  }
  if (errores.examenes_pendientes?.length) {
    mensajes.push(
      `${errores.examenes_pendientes.length} estudiante(s) en situación «A examen» aún no tienen nota de examen.`,
    );
  }

  return mensajes;
}
