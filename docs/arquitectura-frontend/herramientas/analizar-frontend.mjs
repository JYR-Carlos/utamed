// Análisis estático de SOLO LECTURA de resources/js (grafo de imports, huérfanos, tamaños, flujos).
// Ejecutar desde la raíz del repo:
//   node docs/arquitectura-frontend/herramientas/analizar-frontend.mjs [--out ruta.json]
// No escribe nada en el repo: el JSON se guarda en --out (por defecto, en el directorio temporal del sistema).
// Limitaciones: detecta imports con expresiones regulares (no parsea el AST), de modo que un import
// escrito dentro de un comentario cuenta como import; los .svelte se leen completos (script y plantilla).
import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';

const argOut = process.argv.indexOf('--out');
const out = argOut > 0 ? process.argv[argOut + 1] : path.join(os.tmpdir(), 'frontend-analisis.json');

const SRC = 'resources/js';
// Archivos versionados (lo que se evalúa) y archivos en disco (incluye lo generado por Wayfinder, que está en .gitignore).
const tracked = execFileSync('git', ['ls-files', SRC], { encoding: 'utf8' }).split('\n').filter(Boolean);
const walk = (d, acc = []) => {
  for (const e of fs.readdirSync(d, { withFileTypes: true })) {
    const p = path.posix.join(d, e.name);
    if (e.isDirectory()) walk(p, acc);
    else acc.push(p);
  }
  return acc;
};
const disk = walk(SRC).sort();
const diskSet = new Set(disk);
const trackedSet = new Set(tracked);

const isCode = (f) => /\.(svelte|ts|js)$/.test(f);
const isGenerated = (f) => /^resources\/js\/(actions|routes|wayfinder)\//.test(f);
const isUi = (f) => f.startsWith('resources/js/components/ui/');

const read = (f) => fs.readFileSync(f, 'utf8');
// Mismo criterio que `wc -l`: cuenta saltos de línea.
const lines = (s) => (s.match(/\n/g) || []).length;

// ---------- resolución de imports ----------
const EXTS = ['', '.ts', '.svelte', '.js', '.svelte.ts', '.d.ts'];
function resolveSpec(fromFile, spec) {
  let base;
  if (spec.startsWith('@/')) base = path.posix.join(SRC, spec.slice(2));
  else if (spec.startsWith('./') || spec.startsWith('../')) base = path.posix.join(path.posix.dirname(fromFile), spec);
  else return { external: true };
  for (const e of EXTS) if (diskSet.has(base + e)) return { file: base + e };
  if (base.endsWith('.js')) {
    const stem = base.slice(0, -3);
    for (const e of ['.ts', '.svelte.ts', '.svelte', '.d.ts']) if (diskSet.has(stem + e)) return { file: stem + e };
    for (const i of ['/index.ts', '/index.svelte']) if (diskSet.has(stem + i)) return { file: stem + i };
  }
  for (const i of ['/index.ts', '/index.svelte', '/index.js']) if (diskSet.has(base + i)) return { file: base + i };
  return { unresolved: base };
}

const importRe = /\b(import|export)\s+(type\s+)?(?:([\w*${}\s,]+?)\s+from\s+)?['"]([^'"]+)['"]/g;
const dynRe = /\bimport\(\s*['"]([^'"]+)['"]\s*\)/g;

function parseSpecifiers(clause) {
  // devuelve {default?:bool, names:[orig], ns:bool}
  const r = { default: false, names: [], ns: false };
  if (!clause) return r;
  let c = clause.trim();
  if (c.startsWith('*')) { r.ns = true; return r; }
  const brace = c.match(/\{([\s\S]*)\}/);
  if (brace) {
    for (const part of brace[1].split(',')) {
      const p = part.trim().replace(/^type\s+/, '');
      if (!p) continue;
      r.names.push(p.split(/\s+as\s+/)[0].trim());
    }
    c = c.replace(/\{[\s\S]*\}/, '').replace(/,\s*$/, '').trim();
  }
  if (c && !c.startsWith('*')) r.default = true;
  if (c.startsWith('*')) r.ns = true;
  return r;
}

const info = {}; // file -> {lines, imports:[{spec,kind,resolved,names,default,ns,typeOnly,line}], text}
for (const f of disk) {
  if (!isCode(f)) continue;
  if (isGenerated(f)) { info[f] = { lines: 0, imports: [], generated: true }; continue; }
  const text = read(f);
  const imports = [];
  let m;
  importRe.lastIndex = 0;
  while ((m = importRe.exec(text))) {
    const kind = m[1];
    const spec = m[4];
    const sp = parseSpecifiers(m[3]);
    const line = text.slice(0, m.index).split('\n').length;
    imports.push({ kind, spec, line, typeOnly: !!m[2], ...sp, res: resolveSpec(f, spec) });
  }
  dynRe.lastIndex = 0;
  while ((m = dynRe.exec(text))) {
    const line = text.slice(0, m.index).split('\n').length;
    imports.push({ kind: 'dynamic', spec: m[1], line, default: true, names: [], ns: true, res: resolveSpec(f, m[1]) });
  }
  info[f] = { lines: lines(text), imports };
}

// ---------- barrels: nombre -> archivo final ----------
const isBarrel = (f) => /\/index\.(ts|js)$/.test(f) && !isGenerated(f);
function barrelMap(f, seen = new Set()) {
  // devuelve Map(name -> Set(files)), y 'star' -> Set(files)
  if (seen.has(f)) return { names: new Map(), star: new Set(), origs: new Map() };
  seen.add(f);
  const names = new Map();
  const origs = new Map();
  const star = new Set();
  const text = read(f);
  const re = /\bexport\s+(type\s+)?(\*|\{[\s\S]*?\})(?:\s+as\s+(\w+))?\s+from\s+['"]([^'"]+)['"]/g;
  let m;
  while ((m = re.exec(text))) {
    const res = resolveSpec(f, m[4]);
    if (!res.file) continue;
    if (m[2] === '*') {
      if (m[3]) { names.set(m[3], new Set([res.file])); origs.set(m[3], 'default'); continue; }
      star.add(res.file);
    } else {
      for (const part of m[2].slice(1, -1).split(',')) {
        const p = part.trim().replace(/^type\s+/, '');
        if (!p) continue;
        const [orig, alias] = p.split(/\s+as\s+/).map((s) => s.trim());
        const exported = alias || orig;
        names.set(exported, new Set([res.file]));
        origs.set(exported, orig);
      }
    }
  }
  return { names, star, origs };
}
const barrelCache = {};
function resolveThroughBarrel(barrel, name, depth = 0) {
  if (depth > 6) return new Set();
  barrelCache[barrel] ||= barrelMap(barrel);
  const { names, star, origs } = barrelCache[barrel];
  const out = new Set();
  if (names.has(name)) for (const t of names.get(name)) { if (isBarrel(t)) for (const x of resolveThroughBarrel(t, origs.get(name), depth + 1)) out.add(x); else out.add(t); }
  else for (const s of star) { if (isBarrel(s)) for (const x of resolveThroughBarrel(s, name, depth + 1)) out.add(x); else out.add(s); }
  return out;
}
function allThroughBarrel(barrel, depth = 0) {
  if (depth > 6) return new Set();
  barrelCache[barrel] ||= barrelMap(barrel);
  const { names, star } = barrelCache[barrel];
  const out = new Set();
  for (const [, ts] of names) for (const t of ts) { if (isBarrel(t)) for (const x of allThroughBarrel(t, depth + 1)) out.add(x); else out.add(t); }
  for (const s of star) { if (isBarrel(s)) for (const x of allThroughBarrel(s, depth + 1)) out.add(x); else out.add(s); }
  return out;
}

// ---------- grafo de uso real ----------
const real = {}; // file -> Set(importer files) usos reales (no re-export)
const direct = {}; // incluye barrels como destino
const edgesReal = {}; // importer -> Set(files finales)
function addEdge(map, from, to) { (map[to] ||= new Set()).add(from); }
for (const [f, d] of Object.entries(info)) {
  edgesReal[f] = new Set();
  for (const imp of d.imports) {
    if (!imp.res.file) continue;
    const t = imp.res.file;
    if (imp.kind === 'export') { addEdge(direct, f, t); continue; } // re-export: no cuenta como uso real
    addEdge(direct, f, t);
    if (isBarrel(t)) {
      let finals = new Set();
      if (imp.ns || imp.default) finals = allThroughBarrel(t);
      for (const n of imp.names) for (const x of resolveThroughBarrel(t, n)) finals.add(x);
      for (const x of finals) { addEdge(real, f, x); edgesReal[f].add(x); }
      addEdge(real, f, t); edgesReal[f].add(t);
    } else { addEdge(real, f, t); edgesReal[f].add(t); }
  }
}

// ---------- categorías ----------
function layer(f) {
  const r = f.replace(/^resources\/js\//, '');
  const parts = r.split('/');
  if (parts.length === 1) return 'raíz';
  if (parts[0] === 'components' && parts[1] === 'ui') return 'components/ui';
  if (parts[0] === 'components' && parts[1] === 'custom') return 'components/custom';
  if (parts[0] === 'components') return parts.length === 2 ? 'components(raíz)' : 'components/' + parts[1] + '(por rol)';
  if (parts[0] === 'modules') return 'modules/' + parts[1];
  return parts[0];
}
const filesCode = Object.keys(info).filter((f) => !info[f].generated && trackedSet.has(f));

const res = {};

// 1. conteos por tipo
const byType = {};
for (const f of tracked) {
  const ext = f.endsWith('.svelte.ts') ? '.svelte.ts' : f.endsWith('.d.ts') ? '.d.ts' : path.extname(f);
  byType[ext] = (byType[ext] || 0) + 1;
}
res.byType = byType;

// 2. por capa (top-level) y por tipo
const byLayer = {};
for (const f of tracked) {
  const l = layer(f);
  byLayer[l] ||= { total: 0, svelte: 0, ts: 0, other: 0 };
  byLayer[l].total++;
  if (f.endsWith('.svelte')) byLayer[l].svelte++; else if (f.endsWith('.ts')) byLayer[l].ts++; else byLayer[l].other++;
}
res.byLayer = byLayer;

// 3. profundidad + carpetas
const dirCount = {};
let maxDepth = 0, maxDepthFile = '';
for (const f of tracked) {
  const d = path.posix.dirname(f);
  dirCount[d] = (dirCount[d] || 0) + 1;
  const depth = f.split('/').length - 3; // bajo resources/js, contando carpetas
  if (depth > maxDepth) { maxDepth = depth; maxDepthFile = f; }
}
res.maxDepth = { depthFolders: maxDepth, file: maxDepthFile };
res.dirsOver15 = Object.entries(dirCount).filter(([, n]) => n > 15).sort((a, b) => b[1] - a[1]);
res.dirsOver15NoUi = res.dirsOver15.filter(([d]) => !d.startsWith('resources/js/components/ui'));

// 4. >300 líneas
res.over300 = filesCode.filter((f) => info[f].lines > 300 && !isUi(f)).map((f) => [f, info[f].lines]).sort((a, b) => b[1] - a[1]);
res.over300ui = filesCode.filter((f) => info[f].lines > 300 && isUi(f)).map((f) => [f, info[f].lines]);

// 5. nombres duplicados
const byBase = {};
for (const f of tracked.filter((x) => x.endsWith('.svelte') && !isUi(x))) {
  const b = path.posix.basename(f).toLowerCase();
  (byBase[b] ||= []).push(f);
}
res.dupSvelte = Object.entries(byBase).filter(([, v]) => v.length > 1);
const byBaseTs = {};
for (const f of tracked.filter((x) => x.endsWith('.ts') && !isUi(x) && !/\/index\.ts$/.test(x))) {
  const b = path.posix.basename(f).toLowerCase();
  (byBaseTs[b] ||= []).push(f);
}
res.dupTs = Object.entries(byBaseTs).filter(([, v]) => v.length > 1);

// 6. nombres: casing
const caseOf = (name) => {
  const n = name.replace(/\.svelte\.ts$|\.d\.ts$|\.(svelte|ts|js|md)$/, '');
  if (/^[A-Z][A-Za-z0-9]*$/.test(n)) return 'PascalCase';
  if (/^[a-z][a-z0-9]*([A-Z][A-Za-z0-9]*)+$/.test(n)) return 'camelCase';
  if (/^[a-z][a-z0-9]*$/.test(n)) return 'lowercase(1 palabra)';
  if (/^[a-z0-9]+(-[a-z0-9]+)+$/.test(n)) return 'kebab-case';
  if (/_/.test(n)) return 'snake/mixto';
  return 'otro';
};
const nameCasing = {}; // por capa: svelte
for (const f of tracked.filter((x) => x.endsWith('.svelte') && !isUi(x))) {
  const l = layer(f);
  const c = caseOf(path.posix.basename(f));
  nameCasing[l] ||= {};
  nameCasing[l][c] = (nameCasing[l][c] || 0) + 1;
}
res.svelteCasing = nameCasing;
res.svelteCasingList = {};
for (const f of tracked.filter((x) => x.endsWith('.svelte') && !isUi(x))) {
  const c = caseOf(path.posix.basename(f));
  (res.svelteCasingList[c] ||= []).push(f);
}
const tsCasing = {};
for (const f of tracked.filter((x) => x.endsWith('.ts') && !isUi(x))) {
  const c = caseOf(path.posix.basename(f));
  (tsCasing[c] ||= []).push(f);
}
res.tsCasing = tsCasing;

// directorios: singular/plural/case
const dirs = new Set();
for (const f of tracked.filter((x) => !isUi(x))) {
  let d = path.posix.dirname(f);
  while (d.length > SRC.length) { dirs.add(d); d = path.posix.dirname(d); }
}
res.dirNames = [...dirs].sort().map((d) => [d, caseOf(path.posix.basename(d))]);
res.dirNamesNonKebabLower = res.dirNames.filter(([d]) => /[A-Z_]/.test(path.posix.basename(d)));

// 7. importadores por componente
const importersOf = (f) => [...(real[f] || [])];
const pagesOf = new Set(tracked.filter((f) => f.startsWith('resources/js/pages/') && f.endsWith('.svelte')));
// alcance de cada página (transitivo por edgesReal)
function reach(start) {
  const seen = new Set();
  const stack = [start];
  while (stack.length) {
    const x = stack.pop();
    for (const t of edgesReal[x] || []) if (!seen.has(t)) { seen.add(t); stack.push(t); }
  }
  return seen;
}
const reachByPage = {};
for (const p of pagesOf) reachByPage[p] = reach(p);
// páginas por archivo (alcance transitivo)
const pagesReaching = {};
for (const [p, set] of Object.entries(reachByPage)) for (const f of set) (pagesReaching[f] ||= new Set()).add(p);
// layouts: no cuentan (son transversales)
// usado por: importadores directos
res.usedBy = {};
for (const f of filesCode) res.usedBy[f] = importersOf(f).filter((i) => !isGenerated(i));

// candidatos a colocalizar: componentes en carpetas globales (components/**, excepto ui, custom/layout/navigation/common) con importadores directos en 1 sola página (o un solo módulo)
const entryFiles = new Set(['resources/js/app.ts', 'resources/js/ssr.ts', 'resources/js/bootstrap.ts']);
res.globalSingleUse = [];
res.localMultiUse = [];
for (const f of filesCode) {
  if (isUi(f)) continue;
  const imps = importersOf(f).filter((i) => !/\/index\.(ts|js)$/.test(i));
  const isGlobal = f.startsWith('resources/js/components/') || f.startsWith('resources/js/modules/');
  const inPages = f.startsWith('resources/js/pages/');
  const pageImps = new Set();
  for (const i of imps) {
    if (i.startsWith('resources/js/pages/')) pageImps.add(i);
    else for (const p of pagesReaching[i] || []) pageImps.add(p);
  }
  if (isGlobal && f.endsWith('.svelte')) {
    // páginas que alcanzan este archivo (transitivo)
    const reachingPages = [...(pagesReaching[f] || [])];
    const roleDirs = new Set(reachingPages.map((p) => p.split('/')[3]));
    res.globalSingleUse.push({ f, imps, reachingPages, roleDirs: [...roleDirs] });
  }
  if (inPages && !pagesOf.has(f) === false) { /* es página */ }
}
// componentes dentro de pages/ (no son páginas reales): subcarpetas components|cards o archivos importados por otras páginas
res.pagesDirComponents = tracked.filter((f) => f.startsWith('resources/js/pages/') && /\/(components|cards)\//.test(f));
res.pagesImportedByOthers = [];
for (const p of pagesOf) {
  const imps = importersOf(p).filter((i) => i.startsWith('resources/js/pages/'));
  if (imps.length) res.pagesImportedByOthers.push([p, imps]);
}

// 8. huérfanos
const isEntryOrPage = (f) => entryFiles.has(f) || pagesOf.has(f);
res.orphans = [];
for (const f of filesCode) {
  if (isEntryOrPage(f) || /\.d\.ts$/.test(f) || isUi(f)) continue;
  const importers = (real[f] || new Set());
  const anyDirect = (direct[f] || new Set());
  if (importers.size === 0) res.orphans.push({ f, reexportedBy: [...anyDirect], lines: info[f].lines });
}
// carpetas ui sin ningún importador externo (los sub-componentes de shadcn se importan por el index.ts de su carpeta)
const uiDirs = {};
for (const f of tracked.filter(isUi)) { const d = f.split('/').slice(0, 5).join('/'); (uiDirs[d] ||= []).push(f); }
res.uiFolders = Object.keys(uiDirs).length;
res.uiUnusedFolders = [];
for (const [d, files] of Object.entries(uiDirs)) {
  const used = files.some((f) => [...(real[f] || [])].some((i) => !i.startsWith(d + '/')));
  if (!used) res.uiUnusedFolders.push(d);
}

// 9. rutas relativas profundas vs alias
const relDeep = [];
let totalAlias = 0, totalRel = 0, totalRelDeep = 0;
for (const f of filesCode) {
  for (const imp of info[f].imports) {
    if (imp.spec.startsWith('@/')) { totalAlias++; }
    else if (imp.spec.startsWith('.')) {
      totalRel++;
      const ups = (imp.spec.match(/\.\.\//g) || []).length;
      if (ups >= 2) { totalRelDeep++; relDeep.push([f, imp.line, imp.spec]); }
    }
  }
}
res.imports = { totalAlias, totalRel, totalRelDeep };
res.relDeep = relDeep;
// alias que, desde un archivo, apuntan a la misma carpeta (podría ser ./)
let aliasSameDir = 0; const aliasSameDirList = [];
for (const f of filesCode) for (const imp of info[f].imports) {
  if (imp.spec.startsWith('@/') && imp.res.file && path.posix.dirname(imp.res.file) === path.posix.dirname(f)) { aliasSameDir++; aliasSameDirList.push([f, imp.line, imp.spec]); }
}
res.aliasSameDir = { n: aliasSameDir, ex: aliasSameDirList.slice(0, 15) };
// imports sin resolver
res.unresolved = [];
for (const f of filesCode) for (const imp of info[f].imports) if (imp.res.unresolved) res.unresolved.push([f, imp.line, imp.spec]);

// 10. dependencias circulares (Tarjan sobre edgesReal sin re-exports... incluimos barrels)
const nodes = filesCode;
const adj = {};
for (const f of nodes) adj[f] = [...(edgesReal[f] || [])].filter((t) => info[t] && !info[t].generated);
// agregamos aristas de re-export para detectar ciclos index<->componente
for (const f of nodes) if (isBarrel(f)) for (const imp of info[f].imports) if (imp.res.file && imp.kind === 'export') adj[f].push(imp.res.file);
let idx = 0; const stack = []; const onStack = new Set(); const index = {}; const low = {}; const sccs = [];
function strong(v) {
  index[v] = low[v] = idx++; stack.push(v); onStack.add(v);
  for (const w of adj[v] || []) {
    if (!(w in index)) { strong(w); low[v] = Math.min(low[v], low[w]); }
    else if (onStack.has(w)) low[v] = Math.min(low[v], index[w]);
  }
  if (low[v] === index[v]) { const comp = []; let w; do { w = stack.pop(); onStack.delete(w); comp.push(w); } while (w !== v); if (comp.length > 1) sccs.push(comp); }
}
for (const v of nodes) if (!(v in index)) strong(v);
res.cycles = sccs;
// auto-imports
res.selfImports = [];

// 11. mezcla de responsabilidades
const patterns = {
  fetch: /\bfetch\s*\(/g,
  axios: /\baxios\b/g,
  routerCalls: /\brouter\.(get|post|put|patch|delete|visit|reload)\s*\(/g,
  useForm: /\buseForm\b/g,
  FormComp: /<Form\b/g,
  csrfMeta: /csrf-token/g,
  localStorage: /\b(localStorage|sessionStorage)\b/g,
  xlsx: /from\s+['"]xlsx['"]/g,
  rawUrl: /['"`]\/(admin|docente|student|estudiante|ayudante|jefe-carrera|api)\/[^'"`\s]*/g,
};
res.mix = {};
for (const f of filesCode) {
  if (isUi(f)) continue;
  const text = read(f);
  const row = {};
  for (const [k, re] of Object.entries(patterns)) { re.lastIndex = 0; const n = (text.match(re) || []).length; if (n) row[k] = n; }
  if (Object.keys(row).length) res.mix[f] = row;
}
// por capa
const mixByLayer = {};
for (const [f, row] of Object.entries(res.mix)) {
  const l = layer(f);
  mixByLayer[l] ||= {};
  for (const [k, n] of Object.entries(row)) { mixByLayer[l][k] ||= { files: 0, hits: 0 }; mixByLayer[l][k].files++; mixByLayer[l][k].hits += n; }
}
res.mixByLayer = mixByLayer;

// 12. imports de wayfinder (routes/actions) vs URLs crudas
let wayfinderUsers = new Set();
for (const f of filesCode) for (const imp of info[f].imports) if (/^@\/(routes|actions|wayfinder)/.test(imp.spec)) wayfinderUsers.add(f);
res.wayfinderUsers = [...wayfinderUsers].sort();

// 13. tipos: nombres exportados duplicados
const exported = {}; // name -> files
const exRe = /\bexport\s+(?:declare\s+)?(?:interface|type|enum|class)\s+(\w+)/g;
for (const f of filesCode) {
  if (isUi(f)) continue;
  const text = read(f);
  let m; exRe.lastIndex = 0;
  while ((m = exRe.exec(text))) (exported[m[1]] ||= new Set()).add(f);
}
res.dupTypes = Object.entries(exported).filter(([, s]) => s.size > 1).map(([n, s]) => [n, [...s]]).sort((a, b) => b[1].length - a[1].length);
// interfaces locales (no exportadas) con nombres de dominio comunes declarados en componentes
const localTypes = {};
const lRe = /^\s*(?:interface|type)\s+(\w+)\s*(?:=|\{|<)/gm;
for (const f of filesCode) {
  if (isUi(f)) continue;
  if (!(f.endsWith('.svelte'))) continue;
  const text = read(f);
  let m; lRe.lastIndex = 0;
  while ((m = lRe.exec(text))) (localTypes[m[1]] ||= new Set()).add(f);
}
res.localTypesDup = Object.entries(localTypes).filter(([n, s]) => s.size >= 4 && !/^(Props|Params)$/.test(n)).map(([n, s]) => [n, s.size]).sort((a, b) => b[1] - a[1]).slice(0, 40);
res.localTypePropsCount = (localTypes['Props'] || new Set()).size;
res.svelteWithLocalDomainTypes = 0;

// 14. estado global disperso
const stateRe = { storeImport: /from\s+['"]svelte\/store['"]/, moduleState: /^\s*(export\s+)?(let|const)\s+\w+\s*=\s*\$state/m, classState: /\bclass\s+\w+[\s\S]{0,200}\$state/ };
res.state = { svelteStore: [], svelteTsState: [] };
for (const f of filesCode) {
  if (isUi(f)) continue;
  const text = read(f);
  if (stateRe.storeImport.test(text)) res.state.svelteStore.push(f);
  if (f.endsWith('.svelte.ts') || f.endsWith('.svelte.js')) res.state.svelteTsState.push(f);
}

// 15. páginas: cuántas líneas
res.pages = [...pagesOf].map((p) => [p, info[p]?.lines ?? 0, reach(p).size]).sort((a, b) => b[1] - a[1]);

// 16. imports cruzados entre capas (reglas del plan de módulos)
res.crossModule = [];
for (const f of filesCode) {
  const l = layer(f);
  if (!l.startsWith('modules/')) continue;
  for (const imp of info[f].imports) {
    const t = imp.res.file;
    if (!t) continue;
    const lt = layer(t);
    if (lt.startsWith('modules/') && lt !== l) res.crossModule.push([f, imp.line, imp.spec, lt]);
  }
}
res.upward = []; // components/* importando pages/*
for (const f of filesCode) {
  const l = layer(f);
  if (l === 'pages') continue;
  for (const imp of info[f].imports) {
    const t = imp.res.file;
    if (t && t.startsWith('resources/js/pages/')) res.upward.push([f, imp.line, imp.spec]);
  }
}
res.pagesToPages = [];
for (const f of filesCode) {
  if (!f.startsWith('resources/js/pages/')) continue;
  for (const imp of info[f].imports) {
    const t = imp.res.file;
    if (t && t.startsWith('resources/js/pages/')) res.pagesToPages.push([f, imp.line, imp.spec]);
  }
}
// capas "global" que importan de pages/modules
res.globalToPagesOrModules = [];
for (const f of filesCode) {
  const l = layer(f);
  if (!(l.startsWith('components') || l === 'lib' || l === 'utils' || l === 'hooks' || l === 'types' || l === 'services' || l === 'layouts' || l === 'constants')) continue;
  for (const imp of info[f].imports) {
    const t = imp.res.file;
    if (!t) continue;
    if (t.startsWith('resources/js/pages/') || t.startsWith('resources/js/modules/')) res.globalToPagesOrModules.push([f, imp.line, imp.spec]);
  }
}

// 17. quién importa desde qué capa hacia utilidades "canónicas"
const canon = ['utils/formatters', 'lib/utils', 'lib/validators', 'hooks/useInitials', 'utils/permisos', 'lib/composables/usePermissions', 'services/permissionValidator'];
res.canonUse = {};
for (const c of canon) {
  const file = ['.ts'].map((e) => `resources/js/${c}${e}`).find((x) => diskSet.has(x));
  res.canonUse[c] = file ? [...(real[file] || [])].length : null;
}

// 18. barrels
res.barrels = tracked.filter(isBarrel).map((b) => [b, info[b].lines, (real[b] ? [...real[b]].length : 0)]);

// 18b. alcanzabilidad desde páginas + puntos de entrada (código muerto estático)
const roots = [...pagesOf, ...entryFiles];
const reached = new Set(roots);
{
  const st = [...roots];
  while (st.length) {
    const x = st.pop();
    for (const t of edgesReal[x] || []) if (!reached.has(t)) { reached.add(t); st.push(t); }
    // una página importada vía barrel arrastra el index.ts pero NO a sus hermanos (ya resuelto por nombre)
  }
}
// archivos .d.ts globales y tipos se incluyen por tsconfig, no por imports
res.unreachable = filesCode.filter((f) => !reached.has(f) && !/\.d\.ts$/.test(f) && !isUi(f) && !/\/index\.(ts|js)$/.test(f));
res.unreachableBarrels = filesCode.filter((f) => !reached.has(f) && /\/index\.(ts|js)$/.test(f) && !isUi(f));
res.unreachableUi = filesCode.filter((f) => !reached.has(f) && isUi(f)).length;
res.totalUi = filesCode.filter((f) => isUi(f)).length;

// 18c. flujos: archivos y carpetas alcanzadas desde páginas concretas
const flowDefs = {
  'F1 Syllabus: docente edita/envía': ['resources/js/pages/docente/SyllabusWizard.svelte', 'resources/js/pages/docente/Programa.svelte'],
  'F1b Syllabus: admin lista/aprueba': ['resources/js/pages/admin/Programas_New.svelte', 'resources/js/pages/admin/Syllabus.svelte'],
  'F2 Autenticación: login': ['resources/js/pages/auth/Login.svelte'],
  'F2b Autenticación: 2FA': ['resources/js/pages/settings/TwoFactor.svelte'],
  'F3 Listado con filtros: usuarios (admin)': ['resources/js/pages/admin/Usuarios.svelte'],
  'F4 Actividades del docente': ['resources/js/pages/docente/Actividades.svelte', 'resources/js/pages/docente/Activities/Index.svelte'],
  'F5 Entrega del alumno': ['resources/js/pages/student/Activities/Index.svelte'],
  'F6 Cursos (admin)': ['resources/js/pages/admin/Cursos.svelte'],
};
const zone = (f) => {
  const r = f.replace('resources/js/', '');
  const p = r.split('/');
  if (p[0] === 'pages') return 'pages/' + p[1];
  if (p[0] === 'modules') return 'modules/' + p[1] + '/' + p[2];
  if (p[0] === 'components') return p[1] === 'custom' ? 'components/custom/' + p[2] : 'components/' + p[1];
  return p[0];
};
res.flows = {};
const apiFiles = new Set(Object.entries(res.mix || {}).filter(([, v]) => v.fetch || v.axios || v.routerCalls || v.useForm || v.FormComp).map(([f]) => f));
for (const [name, starts] of Object.entries(flowDefs)) {
  const seen = new Set(starts);
  const st = [...starts];
  while (st.length) { const x = st.pop(); for (const t of edgesReal[x] || []) if (!seen.has(t)) { seen.add(t); st.push(t); } }
  const files = [...seen].filter((f) => !isUi(f) && !isGenerated(f) && !/\.d\.ts$/.test(f) && !/\/index\.(ts|js)$/.test(f));
  const dirsSet = new Set(files.map((f) => path.posix.dirname(f)));
  const zones = {};
  for (const f of files) zones[zone(f)] = (zones[zone(f)] || 0) + 1;
  // cadena BFS más corta a archivos que hablan con el backend
  const prev = {}; const q = [...starts]; const vis = new Set(starts);
  while (q.length) { const x = q.shift(); for (const t of edgesReal[x] || []) if (!vis.has(t) && !isUi(t)) { vis.add(t); prev[t] = x; q.push(t); } }
  const apiHits = files.filter((f) => apiFiles.has(f));
  const wf = files.filter((f) => info[f].imports.some((i) => /^@\/(actions|routes|wayfinder)/.test(i.spec)));
  const shell = (f) => /^resources\/js\/(layouts|hooks|services)\//.test(f) || /^resources\/js\/components\/custom\/(layout|navigation)\//.test(f) || f.endsWith('components/custom/IssueReport.svelte') || f.endsWith('components/custom/common/UserMenuContent.svelte') || f.endsWith('components/custom/common/UserInfo.svelte') || f.endsWith('components/admin/Toast.svelte');
  const core = files.filter((f) => !shell(f));
  const coreDirs = new Set(core.map((f) => path.posix.dirname(f)));
  const coreTop = new Set(core.map((f) => zone(f)));
  // Cadena de imports más corta página -> cada archivo del flujo que habla con el backend (fuera del cascarón)
  const chains = [];
  for (const target of apiHits.filter((f) => !shell(f))) {
    const chain = [target];
    while (prev[chain[0]]) chain.unshift(prev[chain[0]]);
    if (!starts.includes(chain[0])) continue;
    chains.push({ hops: chain.length - 1, dirs: new Set(chain.map((f) => path.posix.dirname(f))).size, chain });
  }
  chains.sort((a, b) => a.hops - b.hops || a.dirs - b.dirs);
  res.flows[name] = { starts, files: files.length, dirs: dirsSet.size, zones, apiFiles: apiHits, wayfinderFiles: wf, loc: files.reduce((a, f) => a + (info[f].lines || 0), 0),
    coreFiles: core.length, coreDirs: coreDirs.size, coreZones: coreTop.size, coreList: core, coreDirList: [...coreDirs].sort(), chains };
}

fs.writeFileSync(out, JSON.stringify(res, null, 1));
console.log(`JSON escrito en ${out}`);
console.log(`archivos versionados: ${tracked.length} (por tipo: ${JSON.stringify(res.byType)})`);
console.log(`> 300 líneas (sin ui): ${res.over300.length} | carpetas con > 15 archivos sueltos (sin ui): ${res.dirsOver15NoUi.length}`);
console.log(`huérfanos (sin importadores): ${res.orphans.length} | inalcanzables desde páginas: ${res.unreachable.length} (+${res.unreachableBarrels.length} barrels)`);
console.log(`imports: alias @/ ${res.imports.totalAlias}, relativos ${res.imports.totalRel} (≥2 niveles: ${res.imports.totalRelDeep}) | ciclos fuera de ui: ${res.cycles.filter((c) => !c[0].includes('/components/ui/')).length}`);
console.log(`archivos con URL cruda: ${Object.values(res.mix).filter((v) => v.rawUrl).length} | con fetch: ${Object.values(res.mix).filter((v) => v.fetch).length} | con axios: ${Object.values(res.mix).filter((v) => v.axios).length} | que importan Wayfinder: ${res.wayfinderUsers.length}`);
