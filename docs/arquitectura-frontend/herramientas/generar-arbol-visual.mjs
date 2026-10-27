// Genera un visor HTML autocontenido (sin red, sin dependencias) del árbol de resources/js.
// SOLO LECTURA sobre el repo: el único archivo que escribe es el HTML de salida.
//
// Uso (desde la raíz del repo):
//   node docs/arquitectura-frontend/herramientas/generar-arbol-visual.mjs [--out arbol.html] [--mapa mapa.json]
//
//   --out    Ruta del HTML. Por defecto: docs/arquitectura-frontend/herramientas/arbol-frontend.html
//   --mapa   JSON de migración [{ "from": "", "to": "" | null, "batch": 1, "finding": "ARQ-000" }].
//            Si se pasa, el visor añade la vista «Propuesta» y marca cada archivo con su lote.
//
// Por dentro ejecuta analizar-frontend.mjs (grafo de imports) y lo cruza con las referencias PHP
// a páginas de Inertia para clasificar cada archivo de pages/ como página viva, sub-componente o sin ruta.
import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const here = path.dirname(fileURLToPath(import.meta.url));
const arg = (name) => {
  const i = process.argv.indexOf(name);
  return i > 0 ? process.argv[i + 1] : undefined;
};
const outHtml = arg('--out') ?? path.join(here, 'arbol-frontend.html');
const mapaPath = arg('--mapa');

const SRC = 'resources/js';
if (!fs.existsSync(SRC)) {
  console.error('Ejecuta este script desde la raíz del repositorio (no se encontró resources/js).');
  process.exit(1);
}

// 1) Análisis de imports (reutiliza la herramienta existente)
const tmpJson = path.join(os.tmpdir(), 'frontend-analisis-arbol.json');
execFileSync(process.execPath, [path.join(here, 'analizar-frontend.mjs'), '--out', tmpJson], { stdio: 'ignore' });
const R = JSON.parse(fs.readFileSync(tmpJson, 'utf8'));

const rel = (p) => p.replace(/^resources\/js\//, '');
const tracked = execFileSync('git', ['ls-files', SRC], { encoding: 'utf8' }).split('\n').filter(Boolean);

// 2) Texto PHP para decidir si una página de Inertia está referenciada por el backend
const phpChunks = [];
const walkPhp = (d) => {
  for (const e of fs.readdirSync(d, { withFileTypes: true })) {
    const p = path.posix.join(d, e.name);
    if (e.isDirectory()) {
      if (e.name !== 'vendor' && e.name !== 'node_modules') walkPhp(p);
    } else if (e.name.endsWith('.php')) phpChunks.push(fs.readFileSync(p, 'utf8'));
  }
};
['app', 'routes'].forEach((d) => fs.existsSync(d) && walkPhp(d));
const phpText = phpChunks.join('\n');
const referencedByPhp = (name) => phpText.includes(`'${name}'`) || phpText.includes(`"${name}"`);

// 3) Conjuntos de marcas
const set = (arr) => new Set(arr);
const orphan = set(R.orphans.map((o) => o.f));
const unreach = set([...R.unreachable, ...R.unreachableBarrels]);
const fetchSet = set(Object.entries(R.mix).filter(([, v]) => v.fetch || v.axios).map(([f]) => f));
const rawSet = set(Object.entries(R.mix).filter(([, v]) => v.rawUrl).map(([f]) => f));
const wf = set(R.wayfinderUsers);
const single = new Map(R.globalSingleUse.map((x) => [x.f, x.reachingPages.length]));
const roleOf = (f) => {
  const p = f.split('/'); // resources/js/pages/<rol>/...
  return p[2] === 'pages' && p.length > 4 ? p[3] : null; // pages/Dashboard.svelte (raíz) no pertenece a ningún rol
};
const cross = set(
  [...R.relDeep.map((x) => x[0]), ...R.pagesToPages.filter(([a, , spec]) => {
    const target = path.posix.normalize(path.posix.join(path.posix.dirname(a), spec));
    return roleOf(a) && roleOf(target) && roleOf(a) !== roleOf(target);
  }).map((x) => x[0])],
);
const flowIds = Object.keys(R.flows);
const flowOf = {};
flowIds.forEach((k) => {
  const id = k.split(' ')[0]; // «F1», «F1b», «F2»… igual que en 02-diagnostico.md
  for (const f of R.flows[k].coreList) (flowOf[f] ||= []).push(id);
});
const flows = Object.fromEntries(flowIds.map((k) => [k.split(' ')[0], k.slice(k.indexOf(' ') + 1)]));

// 4) Mapa de migración (opcional)
let mapa = null;
if (mapaPath) {
  const arr = JSON.parse(fs.readFileSync(mapaPath, 'utf8'));
  mapa = new Map(arr.map((m) => [rel(m.from), { to: m.to === null ? null : rel(m.to), batch: m.batch, finding: m.finding }]));
}

// 5) Datos por archivo
const importedBy = R.usedBy;
const imports = {};
for (const [f, importers] of Object.entries(importedBy)) for (const i of importers) (imports[i] ||= []).push(f);
const lineCount = (f) => (fs.readFileSync(f, 'utf8').match(/\n/g) || []).length;

const files = tracked.map((f) => {
  const l = lineCount(f);
  const ui = f.startsWith('resources/js/components/ui/');
  const flags = [];
  if (ui) flags.push('ui');
  const esCodigo = /.(svelte|ts)$/.test(f);
  if (esCodigo && l > 1000) flags.push('huge');
  else if (esCodigo && l > 300 && !ui) flags.push('big');
  if (orphan.has(f)) flags.push('orphan');
  if (unreach.has(f)) flags.push('unreach');
  if (fetchSet.has(f)) flags.push('fetch');
  if (rawSet.has(f)) flags.push('raw');
  if (wf.has(f)) flags.push('wf');
  if (cross.has(f)) flags.push('cross');
  if (single.get(f) === 1) flags.push('uno');
  if (!ui && f.endsWith('.svelte') && /^[a-z]/.test(path.posix.basename(f))) flags.push('camel');
  if (f.startsWith('resources/js/pages/') && f.endsWith('.svelte')) {
    const name = f.slice('resources/js/pages/'.length, -'.svelte'.length);
    if (referencedByPhp(name)) flags.push('page');
    else if ((importedBy[f] || []).length) flags.push('sub');
    else flags.push('dead');
  }
  const e = {
    p: rel(f),
    l,
    f: flags,
    iu: (importedBy[f] || []).map(rel),
    ii: (imports[f] || []).map(rel),
  };
  if (single.has(f)) e.np = single.get(f);
  if (flowOf[f]) e.fl = flowOf[f];
  if (mapa) {
    const m = mapa.get(rel(f));
    if (m) {
      e.to = m.to;
      e.lote = m.batch;
      e.arq = m.finding;
    }
  }
  return e;
});

const generated = {};
for (const d of ['actions', 'routes', 'wayfinder']) {
  const root = path.posix.join(SRC, d);
  let n = 0;
  const walk = (p) => fs.readdirSync(p, { withFileTypes: true }).forEach((e) => (e.isDirectory() ? walk(path.posix.join(p, e.name)) : n++));
  if (fs.existsSync(root)) walk(root);
  generated[d] = n;
}

const head = execFileSync('git', ['rev-parse', '--short', 'HEAD'], { encoding: 'utf8' }).trim();
const data = {
  meta: { fecha: new Date().toISOString().slice(0, 10), commit: head, mapa: !!mapa },
  files,
  generated,
  flows,
};

const template = fs.readFileSync(path.join(here, 'arbol-frontend.plantilla.html'), 'utf8');
const json = JSON.stringify(data).replace(/</g, '\\u003c');
fs.writeFileSync(outHtml, template.replace('/*__DATOS__*/ null', json));
const count = (flag) => files.filter((f) => f.f.includes(flag)).length;
console.log(`HTML escrito en ${outHtml}`);
console.log(`archivos: ${files.length} | páginas vivas ${count('page')} · sub-componentes ${count('sub')} · sin ruta ${count('dead')} | inalcanzables ${count('unreach')} | >300 líneas ${count('big') + count('huge')}`);
