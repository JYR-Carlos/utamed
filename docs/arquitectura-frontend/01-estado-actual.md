# 01 · Estado actual del frontend

> Fecha del análisis: 2026-10-16 · Rama `main` @ `dddf11c` · Solo lectura (no se movió ni editó nada fuera de `docs/arquitectura-frontend/`).
> Navegación: [← Resumen](./00-resumen.md) · [Diagnóstico →](./02-diagnostico.md)

## 1. Método y herramientas

Todas las cifras de este documento salen de comandos que se pueden repetir:

| Herramienta | Qué hace | Cómo se ejecuta (desde la raíz del repo) |
|---|---|---|
| `git ls-files`, `wc -l`, `rg` | Inventario simple (conteos, tamaños, búsquedas por texto) | Se cita junto a cada dato |
| [`herramientas/analizar-frontend.mjs`](./herramientas/analizar-frontend.mjs) | Grafo de imports (estáticos, dinámicos, barrels), huérfanos, inalcanzables, uso por página, ciclos, mezcla de responsabilidades, flujos | `node docs/arquitectura-frontend/herramientas/analizar-frontend.mjs --out %TEMP%/frontend.json` |
| [`herramientas/analizar-inertia-php.mjs`](./herramientas/analizar-inertia-php.mjs) | Lista `Inertia::render(...)` y `->component(...)` en PHP | `node docs/arquitectura-frontend/herramientas/analizar-inertia-php.mjs --out %TEMP%/inertia.json` |
| [`herramientas/generar-arbol-visual.mjs`](./herramientas/generar-arbol-visual.mjs) | Visor HTML del árbol con marcas por hallazgo, filtros y panel de importadores ([guía](./herramientas/README.md)) | `node docs/arquitectura-frontend/herramientas/generar-arbol-visual.mjs` → abrir [`arbol-frontend.html`](./herramientas/arbol-frontend.html) |
| `svelte-check` (instalado en `node_modules`) | Baseline de tipos (ver §7) | `node node_modules/svelte-check/bin/svelte-check --tsconfig ./tsconfig.json --output machine` |

Ambos scripts son de solo lectura: el JSON se escribe en la ruta que se pasa con `--out` (por defecto, en el directorio temporal del sistema).

**Limitaciones declaradas.** Los scripts detectan imports con expresiones regulares, no con un AST; un import escrito dentro de un comentario cuenta como import (por eso se confirmaron los «huérfanos» con `rg` antes de declararlos). La detección de dependencias circulares es **parcial**: cubre imports estáticos y barrels (`index.ts`), no referencias por string. El análisis de «usado por una sola página» sigue los imports por nombre a través de los barrels, pero es una aproximación cuando un barrel usa `export *`.

## 2. Stack real (verificado)

| Pieza | Versión instalada | Fuente | ¿Coincide con lo esperado? |
|---|---|---|---|
| Laravel | 12.56.0 | `composer.lock` | ✔ |
| Inertia (servidor / cliente) | `inertia-laravel` 2.0.21 / `@inertiajs/svelte` 2.3.18 | `composer.lock`, `node_modules/@inertiajs/svelte/package.json` | ✔ |
| Svelte | 5.55.9 (runes) | `node_modules/svelte/package.json` | ✔ |
| TypeScript | 5.9.3 (`strict: true`, `moduleResolution: bundler`) | `tsconfig.json:29,90` | ✔ |
| Tailwind CSS | 4.2.2, **sin** `tailwind.config.*` (CSS-first) | `resources/css/app.css:1-8` | ✔ (v4) |
| Vite | 7.3.3 + `laravel-vite-plugin` 2.1.0 | `vite.config.js` | ✔ |
| Wayfinder | PHP 0.1.16 / `@laravel/vite-plugin-wayfinder` 0.1.7 | `composer.lock`, `vite.config.js:17-19` | ✔ |
| shadcn-svelte + `bits-ui` 2.18.1 | copiado en `components/ui` | `components.json` | ✔ |
| Pruebas frontend | Solo Playwright 1.64.1 con `e2e/example.spec.ts` (plantilla); **no hay Vitest** | `package.json`, `playwright.config.ts:14` | Distinto: no hay tests de componentes |
| Pruebas PHP | Pest 4.6.3 | `composer.lock` | ✔ |
| Base de datos | PostgreSQL (`pgsql`) + Oracle (`yajra/laravel-oci8`) | `config/database.php:34,57`, `composer.json:21` | ✔ (fuera del alcance de este análisis) |

**Diferencias con lo supuesto en el encargo:**

- `svelte.config.*` **no existe**; `@sveltejs/vite-plugin-svelte` funciona con valores por defecto.
- **Ziggy no está instalado** (no aparece en `composer.lock`), pero `tsconfig.json:35-37` conserva un `paths` a `ziggy-js` y `resources/js/README.md:30` lo lista como herramienta. Es un residuo.
- **No hay generador de tipos** (`typescript-transformer` ausente): los tipos de dominio se escriben a mano. Por eso «tipos duplicados frente a los generados» no aplica; lo que hay son tipos duplicados entre archivos manuales (ARQ-012).
- Raíz del frontend: `resources/js/` ✔ (más `resources/css/app.css`, 659 líneas, y `resources/views/app.blade.php`).

## 3. Reglas de arquitectura (R1…Rn)

Se buscó en `README*`, `CLAUDE.md` (**no existe**), `AGENTS.md` (no existe), `CONTRIBUTING*` (no existe), `docs/`, `.github/`, `.cursor/rules/`, `components.json` y la configuración. Hay **cuatro documentos de estructura que se contradicen** (ver ARQ-003); aquí se listan las reglas que cada uno enuncia y si el código actual las cumple.

| ID | Regla | Fuente | Estado | Hallazgo |
|---|---|---|---|---|
| **R1** | Inertia resuelve cada página **por nombre** desde `resources/js/pages/**/*.svelte`; `pages/` contiene páginas | `app.ts:8-9`, `ssr.ts:12-13`, `config/inertia.php:76-78`, `.cursor/rules/laravel-boost.mdc:130`, `resources/js/README.md:77` | ✘ Parcial: de 109 archivos en `pages/`, solo 64 son páginas vivas | ARQ-004, ARQ-009 |
| **R2** | Componentes propios en `components/custom/{admin,layout,navigation,auth,common}`; `components/ui` es solo shadcn | `resources/js/README.md:40-75`, `components/REORGANIZATION_PLAN.md:1-55` | ✘ Existen además `components/{admin,docente,student,ayudante,jefe-carrera,mensajeria}` y `components/SyllabusEditor.svelte` fuera de `custom/` | ARQ-001 |
| **R3** | Nombres: `PascalCase.svelte`; TS `camelCase.ts` o `kebab-case.ts`; hooks `useName.svelte.ts`; tipos `name.types.ts` | `resources/js/README.md:117-121` | ✘ 49 `.svelte` en `camelCase`; `Programas_New.svelte`; tipos sin sufijo `.types` (`types/actividad.ts`, `agenda.ts`, `rubrica.ts`) | ARQ-007, ARQ-012 |
| **R4** | `hooks/` = hooks con runes; `lib/` = utilidades; `types/` = tipos | `resources/js/README.md:90-107` | ✘ `lib/composables/` también contiene hooks; `utils/` convive con `lib/`; `hooks/formatName.ts` no es un hook | ARQ-011 |
| **R5** | Hogares canónicos del código compartido: formateo en `@/utils/formatters`; `cn` en `@/lib/utils`; validadores en `@/lib/validators`; permisos en `@/lib/constants/permissions`, `@/lib/composables/usePermissions`, `@/services/permissionValidator`; filtros en `@/lib/composables/useFilteredList`; iniciales en `@/hooks/useInitials`; constantes en `@/constants/admin` | `resources/js/modules/shared/README.md:9-21` | ✘ `lib/validators.ts` y `lib/constants/permissions.ts` no los importa nadie; `formatDate`/`initials` reimplementados en 11 archivos | ARQ-008 |
| **R6** | La lógica de rol vive en `pages/{rol}/`; los componentes de entidad en `modules/resources/{entidad}/` | `resources/js/modules/shared/README.md:35-36` | ✘ Hay componentes de rol en `components/{rol}` y en `pages/{rol}/components`; páginas de un rol importan páginas de otro | ARQ-001, ARQ-006 |
| **R7** | Prohibido `fetch`/`axios`/`XMLHttpRequest` hacia el backend; usar `Link`, `useForm`, `router` | `docs/0001-uso-de-inertia-sobre-rest.md:11,13`, `.github/copilot-instructions.md:20` | ✘ 27 archivos con `fetch(`, 3 con `axios` en código de dominio (más `bootstrap.ts`), 6 leyendo `csrf-token` a mano | ARQ-005 |
| **R8** | Alias de shadcn: `@/components`, `@/components/ui`, `@/lib/utils`, `@/hooks`, `@/lib`; `components/ui` queda fuera de lint, formato y `tsc` | `components.json:7-12`, `eslint.config.js:73`, `.prettierignore:1`, `tsconfig.json:122` | ✔ | — |
| **R9** | Un solo alias: `@/` → `resources/js` | `vite.config.js:29`, `tsconfig.json:32-34` | ✔ | — |
| **R10** | No mezclar lógica de negocio en componentes de UI; componentes pequeños y enfocados | `resources/js/README.md:343,349` | ✘ Ver ARQ-005 y ARQ-015 | ARQ-005, ARQ-015 |
| **R11** *(propuesta histórica, no adoptada)* | `core/` + `modules/<dominio>/` con dependencias unidireccionales (`pages → modules → core`, sin imports entre módulos) | `docs/FRONTEND_REFACTOR_MODULAR.md:65-200` (2026-08-17) | ✘ `resources/js/core/` **no existe**; `modules/` solo tiene `resources/` y `shared/` | ARQ-003 |

Reglas **deducidas del código** (marcadas **[inferido]** porque ningún documento las enuncia):

| ID | Convención dominante | Evidencia |
|---|---|---|
| **R12 [inferido]** | El CRUD administrativo se organiza como `modules/resources/<entidad>/` con `components/` y, según el caso, `services/`, `types/`, `utils/` y un `index.ts` en la raíz de la entidad | 13 entidades (ver árbol §4); solo 9 tienen `index.ts` en la raíz (faltan en `carrera`, `curso`, `facultad`, `bibliografia`) |
| **R13 [inferido]** | Cada página importa explícitamente el layout de su rol (`AdminLayout`, `DocenteLayout`, `StudentLayout`, `AyudanteLayout`, `AppLayout`, `AuthLayout`) | `rg -o "import \w+ from '@/layouts/[^']+'" resources/js/pages \| sort \| uniq -c` → 20 / 18 / 10 / 6 / 5 / 3 |
| **R14 [inferido]** | `pages/<rol>/` espeja el espacio de nombres del controlador (`Admin`, `Docente`, `Student`, `Ayudante`, `Auth`, `Settings`) | `ls app/Http/Controllers` frente a `ls resources/js/pages`; por eso la carpeta se llama `student` y no `estudiante` |

## 4. Árbol actual de `resources/js/` (4 niveles, con conteo de archivos versionados)

Comando: `git ls-files resources/js` agrupado por carpeta (el árbol se generó con un script de solo lectura sobre esa lista). Entre paréntesis: archivos en toda la rama; «sueltos» = archivos directamente en esa carpeta cuando también tiene subcarpetas.

```
resources/js/   (689 versionados + 169 generados en disco)
├── app.ts · ssr.ts · bootstrap.ts · README.md · COMPONENTS.md
├── components/  (394, 3 sueltos: index.ts, REORGANIZATION_PLAN.md, SyllabusEditor.svelte)
│   ├── admin/  (7)                         ← componentes de admin FUERA de custom/
│   ├── ayudante/  (3)
│   ├── custom/  (46, 2 sueltos)
│   │   ├── admin/  (6, 3 sueltos)
│   │   │   └── permissions-modal/  (3)     ← 2 de los 3 archivos miden 0 bytes
│   │   ├── auth/  (3) · common/  (16) · dashboard/  (2) · layout/  (11) · navigation/  (6)
│   ├── docente/  (17, 14 sueltos)
│   │   └── permisos/  (3)
│   ├── jefe-carrera/  (1) · mensajeria/  (2) · student/  (5)
│   └── ui/  (310)                          ← shadcn-svelte, 49 carpetas (excluido de la evaluación)
├── constants/  (1)
├── hooks/  (5)
├── layouts/  (12, 6 sueltos)  →  app/ (2) · auth/ (3) · settings/ (1)
├── lib/  (13, 8 sueltos)      →  actions/ (1) · composables/ (3) · constants/ (1)
├── modules/  (120)
│   ├── resources/  (119)       ← una carpeta por entidad, cada una con components/ services/ types/ utils/
│   │   ├── actividad (7) · asignatura (6) · bibliografia (3) · calendario (16) · carrera (4)
│   │   ├── curso (23: components 20, services 2, types 1) · departamento (5) · detalle-malla (7)
│   │   ├── facultad (5) · inscripcion (7) · plan (7) · programa (21) · usuario (8)
│   └── shared/  (1: README.md)
├── pages/  (109, 3 sueltos: Dashboard.svelte, SinRol.svelte, Welcome.svelte)
│   ├── admin/  (17: 16 sueltos + Programas/)
│   ├── auth/ (8) · dashboards/ (3) · jefe-carrera/ (4) · settings/ (4)
│   ├── ayudante/  (4: 2 sueltos + Courses/ 2)
│   ├── docente/  (34: 18 sueltos + Activities/ 9 [Agenda/ 1, components/ 5] + components/ 7)
│   └── student/  (32: 4 sueltos + Activities/ 18 [Agenda/ 6, cards/ 9] + Courses/ 10 [Bibs/ 1, components/ 5])
├── services/  (1: permissionValidator.ts)
├── types/  (22, 13 sueltos)  →  controllers/ (5) · permissions/ (3) · usuarios/ (1)
└── utils/  (7)

GENERADOS (en .gitignore, excluidos de la evaluación pero sí del análisis de impacto):
  actions/ (74) · routes/ (94) · wayfinder/ (1)       ← los escribe el plugin de Wayfinder (vite.config.js:17-19)
```

## 5. Métricas (con el comando que las produce)

### 5.1 Archivos por tipo y por carpeta

| Dato | Valor | Comando |
|---|---|---|
| Versionados en `resources/js` | **689** | `git ls-files resources/js \| wc -l` |
| `.svelte` | 529 | `git ls-files resources/js \| grep -c '\.svelte$'` |
| `.ts` (142) + `.svelte.ts` (5) + `.d.ts` (9) | 156 | `git ls-files resources/js \| grep -c '\.ts$'` |
| `.md` | 4 (`README.md`, `COMPONENTS.md`, `components/REORGANIZATION_PLAN.md`, `modules/shared/README.md`) | `git ls-files resources/js \| grep '\.md$'` |
| `.js` / `.css` | 0 / 0 (el CSS vive en `resources/css/app.css`) | — |
| Código propio evaluado (sin `components/ui`, sin `.md`) | **375** | `git ls-files resources/js \| grep -v 'components/ui/' \| grep -E '\.(svelte\|ts)$' \| wc -l` |
| Generados por Wayfinder (no versionados) | 169 (`actions` 74, `routes` 94, `wayfinder` 1) | `find resources/js/actions resources/js/routes resources/js/wayfinder -type f \| wc -l` |

Por capa (conteo de archivos versionados): `pages` 109 · `modules/resources` 119 · `components/custom` 46 · `components/{rol}` 35 (admin 7, ayudante 3, docente 17, jefe-carrera 1, mensajeria 2, student 5) · `types` 22 · `lib` 13 · `layouts` 12 · `utils` 7 · `hooks` 5 · `constants` 1 · `services` 1 · `components/ui` 310.

### 5.2 Profundidad y carpetas con muchos archivos

| Dato | Valor | Comando |
|---|---|---|
| Profundidad máxima | **4 carpetas** bajo `resources/js` (p. ej. `components/custom/admin/permissions-modal/PermissionsModal.svelte`, `pages/student/Activities/Agenda/Rubrica.svelte`) | `git ls-files resources/js \| awk -F/ '{print NF-3}' \| sort -n \| tail -1` |
| Carpetas con > 15 archivos sueltos (propias) | **4**: `modules/resources/curso/components` (20), `pages/docente` (18), `components/custom/common` (16), `pages/admin` (16) | `git ls-files resources/js \| xargs -n1 dirname \| sort \| uniq -c \| awk '$1>15'` |
| Ídem en `components/ui` (shadcn) | 3: `sidebar` (26), `calendar` (19), `range-calendar` (17) | mismo comando |

### 5.3 Archivos de más de 300 líneas

Comando: `git ls-files resources/js \| grep -v 'components/ui/' \| grep -E '\.(svelte\|ts)$' \| xargs wc -l \| awk '$1>300 && $2!="total"'`

**73 archivos** (de 375): 38 en `pages`, 24 en `modules`, 9 en `components`, 1 en `types`, 1 en `utils`. Distribución: 7 con más de 1000 líneas, 20 entre 500 y 1000, 46 entre 300 y 500. Los 12 mayores:

| Líneas | Archivo |
|---|---|
| 2846 | `modules/resources/curso/components/cursoWizardModal.svelte` |
| 2078 | `components/custom/admin/permissions-modal/PermissionsModal.svelte` |
| 1260 | `pages/docente/Programa.svelte` |
| 1246 | `pages/docente/Activities/Index.svelte` |
| 1192 | `pages/docente/Activities/RubricaEditor.svelte` |
| 1187 | `modules/resources/programa/components/ProgramaWizardSteps.svelte` |
| 1156 | `pages/jefe-carrera/Seguimiento.svelte` |
| 936 | `pages/docente/SyllabusWizard.svelte` |
| 899 | `pages/docente/Actividades.svelte` |
| 898 | `pages/admin/Cursos.svelte` |
| 897 | `pages/docente/CursoDetalle.svelte` |
| 801 | `components/custom/admin/DataTable.svelte` |

### 5.4 Nombres de componente duplicados en carpetas distintas

Comando: agrupar por nombre base en minúsculas (`analizar-frontend.mjs` → clave `dupSvelte`, `dupTs`).

| Nombre | Ubicaciones | Lectura |
|---|---|---|
| `Dashboard.svelte` ×5, `Index.svelte` ×5, `Mensajeria.svelte` ×3, `Cursos.svelte` ×2, `Syllabus.svelte` ×2, `Show.svelte` ×2, `Perfil.svelte` ×2 | `pages/<rol>/…` | Esperado: el nombre de Inertia incluye el rol (`docente/Dashboard`). El problema es que en el editor y en el buscador por nombre de archivo salen ×5 |
| `MensajesSinLeerCard.svelte` ×2 | `components/ayudante/` (104 líneas) y `components/student/` (72) | **Duplicado real y divergido** (el diff muestra campos y comentarios distintos) |
| `types.ts` ×2 | `modules/resources/bibliografia/` y `modules/resources/calendario/` | Nombre genérico |
| `responses.d.ts` ×2 | `types/controllers/AssigmentWizardController/` y `types/controllers/UsuarioController/` | Nombre genérico |

### 5.5 Inconsistencias de nombres

| Aspecto | Datos | Comando |
|---|---|---|
| Casing de `.svelte` propios (sin `ui`) | PascalCase 224 · camelCase **49** (todos en `modules/resources/*/components`) · snake/mixto 1 (`pages/admin/Programas_New.svelte`) | `analizar-frontend.mjs` → `svelteCasing` |
| Casing dentro de una misma carpeta | `modules/resources/curso/components/` mezcla `cursoCard.svelte` y `ComponentePermisosModal.svelte` | `ls resources/js/modules/resources/curso/components` |
| Carpetas en PascalCase | `pages/{admin/Programas, ayudante/Courses, docente/Activities, docente/Activities/Agenda, student/Activities, student/Activities/Agenda, student/Courses, student/Courses/Bibs}` y `types/controllers/*Controller` (las demás son minúsculas/kebab) | `analizar-frontend.mjs` → `dirNamesNonKebabLower` |
| Idioma mixto | `Activities`/`Courses`/`Agenda`/`Bibs`/`cards` (inglés) junto a `Actividades`/`Cursos`/`Asistencia` (español) en `pages/docente`; `student` frente a `estudiante` | `ls resources/js/pages/docente` |
| Typo | `types/controllers/AssigmentWizardController/` (el controlador real es `app/Http/Controllers/Admin/AssignmentWizardController.php`) | `rg -l "AssigmentWizardController" resources/js` |
| `index` frente a nombre explícito | 81 `index.ts` (barrels), 49 de ellos en `components/ui` y 32 propios; además `Index.svelte` ×5 como nombre de página | `git ls-files resources/js \| grep -c '/index\.ts$'` |
| Singular/plural | `hooks`, `layouts`, `types`, `utils`, `constants`, `services`, `modules`, `pages`, `dashboards` en plural; `lib`, `modules/resources/<entidad>` en singular; `lib/constants` frente a `constants`, `lib/actions` frente a `actions` (generado) | `ls resources/js` |

### 5.6 Componentes globales usados por una sola página, y componentes «de página» usados por varias

Cálculo: grafo de imports resuelto por nombre a través de barrels; «usado por» = páginas desde las que el archivo es alcanzable. Comando: `analizar-frontend.mjs` → `globalSingleUse`.

- De **153** componentes `.svelte` en `components/**` (sin `ui`) y `modules/**`: **102 (67 %)** los alcanza **una sola** página; 15 los alcanzan varias páginas de un solo rol; **24** los alcanzan páginas de más de un rol; **12** no los alcanza ninguna.
- Ejemplos de candidatos a colocalizar: los 10 componentes de `modules/resources/calendario/components/` solo los usa `pages/docente/Calendario.svelte`; 10 de los 17 de `components/docente/` (las tarjetas del dashboard) solo los usa `pages/docente/Dashboard.svelte`; 17 de los 19 `.svelte` de `modules/resources/curso/components/` los usa una sola página (`admin/Cursos.svelte` o `docente/CursoDetalle.svelte`).
- Candidatos a pasar a compartido (hoy dentro de `pages/`): `pages/docente/components/ActividadesPorEstado.svelte` (3 páginas: `Actividades`, `ActividadesSeguimiento`, `CursoDetalle`), `AsistenciaPanel.svelte` (2), `EstudianteDetalleModal.svelte` (2), y `pages/student/Activities/Agenda/Rubrica.svelte` (4 importadores, **dos de ellos páginas docentes**), `AgendaHilo.svelte` (2, una docente).

### 5.7 Huérfanos e inalcanzables

Dos niveles de evidencia: (a) **sin importadores** (ni directos ni a través de un barrel por nombre) = 28 archivos; (b) **inalcanzables** desde cualquier página o punto de entrada = 18 archivos + 21 barrels. Se confirmó cada uno con `rg -w "<nombre>" resources routes app tests` (ver ARQ-010 para la lista). Las **109 páginas** se clasifican aparte, porque `import.meta.glob` las resuelve aunque nadie las use: **64 vivas** (un PHP las renderiza), **34 sub-componentes** (las importa otra página) y **11 sin ruta** (ni PHP ni JS las referencian). Comando: `node docs/arquitectura-frontend/herramientas/generar-arbol-visual.mjs` (ver ARQ-004 y ARQ-009).

### 5.8 Mezcla de responsabilidades

Conteo de archivos propios (no `ui`) que contienen cada patrón. Comando: `analizar-frontend.mjs` → `mix`.

| Patrón | Archivos | Dónde |
|---|---|---|
| `fetch(` | **27** | 13 en `modules/resources`, 9 en `pages`, 3 en `components`, 2 en `lib` |
| `axios` | **5** | 3 de dominio (`modules/resources/programa/services/programaApi.ts`, `modules/resources/inscripcion/services/inscripcionApi.ts`, `modules/resources/programa/components/BibliografiaModal.svelte`) + `bootstrap.ts` + `types/global.d.ts` |
| `router.get/post/put/patch/delete/visit/reload` | 59 | 31 en `pages`, 19 en `modules/resources` |
| `useForm` / componente `<Form>` | 7 / 15 | — |
| Lectura manual de `meta[name=csrf-token]` | 6 | `resources/views/app.blade.php:7-8` lo documenta como pensado para `fetch()` a mano |
| URL cruda `'/admin/…'`, `'/docente/…'`, `'/estudiante/…'` en strings | **122** archivos | frente a **20** archivos que importan `@/actions`, `@/routes` o `@/wayfinder` (casi todos auth/settings) |
| `localStorage`/`sessionStorage` | 6 | — |

Estado global: no hay stores globales dispersos. Hay 3 módulos con runes (`hooks/is-mobile.svelte.ts`, `hooks/useAppearance.svelte.ts`, `lib/two-factor-auth.svelte.ts`) y 2 que usan `svelte/store` clásico (`lib/composables/useFilteredList.ts`, `lib/composables/usePermissions.ts`). El estado compartido real viaja por `$page.props` (Inertia).

### 5.9 Tipos duplicados

Comando: `analizar-frontend.mjs` → `dupTypes`, `localTypesDup`.

- 8 nombres exportados desde más de un archivo: `Seccion`, `TipoSeccion`, `EstudianteDisponible`, `SeccionPrograma`, `Carrera`, `Asignatura`, `Curso`, `Permission`.
- 7 componentes `.svelte` redeclaran localmente `interface Curso`; 5 redeclaran `Estado`; 4 cada uno `Programa`, `UserType`, `Estudiante`, `ComponenteCurso`, `GrupoData`. Hay 254 `interface Props` locales (normal en Svelte 5).

### 5.10 Imports: alias frente a relativos

| Dato | Valor |
|---|---|
| Imports con alias `@/` | 1006 |
| Imports relativos | 566 |
| Relativos que suben 2 o más niveles (`../../`) | **3**, y los tres cruzan de rol (docente → student): `pages/docente/Activities/Agenda/AgendaDocente.svelte:26-27`, `pages/docente/Activities/RubricaEditor.svelte:4` |
| Imports con alias que apuntan a un archivo de **la misma carpeta** | 23 (p. ej. `components/docente/ProximasFechasCard.svelte:13-14`) |
| Imports sin resolver | 4: `app.ts:3` (`../css/app.css`, correcto), `types/global.d.ts:3` (`./`), `types/controllers/AssigmentWizardController/responses.d.ts:1` (`./permissions.types`, **roto**), `ProgramaDetailView.svelte:9` (comentado) |

### 5.11 Dependencias circulares

Detección parcial (imports estáticos + barrels). **0 ciclos en código propio.** Los únicos 4 ciclos están en `components/ui` (generado por shadcn): `dialog`, `calendar`, `range-calendar`, `scroll-area` (cada `index.ts` ⇄ un componente de su carpeta). Para confirmación completa se recomienda `madge --circular --extensions ts,svelte resources/js` (**no se ejecutó**: no está instalado).

## 6. Qué se excluyó de la evaluación de ubicación

| Carpeta | Motivo | Archivos |
|---|---|---|
| `node_modules`, `vendor`, `public/build` | Terceros / salida de build | — |
| `resources/js/actions`, `resources/js/routes`, `resources/js/wayfinder` | Generado por Wayfinder; en `.gitignore:10-12` | 169 |
| `resources/js/components/ui` | Código de shadcn-svelte, excluido de lint/format/tsc (R8) | 310 |

Todo lo excluido **sí** se considera en [`05-impacto.md`](./05-impacto.md) (alias de shadcn, ignores, plugin de Wayfinder).

## 7. Baseline de verificación (antes de cualquier cambio)

| Verificación | Resultado hoy | Cómo se obtuvo |
|---|---|---|
| `svelte-check` | **3 errores, 34 avisos**, 18 archivos con problemas (85 s) | `node node_modules/svelte-check/bin/svelte-check --tsconfig ./tsconfig.json --output machine` |
| Errores base | `components/custom/common/UserMenuContent.svelte:29` (`estudiante` no existe en `User`); `modules/resources/programa/utils/syllabusTexto.ts:80` (`cita`); `pages/student/Activities/Agenda/AgendaHilo.svelte:431` (string \| number) | idem |
| `npm run build`, `npm run lint`, `php artisan test` | **No se ejecutaron**: `build` escribe en `public/build`, `lint` corre `eslint . --fix`, y los tests tocan la base de datos; todos exceden «solo lectura» | — |

Cualquier lote de migración debe dejar `svelte-check` en **≤ 3 errores y ≤ 34 avisos** (no peor que este baseline).
