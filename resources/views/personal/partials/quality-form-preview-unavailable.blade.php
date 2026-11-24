<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Form preview unavailable</title>
</head>
<body style="font: 1rem system-ui, sans-serif; margin: 1rem">
    <p>{{ $message ?? 'The PDF preview could not be loaded.' }} <a href="{{ route('quality-forms.download', $document) }}">Download file</a></p>
</body>
</html>
