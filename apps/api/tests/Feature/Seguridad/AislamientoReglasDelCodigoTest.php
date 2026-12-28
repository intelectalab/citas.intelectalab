<?php

function appSources(): array
{
    $files = [];
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path(), FilesystemIterator::SKIP_DOTS));

    foreach ($iterator as $file) {
        if ($file->getExtension() === 'php') {
            $files[str_replace('\\', '/', substr($file->getPathname(), strlen(app_path()) + 1))] = (string) file_get_contents($file->getPathname());
        }
    }

    return $files;
}

it('nadie quita el filtro por empresa fuera de la carpeta de la plataforma', function () {
    $found = [];

    foreach (appSources() as $path => $source) {
        if (str_starts_with($path, 'Platform/')) {
            continue;
        }

        if (preg_match_all('/withoutGlobalScopes?\s*\((?!\s*Tenant::WITHOUT_DEMOS\s*\))/', $source, $matches, PREG_OFFSET_CAPTURE)) {
            foreach ($matches[0] as [$text, $offset]) {
                $found[] = $path . ':' . (substr_count(substr($source, 0, $offset), "\n") + 1);
            }
        }
    }

    expect($found)->toBe([], 'Para ver datos de todas las empresas usa App\Platform\AllTenants::query(...) desde la plataforma.');
});

it('la regla detecta el uso prohibido', function () {
    $source = '<?php Customer::withoutGlobalScopes()->get(); Customer::withoutGlobalScope(TenantScope::class)->get(); Tenant::withoutGlobalScope(Tenant::WITHOUT_DEMOS)->get(); Tenant::withoutGlobalScopes([Tenant::WITHOUT_DEMOS, TenantScope::class])->get();';

    expect(preg_match_all('/withoutGlobalScopes?\s*\((?!\s*Tenant::WITHOUT_DEMOS\s*\))/', $source))->toBe(3);
});
