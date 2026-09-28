<!doctype html>
<html>
<head>
    <meta charset="utf-8">
    <style>@include('alp.forms._styles')</style>
</head>
<body>
@yield('content')
<div class="form-footer">
    <span>{{ $formCode ?? '' }} 05/08/2026</span>
    @if(!empty($verifyQrSvg))
    <span class="verify-stamp">
        <img src="data:image/svg+xml;base64,{{ $verifyQrSvg }}" alt="Verify">
        <span>Scan to verify signatures</span>
    </span>
    @endif
</div>
</body>
</html>
