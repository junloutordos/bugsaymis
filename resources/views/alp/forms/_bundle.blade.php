<!doctype html>
<html>
<head>
    <meta charset="utf-8">
    <style>@include('alp.forms._styles')</style>
</head>
<body>
<div class="cover-logo"><img src="{{ public_path('images/alp-logo.png') }}" style="width:147mm;" alt="Alternative Learning Program"></div>
<div class="cover-title">
    <p class="cover-house">{{ strtoupper($cycle->program->name) }}</p>
    <p class="cover-sub">Accreditation Documents</p>
</div>
<div class="cover-verify">
    @include('partials.signature.verify-footer', ['footer' => $sigFooter ?? null, 'reference' => 'ALP Accreditation Documents'])
</div>
<div class="cover-sy">SY {{ str_replace('-', '–', $cycle->schoolYear->name) }}</div>
@foreach($sections as $section)
    <pagebreak orientation="{{ $section['landscape'] ? 'L' : 'P' }}" margin-top="{{ !empty($section['compactMargins']) ? 12 : 25.4 }}mm" margin-bottom="{{ !empty($section['compactMargins']) ? 15 : 25.4 }}mm" />
    <htmlpagefooter name="footer{{ $loop->index }}">
        <div class="form-footer-inline">{{ $section['formCode'] }} 05/08/2026</div>
    </htmlpagefooter>
    <sethtmlpagefooter name="footer{{ $loop->index }}" value="on" show-this-page="1" />
    {!! $section['html'] !!}
@endforeach
</body>
</html>
