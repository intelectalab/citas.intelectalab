<?php

namespace App\Support;

use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class RouteIds
{
    public static function notFound(QueryException $e): ?NotFoundHttpException
    {
        if ((string) $e->getCode() !== '22P02') {
            return null;
        }

        $route = request()->route();

        if (!$route) {
            return null;
        }

        foreach ($route->parameters() as $value) {
            if (is_string($value) && !Str::isUuid($value) && !ctype_digit($value)) {
                return new NotFoundHttpException('No encontramos lo que buscas. Revisa la dirección.', $e);
            }
        }

        return null;
    }
}
