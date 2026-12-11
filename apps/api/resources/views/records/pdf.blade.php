<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>{{ $record['template_name'] }}</title>
    <style>
@include('records._styles')
    </style>
</head>
<body>
    <div class="footer">
        @if ($document['footer'])<div class="brand">{{ $document['footer'] }}</div>@endif
        Documento generado el {{ $printedAt }} por {{ $printedBy }} · Información confidencial
    </div>

    @include('records._record')
</body>
</html>
