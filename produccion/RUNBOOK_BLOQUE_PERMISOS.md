# Runbook: llevar el bloque de permisos a producción

Pasos para ensayar sobre una copia de producción y después desplegar el bloque
de permisos RelBAC: migraciones 24, 25 y 28, Fase 1, Fase 2 y las tarjetas PERM-08
a PERM-12.

## 0. Qué se despliega y por qué hay que ensayarlo

El 2026-11-26, el commit `5a589bea` («revert: saca de produccion los cambios de
permisos hasta revisarlos») dejó fuera de `produccion` todo el bloque de
permisos. `main` sigue teniéndolo. Un merge nuevo de `main` **no** lo trae de
vuelta: primero hay que revertir ese revert.

Tres migraciones cambian datos y no se deshacen del todo con `migrate:rollback`:

| Migración | Qué hace | ¿Se revierte con `down()`? |
| :--- | :--- | :--- |
| `24_reparar_contextos_roles_docente_componente` | Rehace en el contexto del componente los roles de componente mal asignados en contexto global o de curso. | No. |
| `25_unificar_dt_y_backfill_roles_componente` | Sincroniza el catálogo de permisos y roles con `scripts/*_config.php`, fusiona «Docente Titular Restringido» en «Docente Titular» y borra el rol antiguo. Además crea los roles de componente que faltan, a partir de `curso.docente_componente`. | No. |
| `28_deprecar_permisos_cursos_unidades` | Borra del catálogo y de los roles la familia `cursos/unidades:*`. | En parte: repone el catálogo y los permisos de los roles, pero no los permisos especiales (los deja en el log antes de borrarlos). |

La 26 y la 27 son de la rama de actas (`26_add_examen_to_actividad` y
`27_add_actas_auditoria_y_preactas`), que llega antes a `main`. Si ya están en
`main`, `migrate` las aplica en el mismo despliegue: ensáyalas también en la
copia.

La única vuelta atrás completa es el snapshot de la base de datos que
`despliegue.sh` toma antes de `migrate` (sección 4).

**Código y migraciones van juntos.** El enum `App\Support\Permissions` se lee
desde la base de datos con `Permissions::from()`. Si el código nuevo corre con
filas que ya no conoce, las pantallas de roles, de equipos y la delegación
responden 500.

## 1. Antes de empezar

- [ ] `main` contiene, en este orden, la rama de la Fase 1
      (`fix/permisos-fase-1-seguridad-y-flujos`) y la de la Fase 2
      (`feat/permisos-fase-2-sin-ficha-docente`), integradas con fast-forward.
- [ ] Las tarjetas PERM-08 a PERM-12 están aprobadas en Trello.
- [ ] Docker está levantado y el contenedor `test_pgdb` (PostgreSQL 17)
      responde. Producción usa PostgreSQL 17, así que su dump se restaura sin
      conversión.

## 2. Ensayo sobre una copia de producción

Todo este paso ocurre en local y sobre una base de datos **aparte**
(`utamed_prod_copia`). No toques la base de datos de desarrollo
(`utamed_1ra_fase`) ni la de integración.

### 2.1 Obtener el dump

En el servidor, `despliegue.sh` deja un dump en formato custom en
`/home/utamed/backups/pre_deploy_*.dump` cada vez que despliega. Si el último
es viejo, genera uno nuevo (es sólo lectura):

```bash
pg_dump -h 127.0.0.1 -p 5432 -U utamed -d utamed_1ra_fase -Fc -f /home/utamed/backups/copia_ensayo.dump
```

Bájalo a tu máquina con `scp`. **El dump trae datos personales reales**
(Ley 21.719): guárdalo fuera del repo y bórralo al terminar el ensayo.

### 2.2 Restaurarlo en una base de datos aparte

En Git Bash, antepone `MSYS_NO_PATHCONV=1` a los `docker exec`:

```bash
docker exec test_pgdb createdb -U utamed utamed_prod_copia
docker exec -i test_pgdb pg_restore -U utamed -d utamed_prod_copia --no-owner --no-privileges < copia_ensayo.dump
```

### 2.3 Apuntar la aplicación a la copia

Laravel no pisa las variables que ya existen en el entorno, así que basta con
anteponerlas a cada comando. Antes de cualquier `migrate`, confirma a qué base
de datos apuntas:

```bash
export DB_PORT=15432 DB_DATABASE=utamed_prod_copia
php artisan db:show        # debe decir utamed_prod_copia
```

Usa el `php` que trae `pdo_pgsql` (en Windows, el de Herd:
`~/.config/herd/bin/php.bat`).

### 2.4 Auditoría ANTES

En la rama que hoy está en producción (`git switch produccion`):

```bash
php scripts/auditar_permisos_prod.php > auditoria_antes.txt
```

Debería coincidir con la auditoría de producción del 2026-12-01: migraciones
24, 25 y 28 sin aplicar y 16 filas de `docente_componente` sin rol. Las
secciones 1b y 1c identifican a quien tiene roles o permisos especiales en el
contexto global.

### 2.5 Armar la rama candidata y migrar la copia

```bash
git switch -c ensayo/bloque-permisos origin/produccion
git revert --no-edit 5a589bea          # vuelve a traer el bloque
git merge --no-ff origin/main -m "merge: integrar main en produccion"
composer install && php artisan optimize:clear
php artisan db:show                    # otra vez: utamed_prod_copia
php artisan migrate --pretend          # revisa el SQL de cada migración pendiente
php artisan migrate
```

Si el revert choca con cambios posteriores, resuélvelo en esta rama de
ensayo. Esa misma resolución es la que se llevará a `produccion`.

### 2.6 Auditoría DESPUÉS y comprobaciones

```bash
php scripts/auditar_permisos_prod.php > auditoria_despues.txt
```

Después, abre `php artisan tinker` en modo interactivo y pega este bloque. En
Windows no lo pases con `--execute`: `php.bat` pasa por `cmd.exe`, que toma
el `>` de `->` y `=>` como una redirección y corta el código.

```php
use App\Models\Curso\Curso;
use App\Models\Curso\DocenteComponente;
use App\Services\Docente\SeccionesCurso;
use App\Support\Permissions;

// a) Slugs en la BD que el código no conoce (darían 500). Debe salir [].
dump(DB::table('usuario.permiso')->pluck('slug')->reject(fn ($s) => Permissions::tryFrom($s))->values()->all());

$s = app(SeccionesCurso::class);

// b) Titulares que no verían «Gestión» en su propio curso.
foreach (Curso::whereNotNull('id_docente_titular')->with('docenteTitular.usuario')->get() as $c) {
    if (!$s->permite($c->docenteTitular->usuario, $c, SeccionesCurso::GESTION)) {
        echo 'curso ', $c->id_curso, ' (', $c->cod_curso, '): su titular no ve Gestion', PHP_EOL;
    }
}

// c) Docentes de componente que no verían «Actividades».
foreach (DocenteComponente::with('docente.usuario', 'componente.curso')->get() as $dc) {
    if (!$s->permite($dc->docente->usuario, $dc->componente->curso, SeccionesCurso::ACTIVIDADES)) {
        echo 'componente ', $dc->id_componente, ': el docente ', $dc->id_docente, ' no ve Actividades', PHP_EOL;
    }
}
```

### 2.7 Criterios para seguir

| Comprobación | Esperado | Si no se cumple |
| :--- | :--- | :--- |
| Migraciones 24, 25 y 28 (y las de actas, si vienen) | Aplicadas, sin error | No desplegar. Revisar el error sobre la copia. |
| Slugs desconocidos, tinker (a) | `[]` | No desplegar: quedó algún permiso fuera del enum. |
| «Docente Titular Restringido» | 0 asignaciones; el rol ya no existe | Revisar la migración 25. |
| `docente_componente` sin rol, auditoría 4a | 0 filas | Revisar el *backfill* de la 25. |
| Docentes de componente sin Actividades, tinker (c) | Sin líneas | Revisar el rol de componente de cada caso. |
| Titulares sin rol de curso (auditoría 3) y sin Gestión (tinker b) | Sin líneas, salvo cursos de prueba | Darle el rol «Docente Titular» en el contexto del curso, o aceptarlo si es de prueba. |
| «Docente Titular» en contexto `global`, auditoría 1b | 0 asignaciones | **Bloqueante.** Con el bloque, esa persona abre, califica y gestiona cualquier curso por URL. Quitar la asignación o moverla a los cursos que correspondan, y anotar la decisión. |
| Permisos especiales (UPE), auditoría 5 | Los mismos de antes, salvo `cursos/unidades:*` | Si la 28 borró alguno, está en `storage/logs/laravel.log`: decidir si se repone de otra forma. |
| Diferencias config ↔ BD, auditoría 8 | Sin diferencias | Revisar `scripts/*_config.php` contra lo que dejó la 25. |

Al terminar, borra la copia (`docker exec test_pgdb dropdb -U utamed
utamed_prod_copia`), el dump y los `auditoria_*.txt`. Los dos últimos traen
nombres de usuario.

## 3. Despliegue

1. Lleva a `produccion` la rama de ensayo **ya validada**: el revert del
   revert más el merge de `main`. Empujar no despliega nada.
2. Elige una ventana sin clases. `despliegue.sh` copia el código antes de
   correr `migrate`, así que durante unos segundos el código nuevo corre sobre
   datos viejos. Para que nadie vea un 500 en ese lapso, pon el sitio en
   mantenimiento antes y quítalo al final. El archivo de mantenimiento vive en
   `storage`, que es compartido, así que sobrevive al `rsync`:
   ```bash
   php artisan down        # en el servidor, en /var/www/prod_utamed
   bash produccion/despliegue.sh
   php artisan up
   ```
3. `despliegue.sh` toma el snapshot, corre `migrate --force`, `optimize:clear`
   y `optimize`. Anota el nombre del snapshot que imprime.
4. Vuelve a correr la auditoría en producción (es de solo lectura) y compárala
   con `auditoria_despues.txt` del ensayo.
5. Entra con un titular, con un docente de componente y con un alumno, y
   recorre la ficha del curso.

## 4. Vuelta atrás

`produccion/rollback.sh`, opción 1: devuelve el código al commit anterior y
restaura el último snapshot. **No uses `migrate:rollback`**: las migraciones
24 y 25 no tienen `down()` que deshaga los datos, y la 28 no repone permisos
especiales.

## 5. Qué cambia para las personas

- Un ayudante del equipo de un curso, aunque no tenga ficha docente, entra al
  portal docente y califica en ese curso (decisión de la Fase 2).
- El titular ve a sus ayudantes en la matriz de delegación y les delega igual
  que a un docente colegiado, uno por uno o en lote (PERM-13).
- Cada pestaña del curso docente pide su propio permiso (PERM-10). Quien tenía
  un permiso suelto ve sólo la sección que le corresponde.
- El alumno conserva la lectura de sus cursos terminados (APROBADO o
  REPROBADO) y sólo escribe mientras está INSCRITO (PERM-11). Hoy nada escribe
  esos estados: rige cuando lleguen las actas.
- Las unidades del curso se siguen editando desde la Sección VI del syllabus.
  Los permisos `cursos/unidades:*` desaparecen sin quitarle nada a nadie
  (PERM-12).
