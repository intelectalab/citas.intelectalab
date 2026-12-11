<?php

namespace Tests;

use Symfony\Component\Yaml\Yaml;

final class Contrato
{
    private static array $docs = [];

    public static function errores(mixed $valor, string $modulo, string $esquema): array
    {
        $doc = self::$docs[$modulo] ??= Yaml::parseFile(base_path("../../packages/contracts/openapi/panel/{$modulo}.yaml"));
        $schemas = $doc['components']['schemas'] ?? [];
        if (!isset($schemas[$esquema])) {
            return ["El contrato {$modulo} no tiene {$esquema}"];
        }

        return self::revisar($valor, $schemas[$esquema], $schemas, $esquema);
    }

    private static function revisar(mixed $valor, array $schema, array $schemas, string $ruta): array
    {
        if (isset($schema['$ref']) && preg_match('#^\./([\w-]+)\.yaml\#/components/schemas/(\w+)$#', $schema['$ref'], $otro)) {
            $doc = self::$docs[$otro[1]] ??= Yaml::parseFile(base_path("../../packages/contracts/openapi/panel/{$otro[1]}.yaml"));
            $ajenos = $doc['components']['schemas'] ?? [];

            return isset($ajenos[$otro[2]]) ? self::revisar($valor, $ajenos[$otro[2]], $ajenos, $ruta) : ["{$ruta}: falta {$otro[2]} en el contrato {$otro[1]}"];
        }
        if (isset($schema['$ref'])) {
            $nombre = substr($schema['$ref'], strrpos($schema['$ref'], '/') + 1);

            return isset($schemas[$nombre]) ? self::revisar($valor, $schemas[$nombre], $schemas, $ruta) : ["{$ruta}: falta {$nombre} en el contrato"];
        }
        if ($valor === null) {
            return !empty($schema['nullable']) || $schema === [] ? [] : ["{$ruta}: viene null y el contrato no lo permite"];
        }
        if (isset($schema['allOf'])) {
            return array_merge(...array_map(fn (array $s) => self::revisar($valor, $s, $schemas, $ruta), $schema['allOf']));
        }
        if (isset($schema['oneOf'])) {
            foreach ($schema['oneOf'] as $s) {
                if (!self::revisar($valor, $s, $schemas, $ruta)) {
                    return [];
                }
            }

            return ["{$ruta}: no coincide con ninguna forma permitida"];
        }
        if (isset($schema['enum']) && !in_array($valor, $schema['enum'], true)) {
            return ["{$ruta}: " . json_encode($valor) . ' no está entre ' . json_encode($schema['enum'])];
        }

        return match ($schema['type'] ?? null) {
            'string'  => is_string($valor) ? [] : ["{$ruta}: se esperaba texto y vino " . json_encode($valor)],
            'number', 'integer' => is_int($valor) || is_float($valor) ? [] : ["{$ruta}: se esperaba número y vino " . json_encode($valor)],
            'boolean' => is_bool($valor) ? [] : ["{$ruta}: se esperaba sí/no y vino " . json_encode($valor)],
            'array'   => self::lista($valor, $schema, $schemas, $ruta),
            'object'  => self::objeto($valor, $schema, $schemas, $ruta),
            default   => [],
        };
    }

    private static function lista(mixed $valor, array $schema, array $schemas, string $ruta): array
    {
        if (!is_array($valor) || !array_is_list($valor)) {
            return ["{$ruta}: se esperaba una lista"];
        }
        $errores = [];
        foreach ($valor as $i => $item) {
            $errores = array_merge($errores, self::revisar($item, $schema['items'] ?? [], $schemas, "{$ruta}[{$i}]"));
        }

        return $errores;
    }

    private static function objeto(mixed $valor, array $schema, array $schemas, string $ruta): array
    {
        if (!is_array($valor) || ($valor !== [] && array_is_list($valor))) {
            return ["{$ruta}: se esperaba un objeto"];
        }
        $errores = [];
        foreach ($schema['required'] ?? [] as $clave) {
            if (!array_key_exists($clave, $valor)) {
                $errores[] = "{$ruta}.{$clave}: falta en la respuesta";
            }
        }
        foreach ($valor as $clave => $item) {
            if (isset($schema['properties'][$clave])) {
                $errores = array_merge($errores, self::revisar($item, $schema['properties'][$clave], $schemas, "{$ruta}.{$clave}"));
            } elseif (isset($schema['additionalProperties']) && is_array($schema['additionalProperties'])) {
                $errores = array_merge($errores, self::revisar($item, $schema['additionalProperties'], $schemas, "{$ruta}.{$clave}"));
            }
        }

        return $errores;
    }
}
