<?php

use App\Support\Backups\StoredFolders;

const CF_ESCRITURAS = '/(?:Files::disk\(\)|Storage::disk\([^)]*\)|\$disk\w*)\s*->(?:put|putFile|putFileAs|writeStream|append|prepend|copy|move)\(|->store(?:As|Publicly|PubliclyAs)?\((?=\s*(?:[\'"]|\$path|self::|static::))/';

function cfCarpeta(string $expresion, string $codigo, int $nivel = 0): ?string
{
    $expresion = ltrim($expresion);

    if ($nivel > 4) {
        return null;
    }

    if (preg_match('/^([\'"])([a-z][a-z0-9_-]*)(?:\/|\1)/', $expresion, $literal)) {
        return $literal[2];
    }

    if (preg_match('/^(?:self|static)::(\w+)\(/', $expresion, $llamada)
        && preg_match('/function ' . $llamada[1] . '\(.*?\n    \}/s', $codigo, $cuerpo)
        && preg_match('/return (.+?);/s', $cuerpo[0], $devuelve)) {
        return cfCarpeta($devuelve[1], $codigo, $nivel + 1);
    }

    return null;
}

function cfRevisar(string $codigo): array
{
    preg_match_all(CF_ESCRITURAS, $codigo, $hallazgos, PREG_OFFSET_CAPTURE);
    $carpetas = [];

    foreach ($hallazgos[0] as [$texto, $posicion]) {
        if (preg_match('/^(\$disk\w*)/', $texto, $disco)
            && preg_match_all('/' . preg_quote($disco[1], '/') . '\s*=\s*([\w\\\\]+::\w+)\(/', substr($codigo, 0, $posicion), $origen)
            && str_ends_with((string) end($origen[1]), 'OffsiteCopy::disk')) {
            continue;
        }

        $expresion = ltrim(substr($codigo, $posicion + strlen($texto), 400));

        if (preg_match('/^\$(\w+)\s*,/', $expresion, $variable)) {
            preg_match_all('/\$' . $variable[1] . '\s*=\s*(?!=)(.+?);/s', substr($codigo, 0, $posicion), $asignaciones);
            $expresion = (string) end($asignaciones[1]);
        }

        $linea = substr_count(substr($codigo, 0, $posicion), "\n") + 1;
        $carpetas[$linea] = cfCarpeta($expresion, $codigo);
    }

    preg_match_all('/PhotoFiles::(?:store|write|rewrite)\(([^;]+);/', $codigo, $fotos, PREG_OFFSET_CAPTURE);

    foreach ($fotos[1] as [$datos, $posicion]) {
        $base = preg_match('/,\s*([\'"][a-z][a-z0-9_-]*\/.*|(?:self|static)::.*)$/s', $datos, $hallada) ? $hallada[1] : '';
        $carpetas[substr_count(substr($codigo, 0, $posicion), "\n") + 1] = cfCarpeta($base, $codigo);
    }

    return $carpetas;
}

function cfArchivos(): array
{
    $archivos = [];

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path(), FilesystemIterator::SKIP_DOTS)) as $archivo) {
        $relativo = str_replace('\\', '/', substr($archivo->getPathname(), strlen(app_path()) + 1));

        if ($archivo->getExtension() === 'php' && !str_starts_with($relativo, 'Support/Backups/') && $relativo !== 'Support/PhotoFiles.php') {
            $archivos[$relativo] = str_replace("\r\n", "\n", (string) file_get_contents($archivo->getPathname()));
        }
    }

    return $archivos;
}

it('toda carpeta donde el sistema guarda archivos tiene decidido si se respalda', function () {
    $faltan = [];
    $usadas = [];

    foreach (cfArchivos() as $archivo => $codigo) {
        foreach (cfRevisar($codigo) as $linea => $carpeta) {
            if ($carpeta === null || !in_array($carpeta, StoredFolders::known(), true)) {
                $faltan[] = "app/{$archivo}:{$linea} guarda en " . ($carpeta ? "«{$carpeta}»" : 'una carpeta que esta prueba no pudo leer');
            } else {
                $usadas[$carpeta] = true;
            }
        }
    }

    expect($faltan)->toBe([], 'Anota la carpeta en App\Support\Backups\StoredFolders: TENANT (de una empresa), PLATFORM (de la plataforma) o DISCARDED (no se respalda).');

    $declaradas = array_diff(StoredFolders::known(), ['backups', 'web-rubros']);
    expect(array_values(array_diff($declaradas, array_keys($usadas))))->toBe([]);
});

it('nadie guarda archivos por fuera del disco de la aplicación', function () {
    $porFuera = [];

    foreach (cfArchivos() as $archivo => $codigo) {
        if ($archivo !== 'Support/Files.php' && preg_match('/\bStorage::|\bfile_put_contents\(|\bmove_uploaded_file\(|\b(?:storage|public)_path\(/', $codigo, $uso)) {
            $porFuera[] = "app/{$archivo}: {$uso[0]}";
        }
    }

    expect($porFuera)->toBe([]);
});

it('la revisión reconoce una carpeta nueva y una que no se puede leer', function () {
    $nueva = "<?php\nFiles::disk()->put(\"radiografias/{\$tenant->id}/a.jpg\", \$bytes);\n";
    $variable = "<?php\n\$path = \"radiografias/{\$tenant->id}/a.jpg\";\n\$file->storeAs(\$path, 'a.jpg', Files::name());\n";
    $oculta = "<?php\nFiles::disk()->put(\$this->donde(), \$bytes);\n";

    expect(cfRevisar($nueva))->toBe([2 => 'radiografias'])
        ->and(cfRevisar($variable))->toBe([3 => 'radiografias'])
        ->and(cfRevisar($oculta))->toBe([2 => null])
        ->and(StoredFolders::known())->not->toContain('radiografias');
});

it('cada carpeta está en un solo grupo, salvo las imágenes del blog, y tiene nombre para la descarga', function () {
    $empresa = array_keys(StoredFolders::TENANT);
    $plataforma = array_keys(StoredFolders::PLATFORM);
    $fuera = array_keys(StoredFolders::DISCARDED);

    expect(array_values(array_intersect($empresa, $plataforma)))->toBe([StoredFolders::BLOG_IMAGES])
        ->and(array_intersect([...$empresa, ...$plataforma], $fuera))->toBe([])
        ->and(array_values(array_diff([...$empresa, ...$plataforma], array_keys(StoredFolders::LABELS))))->toBe([StoredFolders::LEGACY]);
});
