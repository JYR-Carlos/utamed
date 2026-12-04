import '@inertiajs/svelte';
import { type Docente } from './admin.types';

// ─── Course Types ───────────────────────────────────────────────────────────

export interface Asignatura {
    id_asignatura?: number;
    nombre?: string;
    creditos_sct?: number;
    horas_catedra?: number;
    horas_taller?: number;
    horas_laboratorio?: number;
}

export interface Carrera {
    id_carrera?: number;
    nombre?: string;
}

export interface Curso {
    id_curso: number;
    nombre: string;
    /** «Taller de Multimedia II Grupo A» (Curso::etiqueta()). */
    etiqueta?: string;
    cod_curso: string;
    cod_asignatura?: string;
    asignatura_nombre?: string;
    carrera_nombre?: string;
    imagen_url?: string;
    fecha_inicio?: string;
    fecha_fin?: string;
    semestre_real?: number;
    agno_real?: number;
    letra_grupo?: string;
    total_estudiantes?: number;
    asignatura?: Asignatura | null;
    carrera?: Carrera | null;
    /** Ficha del alumno: el curso terminó (APROBADO o REPROBADO) y se lee, no se escribe. */
    solo_lectura?: boolean;
}

export interface SidebarCourse {
    id_curso: number;
    nombre: string;
    /** «Taller de Multimedia II Grupo A»: asignatura + grupo (Curso::etiqueta()). */
    etiqueta?: string;
    letra_grupo?: string | null;
    /** Código interno (11000…): sólo de respaldo si falta cod_asignatura. */
    cod_curso: string;
    /** Código visible del curso (DM054…). */
    cod_asignatura?: string | null;
    agno_real: number;
    semestre_real: number;
    tiene_programa?: boolean;
    /** Curso del portal docente que tiene sólo por permisos otorgados (ayudante, delegado). */
    es_delegado?: boolean;
    permisos: Permission[];
}

export interface SharedAuth {
    user: User;
    roles: string[];
    is_super_admin: boolean;
    permissions: string[];
    docente?: any;
    estudiante?: any;
    docente_courses: SidebarCourse[];
    estudiante_courses: SidebarCourse[];
    /** Sin leer del buzón del alumno (mensajería de los ramos + agenda de las actividades). */
    estudiante_buzon_no_leidos?: number;
    /** Sin leer del buzón del docente (mensajería de sus cursos + agenda de sus actividades). */
    docente_buzon_no_leidos?: number;
    ayudante_courses: SidebarCourse[];
    urlFotoPerfil: string;
}

export interface BreadcrumbItem {
    title: string;
    href: string;
}

export interface NavItem {
    title: string;
    href: string;
    icon?: any;
    isActive?: boolean;
}

export type PageProps<T extends Record<string, unknown> = Record<string, unknown>> = T & {
    name: string;
    quote: { message: string; author: string };
    auth: SharedAuth;
    [key: string]: unknown;
};

export interface User {
    id_usuario: number;
    username: string;
    email: string;
    nombre1: string;
    nombre2?: string;
    apellido1: string;
    apellido2?: string;
    rut: string;
    avatar?: string;
    email_verified_at: string | null;
    created_at: string;
    updated_at: string;
    docente?: Docente;
    urlFotoPerfil? :string;
}

export type BreadcrumbItemType = BreadcrumbItem;
