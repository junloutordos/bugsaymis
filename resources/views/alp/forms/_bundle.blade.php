<!doctype html>
<html>
<head>
    <meta charset="utf-8">
    <style>@include('alp.forms._styles')</style>
</head>
<body>
<div class="cover-block">
    <p>PSHS-CRC in Butuan City</p>
    <p>Alternative Learning Program</p>
    <p>S.Y. {{ $cycle->schoolYear->name }}</p>
    <div class="cover-rule"></div>
    <p class="cover-house">{{ strtoupper($cycle->program->name) }}</p>
    <p>Accreditation Documents</p>
    @if(!empty($verifyQrSvg))
    <div class="cover-verify">
        <img src="data:image/svg+xml;base64,{{ $verifyQrSvg }}" alt="Verify">
        <span>Digitally signed — scan to verify every stage's signature</span>
    </div>
    @endif
</div>
@foreach($sections as $section)
    <pagebreak orientation="{{ $section['landscape'] ? 'L' : 'P' }}" />
    <htmlpagefooter name="footer{{ $loop->index }}">
        <div class="form-footer-inline">{{ $section['formCode'] }} 05/08/2026</div>
    </htmlpagefooter>
    <sethtmlpagefooter name="footer{{ $loop->index }}" value="on" show-this-page="1" />
    {!! $section['html'] !!}
@endforeach
</body>
</html>
