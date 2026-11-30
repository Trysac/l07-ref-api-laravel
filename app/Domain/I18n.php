<?php

declare(strict_types=1);

namespace App\Domain;

/**
 * Language negotiation and localised field messages (RN-14).
 */
final class I18n
{
    public const SUPPORTED = ['es', 'en'];

    public const DEFAULT = 'en';

    private const FIELD_MESSAGES = [
        'required' => ['en' => 'This field is required', 'es' => 'Este campo es obligatorio'],
        'unknown' => ['en' => 'Unknown property', 'es' => 'Propiedad desconocida'],
        'type' => ['en' => 'Wrong type', 'es' => 'Tipo incorrecto'],
        'format' => ['en' => 'Invalid format', 'es' => 'Formato no válido'],
        'range' => ['en' => 'Value out of range', 'es' => 'Valor fuera de rango'],
        'length' => ['en' => 'Invalid length', 'es' => 'Longitud no válida'],
        'empty' => ['en' => 'At least one property is required', 'es' => 'Se requiere al menos una propiedad'],
        'pattern' => ['en' => 'Does not match the expected pattern', 'es' => 'No coincide con el patrón esperado'],
        'enum' => ['en' => 'Value not allowed', 'es' => 'Valor no permitido'],
        'unique' => ['en' => 'Items must be unique', 'es' => 'Los elementos deben ser únicos'],
        'invalid' => ['en' => 'Invalid value', 'es' => 'Valor no válido'],
        'start_future' => ['en' => 'start must be in the future', 'es' => 'start debe estar en el futuro'],
        'start_before_end' => ['en' => 'start must be before end', 'es' => 'start debe ser anterior a end'],
        'venue_unknown' => ['en' => 'Unknown venue', 'es' => 'Sede desconocida'],
        'timezone' => ['en' => 'Unknown time zone', 'es' => 'Zona horaria desconocida'],
        'url_private' => ['en' => 'URL resolves to a private or loopback address', 'es' => 'La URL apunta a una dirección privada o local'],
    ];

    /**
     * First supported tag by q-value (ties keep header order); `en` by default.
     */
    public static function negotiate(?string $acceptLanguage): string
    {
        if ($acceptLanguage === null || $acceptLanguage === '') {
            return self::DEFAULT;
        }
        $ranked = [];
        foreach (explode(',', $acceptLanguage) as $index => $part) {
            $pieces = explode(';', trim($part));
            $tag = strtolower(trim($pieces[0]));
            $quality = 1.0;
            foreach (array_slice($pieces, 1) as $param) {
                [$name, $value] = array_pad(explode('=', trim($param), 2), 2, '');
                if (trim($name) === 'q') {
                    $quality = self::quality($value);
                }
            }
            if ($tag !== '' && $quality > 0) {
                $ranked[] = [-$quality, $index, $tag];
            }
        }
        sort($ranked);
        foreach ($ranked as [, , $tag]) {
            $primary = explode('-', $tag)[0];
            if (in_array($primary, self::SUPPORTED, true)) {
                return $primary;
            }
        }

        return self::DEFAULT;
    }

    public static function fieldMessage(string $key, string $lang): string
    {
        $texts = self::FIELD_MESSAGES[$key] ?? self::FIELD_MESSAGES['invalid'];

        return $texts[$lang] ?? $texts[self::DEFAULT];
    }

    private static function quality(string $value): float
    {
        $value = trim($value);
        if (preg_match('/^[+-]?(\d+(\.\d*)?|\.\d+)([eE][+-]?\d+)?$/', $value) !== 1) {
            return 0.0;
        }

        return (float) $value;
    }
}
