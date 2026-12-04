/**
 * Los slugs de permiso llegan del backend tal cual el nombre en BD
 * (p. ej. "actividades:dar_feedback") — no hay una etiqueta corta separada.
 * Se deriva un rótulo legible del segmento después de los ":" en vez de
 * mantener un diccionario paralelo que puede desincronizarse del backend.
 */
/**
 * Nombres para los permisos cuya acción sola se confunde con otra: «Ver» de la
 * nómina se leería como ver el curso, e inscribir o retirar alumnos no se delega.
 */
const ETIQUETAS_PERMISO: Record<string, string> = {
    'componentes/inscripciones:ver': 'Ver nómina de estudiantes',
};

export function formatSlugAction(slug: string): string {
    if (ETIQUETAS_PERMISO[slug]) {
        return ETIQUETAS_PERMISO[slug];
    }
    const accion = slug.split(':').pop() ?? slug;
    const texto = accion.replace(/_/g, ' ');
    return texto.charAt(0).toUpperCase() + texto.slice(1);
}

/** Integrante del curso a quien se le puede delegar (matriz de delegación). */
export interface IntegranteDelegacion {
    es_titular: boolean;
    es_ayudante?: boolean;
    tipo_componente?: string | null;
}

/** Rol del integrante en el curso, como se muestra bajo su nombre en la matriz. */
export function rolEnElCurso(m: IntegranteDelegacion): string {
    if (m.es_ayudante) {
        return 'Ayudante del curso';
    }
    const rol = m.es_titular ? 'Docente de componente' : 'Docente colegiado';
    return m.tipo_componente ? `${rol} · ${m.tipo_componente}` : rol;
}

/** true si el slug es uno de los 9 módulos de programa (modulo_1..modulo_9). */
export function esSlugModuloPrograma(slug: string): boolean {
    return /:modulo_\d+$/.test(slug);
}

/** Extrae el número de módulo (1-9) de un slug modulo_N, o null si no aplica. */
export function numeroModuloPrograma(slug: string): number | null {
    const match = slug.match(/:modulo_(\d+)$/);
    return match ? Number(match[1]) : null;
}

/**
 * Resuelve recursivamente todos los prerrequisitos que deben otorgarse junto a $slugs (upstream).
 */
export function resolveRequiredToGrant(
    slugs: string | string[],
    dependencias: Record<string, string[]> = {},
): string[] {
    const input = Array.isArray(slugs) ? slugs : [slugs];
    const resolved: string[] = [];
    const queue = [...input];

    while (queue.length > 0) {
        const current = queue.shift()!;
        if (!resolved.includes(current)) {
            resolved.push(current);
            const deps = dependencias[current] ?? [];
            for (const dep of deps) {
                if (!resolved.includes(dep) && !queue.includes(dep)) {
                    queue.push(dep);
                }
            }
        }
    }

    return resolved;
}

/**
 * Resuelve recursivamente todos los dependientes que deben revocarse en cascada si se apagan $slugs (downstream).
 */
export function resolveCascadeToRevoke(
    slugs: string | string[],
    dependencias: Record<string, string[]> = {},
): string[] {
    const input = Array.isArray(slugs) ? slugs : [slugs];
    const toRevoke = [...input];

    let changed = true;
    while (changed) {
        changed = false;
        for (const [candidate, prereqs] of Object.entries(dependencias)) {
            if (toRevoke.includes(candidate)) continue;
            for (const prereq of prereqs) {
                if (toRevoke.includes(prereq)) {
                    toRevoke.push(candidate);
                    changed = true;
                    break;
                }
            }
        }
    }

    return toRevoke;
}

