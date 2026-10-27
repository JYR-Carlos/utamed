# Herramientas de la auditoría

Todas son de **solo lectura** sobre el repositorio: ninguna mueve, renombra ni edita archivos del proyecto. Se ejecutan desde la raíz del repo con Node (sin instalar nada).

| Archivo | Para qué sirve | Cómo se usa |
|---|---|---|
| [`analizar-frontend.mjs`](./analizar-frontend.mjs) | Grafo de imports de `resources/js` (estáticos, dinámicos, barrels): huérfanos, inalcanzables, uso por página, ciclos, tamaños, mezcla de responsabilidades y trazado de flujos. Reproduce las cifras de [`01-estado-actual.md`](../01-estado-actual.md) y [`02-diagnostico.md`](../02-diagnostico.md) | `node docs/arquitectura-frontend/herramientas/analizar-frontend.mjs --out %TEMP%/frontend.json` |
| [`analizar-inertia-php.mjs`](./analizar-inertia-php.mjs) | Lista los `Inertia::render('…')` de PHP y los `->component('…')` de los tests, para contrastarlos con los archivos de `pages/` | `node docs/arquitectura-frontend/herramientas/analizar-inertia-php.mjs --out %TEMP%/inertia.json` |
| [`generar-arbol-visual.mjs`](./generar-arbol-visual.mjs) + [`arbol-frontend.plantilla.html`](./arbol-frontend.plantilla.html) | Genera el **visor visual del árbol** (`arbol-frontend.html`) | `node docs/arquitectura-frontend/herramientas/generar-arbol-visual.mjs` |
| [`arbol-frontend.html`](./arbol-frontend.html) | Visor ya generado (snapshot del commit indicado en su cabecera). Ábrelo con doble clic en el navegador; no necesita servidor ni conexión | — |

## Visor del árbol (`arbol-frontend.html`)

- **Árbol colapsable** de `resources/js` con archivos y líneas por carpeta, y una barra por archivo (escala logarítmica; ámbar > 300 líneas, rojo > 1000).
- **Marcas** por archivo, cada una ligada a su hallazgo: página viva / sub-componente / página sin ruta (ARQ-004, ARQ-009), inalcanzable o sin importadores (ARQ-010), > 300 y > 1000 líneas (ARQ-015), `fetch`/`axios` (ARQ-005), URL cruda y Wayfinder (ARQ-014), nombre en camelCase (ARQ-007), usado por una sola página (ARQ-013) e import entre roles (ARQ-006).
- **Filtros combinables** (deben cumplirse todos): por marca, por flujo (F1, F1b, F2, F2b, F3…F6, los mismos del diagnóstico) y búsqueda por texto (`/` enfoca el buscador; varias palabras = todas).
- **Panel de detalle**: al hacer clic en un archivo muestra quién lo importa y qué importa, con enlaces para saltar de uno a otro; la selección queda en la URL (`#f=…`) para compartirla.
- `components/ui` (shadcn) está oculto por defecto; se activa con la casilla.
- **Vista «Propuesta»**: cuando exista el mapa de migración, `node …/generar-arbol-visual.mjs --mapa docs/arquitectura-frontend/04-mapa-migracion.json` añade un selector Actual/Propuesta que reubica cada archivo en su destino, muestra el lote (`L1`, `L2`…) y agrupa en `(eliminar)` los archivos que el mapa da de baja.
- Funciona en modo claro y oscuro (sigue el del sistema), sin dependencias externas.

## Limitaciones

- Los imports se detectan con expresiones regulares, no con un AST: un `import` escrito dentro de un comentario cuenta como import.
- La clasificación «página viva» busca el nombre de la página como literal entre comillas en `app/` y `routes/`; si el backend arma el nombre dinámicamente (p. ej. concatenando), el visor la marcaría como «sin ruta» y habría que revisarla a mano.
- No detecta referencias por string a componentes (no las hay hoy salvo los nombres de página de Inertia).
