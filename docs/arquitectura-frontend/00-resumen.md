# Auditoría de arquitectura de directorios del frontend — UTAMed

> **Estado: PRELIMINAR (punto de control).** Fases 0–2 completas; las fases 3–6 esperan la elección de alternativa.
> Fecha: 2026-10-16 · Rama `main` @ `dddf11c` · Solo análisis: no se movió ni editó nada fuera de `docs/arquitectura-frontend/`.
>
> **Actualización 2026-10-27.** Las cifras siguen siendo las del 2026-10-16. Desde entonces:
> - El código muerto de ARQ-009 y ARQ-010 se quitó en `f41c223d` (`refactor(frontend): quitar código muerto`), salvo `lib/validators.ts`, que se conserva a propósito. El analizador marca como inalcanzables los `index.ts` intermedios que reexporta otro barrel vivo: antes de borrar un barrel, revisar el `index.ts` padre.
> - ARQ-003 dice que no existe `CLAUDE.md`: ahora sí existe, pero sólo trae las reglas del tablero de Trello, no convenciones de frontend. Los cuatro documentos de arquitectura que se contradicen siguen en el repo.
> - La alternativa (A, B o C) sigue sin elegirse.

## Resumen ejecutivo

El frontend (`resources/js/`, Laravel 12 + Inertia 2 + Svelte 5 + TypeScript + Tailwind 4) tiene **689 archivos versionados** (375 de código propio; 310 son shadcn-svelte). La profundidad no es el problema (máximo 4 carpetas): lo es la **dispersión horizontal**. El código está organizado **por tres ejes a la vez** —capa técnica (`components/ lib/ utils/ hooks/ types/ services/`), rol (`components/{docente,student,…}`, `pages/{rol}`) y entidad (`modules/resources/<13 entidades>`)— y **cuatro documentos de arquitectura se contradicen** sin que ninguno describa el código real. El resultado: seguir un flujo como «gestionar cursos» o «actividades del docente» obliga a recorrer **29–36 archivos en 13–17 carpetas** y hasta 9 archivos distintos que llaman al backend.

- **19 hallazgos: 9 Altos · 7 Medios · 3 Bajos** ([detalle](./02-diagnostico.md)).
- `pages/` mezcla páginas con sub-componentes: de 109 archivos, **64 son páginas vivas, 34 son sub-componentes y 11 no tienen ruta**; además el backend renderiza 2 páginas que no existen.
- **27 archivos usan `fetch`** y 3 `axios` (más `bootstrap.ts`) contra la regla del ADR 0001; 122 archivos llaman al backend con URL cruda frente a 20 que usan Wayfinder.
- Hay **18 archivos y 21 barrels inalcanzables** (código muerto) y 102 de 153 componentes «globales» los usa una sola página.
- Lo que funciona y conviene conservar: alias `@/` único, 0 ciclos en código propio, `components/ui` bien aislado, nombres de página Inertia estables y cubiertos por 19 aserciones en tests PHP.

## Alternativas de estructura (decisión pendiente)

| | **A · Por tipo, ordenada** | **B · Por feature puro** | **C · Híbrida `pages/` + `features/` + `shared/`** *(recomendada)* |
|---|---|---|---|
| Idea | Mantener `components/ lib/ hooks/ types/ pages/`; fusionar duplicados (`utils`→`lib`, `composables`→`hooks`), disolver `modules/` en `components/<entidad>` | Todo por dominio, **incluidas las páginas**: `features/<dominio>/{pages,components,api,types}` | `pages/` se queda (solo páginas, mismos nombres); lo específico va a `features/<dominio>/`; lo transversal a `shared/` (opcional, 2.ª etapa) |
| Flujos F3/F4/F6 | Siguen en ≥ 4 carpetas (página + `components/<x>` + `lib` + `types`) | 1 carpeta | ≈ 3 carpetas (página + feature + shared) **[inferido]** |
| Cambia el resolver de Inertia / nombres de página | No | **Sí** (`app.ts:8`, `ssr.ts:12`, `config/inertia.php:78`, 79 `Inertia::render`, 19 aserciones) | **No** |
| Archivos a mover (estimado **[inferido]**) | ≈ 200 | ≈ 330 + PHP | ≈ 190 en la 1.ª etapa; +≈ 100 en la 2.ª |
| Riesgo con trabajo en curso | Medio | Alto: de los 172 commits de los últimos 60 días que tocan `resources/js`, 71 tocan `pages/student` y 66 `pages/docente` (`git log --since=2026-08-17`) | Bajo–medio: las páginas no se mueven |
| Ventajas | Sin conceptos nuevos; bajo riesgo | Máxima colocalización | Resuelve ARQ-001/002/004/006/013 sin tocar contrato Inertia; adoptable por lotes |
| Costos | No corrige la causa (ARQ-001, 002, 013) | Congela desarrollo; reescribe contrato backend | Introduce 2 conceptos (*feature*, *shared*) y una regla de imports; las páginas grandes se adelgazan en otra fase |
| Esfuerzo | **M** | **L** | **M** (escalonado) |

**Recomendación: C.** Es la única que ataca la causa (los tres ejes) sin cambiar el contrato de nombres de página con PHP, conserva `components/ui`, Wayfinder y el alias `@/`, y permite migrar en lotes pequeños que empiezan por lo menos tocado (código muerto, `modules/resources`) y dejan para el final `pages/student` y `pages/docente`, donde está el trabajo en curso.

## Índice

| Documento | Contenido | Estado |
|---|---|---|
| [`01-estado-actual.md`](./01-estado-actual.md) | Stack, reglas R1…R14, árbol actual, métricas con comandos | Listo |
| [`02-diagnostico.md`](./02-diagnostico.md) | 19 hallazgos y trazado de 8 flujos | Listo |
| `03-propuesta.md` | Árbol objetivo, convenciones, antes/después, «¿dónde busco el bug?» | Pendiente de tu elección |
| `04-mapa-migracion.md` | Tabla y JSON origen → destino por lotes | Pendiente |
| `05-impacto.md` | Referencias afectadas y comandos `rg` | Pendiente |
| `06-plan-ejecucion.md` | Lotes, verificación, riesgos, reversión, convenciones para `CLAUDE.md` | Pendiente |
| [`herramientas/`](./herramientas/) | `analizar-frontend.mjs`, `analizar-inertia-php.mjs` (solo lectura, reproducen las cifras) y el **visor visual** [`arbol-frontend.html`](./herramientas/arbol-frontend.html) | Listo |

**Alternativa elegida:** _pendiente_.
