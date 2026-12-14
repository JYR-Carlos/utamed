<?php

declare(strict_types=1);

namespace App\Models\External;

use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/**
 * Base para tablas escribibles de Intranet/Oracle vinculadas a Actas.
 *
 * A diferencia de {@see IntranetBaseModel} (pensado para vistas solo-lectura),
 * permite INSERT/UPDATE vía Eloquent, resuelve conexión y tabla dinámicamente
 * desde `config('services.intranet_actas.*')` (habilitando entornos `_DESA`),
 * y tolera atributos en mayúsculas o minúsculas (PDO::CASE_LOWER de oci8).
 */
abstract class IntranetWritableModel extends Model
{
    public const DEFAULT_CONNECTION = 'oracle';

    public $timestamps = false;

    public $incrementing = false;

    protected $guarded = [];

    protected $dateFormat = 'Y-m-d H:i:s';

    public function getConnectionName(): string
    {
        return (string) config('services.intranet_actas.connection', self::DEFAULT_CONNECTION);
    }

    public function setRawAttributes(array $attributes, $sync = false): static
    {
        return parent::setRawAttributes(array_change_key_case($attributes, CASE_UPPER), $sync);
    }

    public function getAttribute($key)
    {
        if (array_key_exists($key, $this->attributes)) {
            return parent::getAttribute($key);
        }

        $upperKey = strtoupper($key);
        if (array_key_exists($upperKey, $this->attributes)) {
            return parent::getAttribute($upperKey);
        }

        return parent::getAttribute($key);
    }

    protected static function tablaDesdeConfig(string $configKey, string $default): string
    {
        $valor = trim((string) config($configKey, $default));

        if ($valor === '' || preg_match('/^[A-Z0-9_.]+$/i', $valor) !== 1) {
            throw new InvalidArgumentException("Identificador de tabla Oracle inválido en '{$configKey}': {$valor}");
        }

        return $valor;
    }
}
