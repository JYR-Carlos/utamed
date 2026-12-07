<?php

namespace App\Services\Docente;

use App\Models\Curso\Componente;
use App\Models\Curso\Curso;
use App\Models\Curso\DocenteComponente;
use App\Models\Usuario\Docente;
use App\Models\Usuario\Rol;
use App\Models\Usuario\Usuario;
use App\Models\Usuario\UsuarioPermisoEspecial;
use App\Models\Usuario\UsuarioRolAsignacion;
use App\Services\Authorization\PermissionCache;
use App\Support\CoursePermissionGraph;
use App\Support\Permissions;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Los ayudantes de un curso (PERM-14).
 *
 * Un ayudante es de un docente y trabaja donde trabaja ese docente:
 * - el titular del curso, si ningún otro docente es titular de una de sus
 *   componentes, lo tiene en el curso completo;
 * - si no, cada docente lo tiene en las componentes de las que es titular. El
 *   titular del curso suma las que no tienen titular, pero no puede ponerle un
 *   ayudante a la componente de otro docente.
 * El rol «Ayudante» se asigna en esos contextos: el del curso o los de las
 * componentes. Quien lo registra confirma antes la lista de permisos del rol y
 * puede quitarle algunos; lo quitado queda revocado en esos mismos contextos.
 */
final class AyudantesCurso
{
    public const ROL = 'Ayudante';

    /** Sin ver la componente no hay nada que hacer: no se ofrece quitarlo. */
    public const FIJOS = [Permissions::COMPONENTES_VER];

    /** Cuánto dura la asignación (igual que el resto del equipo del curso). */
    private const DIAS_VIGENCIA = 365;

    public function __construct(private readonly PermisosCursoService $permisos)
    {
    }

    // ── Alcance ──────────────────────────────────────────────────────────────

    /**
     * Dónde trabaja el ayudante de un docente en el curso. Sin contextos, ese
     * docente no puede tener ayudantes en él.
     *
     * @return array{nivel: 'curso'|'componentes', contextos: int[], componentes: list<string>}
     */
    public function alcance(Curso $curso, int $idDocente): array
    {
        $componentes = $this->componentesConTitular($curso);
        $esTitularCurso = (int) $curso->id_docente_titular === $idDocente;
        $hayAjenas = $componentes->contains(fn ($c) => $c['titular'] !== null && $c['titular'] !== $idDocente);

        if ($esTitularCurso && !$hayAjenas && $curso->id_contexto) {
            return [
                'nivel' => 'curso',
                'contextos' => [(int) $curso->id_contexto],
                'componentes' => $componentes->pluck('tipo')->all(),
            ];
        }

        $propias = $componentes->filter(fn ($c) => $c['id_contexto'] !== null
            && ($c['titular'] === null ? $esTitularCurso : $c['titular'] === $idDocente));

        return [
            'nivel' => 'componentes',
            'contextos' => $propias->pluck('id_contexto')->values()->all(),
            'componentes' => $propias->pluck('tipo')->values()->all(),
        ];
    }

    /**
     * Docentes del curso que pueden tener ayudantes en él, con su alcance: el
     * titular del curso y los titulares de componente. Es la lista entre la
     * que elige el administrador.
     *
     * @return Collection<int, array{id_docente: int, nombre: string, alcance: array}>
     */
    public function duenos(Curso $curso): Collection
    {
        $ids = collect([$curso->id_docente_titular])
            ->merge($this->componentesConTitular($curso)->pluck('titular'))
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        return Docente::with('usuario')->whereIn('id_docente', $ids)->get()
            ->map(fn (Docente $d) => [
                'id_docente' => (int) $d->id_docente,
                'nombre' => $d->usuario?->nombre_completo ?? '',
                'alcance' => $this->alcance($curso, (int) $d->id_docente),
            ])
            ->filter(fn ($d) => $d['alcance']['contextos'] !== [])
            ->sortBy('nombre')
            ->values();
    }

    /**
     * El contexto del curso y los de sus componentes: donde puede estar
     * asignado un ayudante.
     *
     * @return int[]
     */
    public function contextosDelCurso(Curso $curso): array
    {
        return collect([$curso->id_contexto])
            ->merge(Componente::where('id_curso', $curso->id_curso)->pluck('id_contexto'))
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    // ── Permisos del rol ─────────────────────────────────────────────────────

    /**
     * Lo que recibe un ayudante, en el orden de la matriz de delegación. Es la
     * lista que confirma quien lo registra.
     *
     * @return list<array{slug: string, grupo: string, fijo: bool}>
     */
    public function permisosDelRol(): array
    {
        $slugs = $this->slugsDelRol();
        $fijos = array_map(fn (Permissions $p) => $p->value, self::FIJOS);

        $lista = [];
        foreach ($fijos as $slug) {
            if (in_array($slug, $slugs, true)) {
                $lista[] = ['slug' => $slug, 'grupo' => 'Componente', 'fijo' => true];
            }
        }
        foreach (CoursePermissionGraph::DELEGABLE_MATRIX as $grupo => $delGrupo) {
            foreach ($delGrupo as $slug) {
                if (in_array($slug, $slugs, true) && !in_array($slug, $fijos, true)) {
                    $lista[] = ['slug' => $slug, 'grupo' => $grupo, 'fijo' => false];
                }
            }
        }

        return $lista;
    }

    /**
     * Dependencias entre los permisos del rol, para que la lista apague en
     * cascada lo que no subsiste sin otro.
     *
     * @return array<string, string[]>
     */
    public function dependencias(): array
    {
        $slugs = $this->slugsDelRol();

        return collect(CoursePermissionGraph::dependencyMap())
            ->only($slugs)
            ->map(fn ($prerequisitos) => array_values(array_intersect($prerequisitos, $slugs)))
            ->all();
    }

    // ── Registro y baja ──────────────────────────────────────────────────────

    /**
     * Registra a `$ayudante` como ayudante de `$idDocenteDueno` en el curso,
     * sin los permisos de `$quitados` (más los que dependen de ellos).
     * Volver a registrar a quien ya lo es rehace su lista.
     *
     * @param  string[]  $quitados
     * @throws ValidationException
     */
    public function registrar(Usuario $actor, Curso $curso, Usuario $ayudante, int $idDocenteDueno, array $quitados): void
    {
        $alcance = $this->alcance($curso, $idDocenteDueno);
        if ($alcance['contextos'] === []) {
            throw ValidationException::withMessages([
                'id_docente_dueno' => 'Ese docente no es titular de ninguna componente de este curso: no puede tener ayudantes en él.',
            ]);
        }

        $this->asegurarQuePuedeSerAyudante($curso, $ayudante);
        $quitados = $this->normalizarQuitados($quitados);
        $slugsDelRol = $this->slugsDelRol();
        $idRol = Rol::where('nombre', self::ROL)->value('id_rol')
            ?? throw new \RuntimeException('No existe el rol Ayudante.');

        DB::transaction(function () use ($actor, $ayudante, $alcance, $quitados, $slugsDelRol, $idRol) {
            foreach ($alcance['contextos'] as $idContexto) {
                $this->asignarRol($actor, $ayudante, $idRol, $idContexto);

                // Lo que dejó un registro anterior se rehace con esta lista.
                $this->permisos->syncPermisosBatchEstado($ayudante->id_usuario, $slugsDelRol, $idContexto, 'neutro', 'AyudantesCurso');
                if ($quitados !== []) {
                    $this->permisos->syncPermisosBatchEstado($ayudante->id_usuario, $quitados, $idContexto, 'revocado', 'AyudantesCurso');
                }
            }
        });

        app(PermissionCache::class)->olvidarUsuario((int) $ayudante->id_usuario);
    }

    /**
     * Quita a un ayudante: del alcance de `$idDocenteDueno`, o de todo el
     * curso si es null (el administrador). Si ya no le queda nada en el curso,
     * se borran también los permisos que le delegaron en él; si sigue siendo
     * ayudante de otro docente, sólo los de los contextos que deja.
     *
     * @throws ValidationException si no era ayudante ahí
     */
    public function quitar(Usuario $actor, Curso $curso, Usuario $ayudante, ?int $idDocenteDueno): void
    {
        $delCurso = $this->contextosDelCurso($curso);
        $contextos = $idDocenteDueno === null ? $delCurso : $this->alcance($curso, $idDocenteDueno)['contextos'];

        DB::transaction(function () use ($actor, $curso, $ayudante, $contextos, $delCurso) {
            $quitadas = $this->asignacionesVigentes($ayudante->id_usuario, $contextos)
                ->update(['esta_activo' => false, 'fue_eliminado' => true, 'fecha_fin_real' => now()]);

            if ($quitadas === 0) {
                throw ValidationException::withMessages([
                    'id_usuario' => 'Esa persona no es ayudante tuya en este curso.',
                ]);
            }

            $sigue = $this->asignacionesVigentes($ayudante->id_usuario, $delCurso)->exists();
            $limpiar = $sigue || $this->esDocenteDelCurso($curso, $ayudante) ? $contextos : $delCurso;

            UsuarioPermisoEspecial::where('id_usuario', $ayudante->id_usuario)
                ->whereIn('id_contexto', $limpiar)
                ->where('esta_activo', true)
                ->where('fue_borrado', false)
                ->update([
                    'esta_activo' => false,
                    'fue_borrado' => true,
                    'fecha_fin_real' => now(),
                    'eliminado_por' => $actor->id_usuario,
                ]);
        });

        app(PermissionCache::class)->olvidarUsuario((int) $ayudante->id_usuario);
    }

    // ── Consultas ────────────────────────────────────────────────────────────

    /**
     * Los ayudantes del curso, con dónde trabaja cada uno y de qué docentes es.
     *
     * @return Collection<int, array{id_usuario: int, nombre: string, rut: string, curso_completo: bool, componentes: list<string>, contextos: int[], duenos: list<string>}>
     */
    public function delCurso(Curso $curso): Collection
    {
        $componentes = $this->componentesConTitular($curso)->keyBy('id_contexto');
        $titularCurso = $curso->id_docente_titular ? (int) $curso->id_docente_titular : null;
        $nombres = Docente::with('usuario')
            ->whereIn('id_docente', $componentes->pluck('titular')->push($titularCurso)->filter()->unique())
            ->get()
            ->mapWithKeys(fn (Docente $d) => [(int) $d->id_docente => $d->usuario?->nombre_completo ?? '']);

        return $this->asignacionesVigentes(null, $this->contextosDelCurso($curso))
            ->with('receptor')
            ->get()
            ->groupBy('id_usuario')
            ->map(function (Collection $asignaciones) use ($curso, $componentes, $titularCurso, $nombres) {
                $usuario = $asignaciones->first()->receptor;
                $contextos = $asignaciones->pluck('id_contexto')->map(fn ($id) => (int) $id)->unique()->values();
                $cursoCompleto = $contextos->contains((int) $curso->id_contexto);
                $deComponente = $contextos->map(fn ($id) => $componentes->get($id))->filter();

                $duenos = $deComponente->map(fn ($c) => $c['titular'] ?? $titularCurso)
                    ->when($cursoCompleto, fn ($ids) => $ids->push($titularCurso))
                    ->filter()
                    ->unique()
                    ->map(fn ($id) => $nombres[$id] ?? '')
                    ->filter()
                    ->values()
                    ->all();

                return [
                    'id_usuario' => (int) $usuario->id_usuario,
                    'nombre' => $usuario->nombre_completo,
                    'rut' => (string) ($usuario->rut ?? ''),
                    'curso_completo' => $cursoCompleto,
                    'componentes' => $deComponente->pluck('tipo')->values()->all(),
                    'contextos' => $contextos->all(),
                    'duenos' => $duenos,
                ];
            })
            ->sortBy('nombre')
            ->values();
    }

    /**
     * Personas que se pueden registrar como ayudante: activas, que no sean
     * alumnas ni docentes del curso, ni ayudantes ya en los contextos dados.
     *
     * @param  int[]  $contextos
     * @return Collection<int, array{id_usuario: int, nombre_completo: string, rut: string}>
     */
    public function candidatos(Curso $curso, string $busqueda, array $contextos, ?int $excluirUsuario = null): Collection
    {
        $busqueda = trim($busqueda);
        if (mb_strlen($busqueda) < 3) {
            return collect();
        }

        $yaAyudantes = $this->asignacionesVigentes(null, $contextos)->select('id_usuario');
        $docentes = Docente::whereIn('id_docente', $this->idsDocentesDelCurso($curso))->select('id_usuario');
        $inscritos = DB::table('curso.inscripcion_curso as ic')
            ->join('usuario.estudiante as e', 'e.id_estudiante', '=', 'ic.id_estudiante')
            ->where('ic.id_curso', $curso->id_curso)
            ->whereNotIn('ic.estado_inscripcion', ['RETIRADO', 'ANULADO'])
            ->select('e.id_usuario');

        return Usuario::where('esta_activo', true)
            ->when($excluirUsuario !== null, fn ($q) => $q->where('id_usuario', '!=', $excluirUsuario))
            ->whereNotIn('id_usuario', $yaAyudantes)
            ->whereNotIn('id_usuario', $docentes)
            ->whereNotIn('id_usuario', $inscritos)
            ->where(fn ($q) => $q
                ->where('nombre1', 'ILIKE', "%{$busqueda}%")
                ->orWhere('nombre2', 'ILIKE', "%{$busqueda}%")
                ->orWhere('apellido1', 'ILIKE', "%{$busqueda}%")
                ->orWhere('apellido2', 'ILIKE', "%{$busqueda}%")
                ->orWhere('rut', 'ILIKE', "%{$busqueda}%")
                ->orWhere('username', 'ILIKE', "%{$busqueda}%"))
            ->orderBy('apellido1')
            ->orderBy('nombre1')
            ->limit(10)
            ->get()
            ->map(fn (Usuario $u) => [
                'id_usuario' => (int) $u->id_usuario,
                'nombre_completo' => $u->nombre_completo ?: (string) $u->username,
                'rut' => (string) ($u->rut ?? ''),
            ]);
    }

    /**
     * Cursos en los que la persona es ayudante, en el curso o en alguna de
     * sus componentes.
     *
     * @return int[]
     */
    public function idsCursosDe(Usuario $user): array
    {
        $contextos = $this->asignacionesVigentes($user->id_usuario, null)->pluck('id_contexto');
        if ($contextos->isEmpty()) {
            return [];
        }

        return Curso::whereIn('id_contexto', $contextos)->pluck('id_curso')
            ->merge(Componente::whereIn('id_contexto', $contextos)->pluck('id_curso'))
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    public function esAyudanteDe(Usuario $user, Curso $curso): bool
    {
        return $this->asignacionesVigentes($user->id_usuario, $this->contextosDelCurso($curso))->exists();
    }

    // ── Piezas ───────────────────────────────────────────────────────────────

    /**
     * Componentes del curso con su contexto, su tipo y su docente titular
     * (null si no tiene).
     *
     * @return Collection<int, array{id_contexto: int|null, tipo: string, titular: int|null}>
     */
    private function componentesConTitular(Curso $curso): Collection
    {
        return Componente::where('id_curso', $curso->id_curso)
            ->with(['tipoComponente', 'docenteComponentes' => fn ($q) => $q->where('es_titular', true)])
            ->orderBy('id_componente')
            ->get()
            ->map(fn (Componente $c) => [
                'id_contexto' => $c->id_contexto ? (int) $c->id_contexto : null,
                'tipo' => $c->tipoComponente->tipo ?? 'Componente',
                'titular' => ($t = $c->docenteComponentes->first()?->id_docente) !== null ? (int) $t : null,
            ]);
    }

    /**
     * Asignaciones vigentes del rol Ayudante, filtradas por persona y por
     * contextos cuando se dan.
     *
     * @param  int[]|null  $contextos
     */
    private function asignacionesVigentes(?int $idUsuario, ?array $contextos)
    {
        return UsuarioRolAsignacion::query()
            ->whereIn('id_rol', Rol::where('nombre', self::ROL)->select('id_rol'))
            ->when($idUsuario !== null, fn ($q) => $q->where('id_usuario', $idUsuario))
            ->when($contextos !== null, fn ($q) => $q->whereIn('id_contexto', $contextos))
            ->where('esta_activo', true)
            ->where('fue_eliminado', false);
    }

    private function asignarRol(Usuario $actor, Usuario $ayudante, int $idRol, int $idContexto): void
    {
        $datos = [
            'asignado_por' => $actor->id_usuario,
            'fecha_inicio_planificada' => now()->subMinute(),
            'fecha_fin_planificada' => now()->addDays(self::DIAS_VIGENCIA),
            'fecha_fin_real' => null,
            'esta_activo' => true,
            'fue_eliminado' => false,
        ];

        $existente = UsuarioRolAsignacion::where('id_usuario', $ayudante->id_usuario)
            ->where('id_rol', $idRol)
            ->where('id_contexto', $idContexto)
            ->first();

        if ($existente) {
            $existente->update($datos);

            return;
        }

        UsuarioRolAsignacion::create($datos + [
            'id_usuario' => $ayudante->id_usuario,
            'id_rol' => $idRol,
            'id_contexto' => $idContexto,
            'creado_por' => $actor->id_usuario,
        ]);
    }

    /**
     * @throws ValidationException
     */
    private function asegurarQuePuedeSerAyudante(Curso $curso, Usuario $ayudante): void
    {
        if (!$ayudante->esta_activo) {
            throw ValidationException::withMessages(['id_usuario' => 'La cuenta de esa persona no está activa.']);
        }
        if ($this->esDocenteDelCurso($curso, $ayudante)) {
            throw ValidationException::withMessages(['id_usuario' => 'Esa persona es docente de este curso.']);
        }
        if (app(AccesoPortalDocente::class)->estaInscrito($ayudante, (int) $curso->id_curso)) {
            throw ValidationException::withMessages(['id_usuario' => 'Esa persona es alumna de este curso: no puede ser su ayudante.']);
        }
    }

    /**
     * Sólo permisos del rol, nunca los fijos, y con los que dependen de ellos.
     *
     * @param  string[]  $quitados
     * @return string[]
     * @throws ValidationException
     */
    private function normalizarQuitados(array $quitados): array
    {
        $slugs = $this->slugsDelRol();
        $fijos = array_map(fn (Permissions $p) => $p->value, self::FIJOS);
        $quitados = array_values(array_unique(array_map('strval', $quitados)));

        $ajenos = array_diff($quitados, $slugs);
        if ($ajenos !== []) {
            throw ValidationException::withMessages(['quitados' => 'Permisos que el rol no da: ' . implode(', ', $ajenos) . '.']);
        }
        if (array_intersect($quitados, $fijos) !== []) {
            throw ValidationException::withMessages(['quitados' => 'Ver la componente no se puede quitar.']);
        }

        return array_values(array_intersect(CoursePermissionGraph::resolveCascadeToRevoke($quitados), $slugs));
    }

    /** @return string[] */
    private function slugsDelRol(): array
    {
        return DB::table('usuario.asignacion_rol_permiso as arp')
            ->join('usuario.rol as r', 'r.id_rol', '=', 'arp.id_rol')
            ->join('usuario.permiso as p', 'p.id_permiso', '=', 'arp.id_permiso')
            ->where('r.nombre', self::ROL)
            ->pluck('p.slug')
            ->map(fn ($s) => (string) $s)
            ->unique()
            ->values()
            ->all();
    }

    /** @return int[] */
    private function idsDocentesDelCurso(Curso $curso): array
    {
        return DocenteComponente::whereIn('id_componente', Componente::where('id_curso', $curso->id_curso)->select('id_componente'))
            ->pluck('id_docente')
            ->push($curso->id_docente_titular)
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    private function esDocenteDelCurso(Curso $curso, Usuario $user): bool
    {
        $idDocente = Docente::where('id_usuario', $user->id_usuario)->value('id_docente');

        return $idDocente !== null && in_array((int) $idDocente, $this->idsDocentesDelCurso($curso), true);
    }
}
