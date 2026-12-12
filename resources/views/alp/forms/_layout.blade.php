<!doctype html>
<html>
<head>
    <meta charset="utf-8">
    <style>@include('alp.forms._styles')</style>
</head>
<body>
@yield('content')
@include('partials.signature.verify-footer', ['footer' => $sigFooter ?? null, 'reference' => 'ALP Accreditation'])
<div class="form-footer">
    <span>{{ $formFooterText ?? (($formCode ?? '').' 05/08/2026') }}</span>
</div>
</body>
</html>
