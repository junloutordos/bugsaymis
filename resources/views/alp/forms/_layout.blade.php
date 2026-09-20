<!doctype html>
<html>
<head>
    <meta charset="utf-8">
    <style>@include('alp.forms._styles')</style>
</head>
<body>
@yield('content')
<div class="form-footer">{{ $formCode ?? '' }} 05/08/2026</div>
</body>
</html>
