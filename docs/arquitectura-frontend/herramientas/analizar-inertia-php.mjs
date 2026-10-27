// Lista las referencias PHP -> páginas Inertia (Inertia::render, inertia(), Route::inertia, ->component()).
// SOLO LECTURA. Ejecutar desde la raíz del repo:
//   node docs/arquitectura-frontend/herramientas/analizar-inertia-php.mjs [--out ruta.json]
// Limitación: sólo ve nombres escritos como literal; las vistas devueltas por métodos (p. ej. vistaMensajeria())
// salen en "dynamic" o no salen, y hay que contrastarlas a mano.
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
const argOut = process.argv.indexOf('--out');
const out = argOut > 0 ? process.argv[argOut + 1] : path.join(os.tmpdir(), 'inertia-php-refs.json');
const dirs = ['app', 'routes', 'bootstrap', 'config', 'database', 'tests'];
const files = [];
function walk(d) {
  for (const e of fs.readdirSync(d, { withFileTypes: true })) {
    const p = path.posix.join(d, e.name);
    if (e.isDirectory()) { if (e.name === 'vendor' || e.name === 'node_modules') continue; walk(p); }
    else if (e.name.endsWith('.php')) files.push(p);
  }
}
dirs.forEach((d) => fs.existsSync(d) && walk(d));

const res = { literal: [], dynamic: [], component: [], routeInertia: [] };
const reRender = /(Inertia::render|inertia)\(\s*(['"])([^'"]+)\2/g;
const reRenderDyn = /(Inertia::render|inertia)\(\s*(?!['"])([^,)\n]+)/g;
const reRouteInertia = /Route::inertia\(\s*(['"])([^'"]*)\1\s*,\s*(['"])([^'"]+)\3/g;
const reComponent = /->component\(\s*(['"])([^'"]+)\1/g;
const reRenderView = /rootView|Inertia::share/g;
for (const f of files) {
  const t = fs.readFileSync(f, 'utf8');
  const lineOf = (i) => t.slice(0, i).split('\n').length;
  let m;
  while ((m = reRender.exec(t))) res.literal.push({ file: f, line: lineOf(m.index), call: m[1], name: m[3] });
  while ((m = reRenderDyn.exec(t))) res.dynamic.push({ file: f, line: lineOf(m.index), call: m[1], expr: m[2].trim() });
  while ((m = reRouteInertia.exec(t))) res.routeInertia.push({ file: f, line: lineOf(m.index), uri: m[2], name: m[4] });
  while ((m = reComponent.exec(t))) res.component.push({ file: f, line: lineOf(m.index), name: m[2] });
}
fs.writeFileSync(out, JSON.stringify(res, null, 1));
console.log('php files', files.length, 'literal', res.literal.length, 'dynamic', res.dynamic.length, 'routeInertia', res.routeInertia.length, 'tests ->component', res.component.length);
