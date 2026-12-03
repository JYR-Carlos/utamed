<?php

namespace App\Providers;

use Illuminate\Foundation\Console\ServeCommand;
use Illuminate\Support\ServiceProvider;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rules\Password;
use App\Services\Authorization\GlobalContextService;
use App\Services\Authorization\PermissionCache;
use App\Services\Authorization\PermissionValidator;
use App\Services\ContextResolver;
use App\Services\Docente\AccesoPortalDocente;
use App\Services\Docente\SeccionesCurso;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Singleton: una sola consulta a BD por ciclo de vida del proceso
        $this->app->singleton(GlobalContextService::class);

        // ContextResolver necesita el contexto global para modelos de tipo 'global'
        $this->app->singleton(ContextResolver::class, function ($app) {
            return new ContextResolver(
                $app->make(GlobalContextService::class)
            );
        });

        $this->app->singleton(PermissionCache::class);

        // PermissionValidator depende de los tres
        $this->app->singleton(PermissionValidator::class, function ($app) {
            return new PermissionValidator(
                $app->make(ContextResolver::class),
                $app->make(GlobalContextService::class),
                $app->make(PermissionCache::class)
            );
        });

        // Escritura de actas hacia Oracle/Intranet (default seguro 'unconfigured' hasta activar en .env)
        $this->app->bind(
            \App\Contracts\Intranet\ActaExternaWriter::class,
            fn ($app) => config('services.intranet_actas.writer.driver') === \App\Services\Intranet\OracleActaExternaWriter::DRIVER_ORACLE
                ? $app->make(\App\Services\Intranet\OracleActaExternaWriter::class)
                : $app->make(\App\Services\Intranet\UnconfiguredActaExternaWriter::class),
        );

        // Una instancia por petición HTTP: la puerta del portal, el menú
        // lateral, la policy y el controlador piden los mismos cursos y
        // secciones, y la consulta se hace una vez. Se cuelga de la Request y
        // no de `scoped()` porque Laravel sólo vacía los scoped entre trabajos
        // de cola, no entre peticiones (en los tests, varias peticiones
        // comparten la app).
        foreach ([AccesoPortalDocente::class, SeccionesCurso::class] as $clase) {
            $this->app->bind($clase, function ($app) use ($clase) {
                $nueva = fn () => new $clase($app->make(PermissionValidator::class));

                if (!$app->bound('request')) {
                    return $nueva();
                }

                $atributos = $app['request']->attributes;
                if (!$atributos->has($clase)) {
                    $atributos->set($clase, $nueva());
                }

                return $atributos->get($clase);
            });
        }
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Descargas por X-Sendfile (config/files.php → x_sendfile): Symfony sólo
        // delega el envío al servidor web si se confía en la cabecera
        // X-Sendfile-Type, que en producción fija Apache.
        if (config('files.x_sendfile')) {
            BinaryFileResponse::trustXSendfileTypeHeader();
        }

        // El `search_path` lo aplica el propio conector pgsql a partir de
        // `config/database.php` ('search_path' => …). Hacerlo aquí con
        // `DB::connection()->getPdo()` abría la conexión en **cada** request
        // —incluidos los que no tocan la BD— y anulaba la conexión perezosa;
        // además cualquier comando de consola fallaba si la BD no respondía.

        // Política de contraseñas del sistema. Sin esto, `Password::defaults()`
        // equivale a un simple min(8) y cada formulario inventaba su propio
        // `min:6`. Fuera de local se comprueba además contra filtraciones
        // conocidas (HIBP); el verificador de Laravel no bloquea si la API no
        // responde, así que no rompe en redes sin salida.
        Password::defaults(function () {
            // El frontend muestra estos mismos requisitos mientras se escribe
            // (resources/js/lib/password.ts); si cambian, cambiar ambos.
            // `regex` con \p{Lu}: una mayúscula (cualquier alfabeto) sin exigir además
            // minúscula, que es lo que sumaría `mixedCase()`.
            $rule = Password::min(8)
                ->letters()
                ->numbers()
                ->symbols()
                ->rules(['regex:/\p{Lu}/u']);

            return $this->app->isLocal() ? $rule : $rule->uncompromised();
        });

        // `serve` (sin --no-reload) recorta el entorno del servidor embebido a
        // ServeCommand::$passthroughVariables, y compara con `in_array`, que
        // distingue mayúsculas. Windows expone `SystemRoot` y `Path` con esa
        // capitalización, así que no casan con 'SYSTEMROOT'/'PATH' de la lista
        // y se eliminan del proceso hijo. Sin `SystemRoot`, Winsock no puede
        // inicializarse y el servidor falla con «Failed to listen … (reason: ?)»
        // en todos los puertos. Reañadimos las claves tal como las nombra el SO.
        //
        // `TMP`, `TEMP` y `USERPROFILE` caen por otro motivo: no están en la lista
        // en ninguna capitalización. Son las tres que consulta `GetTempPath()` de
        // Windows, en ese orden, antes de rendirse y devolver `C:\Windows`, que el
        // usuario no puede escribir. El síntoma es que toda subida de archivos
        // muere con UPLOAD_ERR_NO_TMP_DIR (código 6) — y con ella cualquier cosa
        // que use `sys_get_temp_dir()`, como PhpSpreadsheet. Sólo afecta a
        // `artisan serve`: bajo un servidor web de verdad el entorno llega entero.
        if (PHP_OS_FAMILY === 'Windows') {
            foreach (['SystemRoot', 'Path', 'TMP', 'TEMP', 'USERPROFILE'] as $variable) {
                if (! in_array($variable, ServeCommand::$passthroughVariables, true)) {
                    ServeCommand::$passthroughVariables[] = $variable;
                }
            }
        }
    }
}
