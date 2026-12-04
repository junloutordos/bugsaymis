{{--
    Shared frame for public QR verification pages: Atlas Blue hero with the
    result, then white cards. Mirrors resources/js/Components/Verify/VerifyShell.vue.

    Sections: page-title, tone (valid|invalid|warning), headline, sub, content, footer-note, styles.
--}}
@php
    $tone = trim($__env->yieldContent('tone', 'valid'));
    $chip = ['valid' => '✓ Authentic', 'invalid' => '✕ Not verified', 'warning' => '! Check carefully'][$tone];
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<meta name="theme-color" content="#0068D6">
<title>@yield('page-title', 'Document Verification') — Atlas</title>
<style>
  *,*::before,*::after{box-sizing:border-box;margin:0;padding:0}
  body{font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,'Helvetica Neue',Arial,sans-serif;font-size:14px;line-height:1.55;background:#EEF3FA;color:#334155;min-height:100vh;-webkit-font-smoothing:antialiased}
  .hero{background-color:#0068D6;background-image:radial-gradient(rgba(255,255,255,.16) 1.2px,transparent 1.2px);background-size:18px 18px;padding:20px 16px 84px;text-align:center;color:#fff}
  .bar{max-width:600px;margin:0 auto;display:flex;justify-content:space-between;align-items:center;gap:12px}
  .bar img{height:34px;width:auto;display:block}
  .bar span{font-size:12px;font-weight:600;color:#D9EEFF;text-align:right}
  .art{display:block;width:210px;height:auto;margin:10px auto 4px}
  .chip{display:inline-block;padding:5px 14px;border-radius:99px;font-size:12px;font-weight:700}
  .tone-valid .chip{background:#E7F6EE;color:#047857}
  .tone-invalid .chip{background:#FDECEC;color:#B91C1C}
  .tone-warning .chip{background:#FEF5E1;color:#92400E}
  h1{font-size:26px;line-height:1.25;margin:12px auto 6px;max-width:520px}
  .sub{max-width:420px;margin:0 auto;color:#EAF4FF;font-size:14px}
  main{max-width:628px;margin:-56px auto 0;padding:0 14px 32px;position:relative}
  .card{background:#fff;border:1px solid #DFE8F4;border-radius:18px;box-shadow:0 10px 30px rgba(10,42,94,.10);padding:22px;margin-bottom:14px;overflow-wrap:anywhere}
  .label{font-size:11px;font-weight:700;letter-spacing:.09em;color:#64748B;text-transform:uppercase;margin-bottom:6px}
  .heading{font-size:19px;font-weight:700;color:#0A2A5E;line-height:1.35}
  .muted{font-size:13px;color:#64748B}
  a{color:#0068D6}
  .rows{display:block}
  .row{display:flex;gap:16px;padding:11px 0;border-bottom:1px solid #EEF2F6}
  .row:last-child{border-bottom:none;padding-bottom:0}
  .row dt{flex:0 0 36%;color:#64748B;font-weight:500}
  .row dd{flex:1;min-width:0;color:#0F172A}
  .trail{list-style:none}
  .step{position:relative;display:flex;gap:14px;padding-bottom:22px}
  .step:last-child{padding-bottom:0}
  .step::before{content:"";position:absolute;left:13px;top:32px;bottom:4px;width:2px;background:#D9EEFF}
  .step:last-child::before{display:none}
  .dot{flex:0 0 28px;height:28px;border-radius:50%;display:flex;align-items:center;justify-content:center;font-weight:700;background:#E7F6EE;color:#047857}
  .step.bad .dot{background:#FDECEC;color:#B91C1C}
  .step-body{flex:1;min-width:0}
  .stage{font-size:11px;font-weight:700;letter-spacing:.08em;text-transform:uppercase;color:#0068D6}
  .signer{font-size:15px;font-weight:700;color:#0A2A5E}
  .sig-img{display:block;max-height:52px;max-width:200px;object-fit:contain;margin:8px 0;padding:4px 10px;border:1px solid #E3EAF4;border-radius:10px;background:#F8FAFD}
  .valid-text{font-weight:700;color:#047857}
  .invalid-text{font-weight:700;color:#B91C1C}
  details summary{cursor:pointer;font-weight:700;color:#0A2A5E;font-size:13px}
  details[open] summary{margin-bottom:8px}
  .mono{font-family:'SFMono-Regular',Menlo,Consolas,monospace;font-size:11px;color:#64748B;word-break:break-all}
  .step details{margin-top:8px}
  .step summary{font-size:12px;color:#0068D6}
  .notice{border-left:4px solid #0068D6}
  .notice.warn{border-left-color:#FDA707}
  .notice.danger{border-left-color:#B91C1C}
  .notice ul{margin:8px 0 0 18px}
  .button{display:block;text-align:center;margin-top:12px;background:#0068D6;color:#fff;padding:12px;border-radius:10px;font-weight:700;text-decoration:none}
  .button:focus-visible,summary:focus-visible{outline:3px solid #84C8FB;outline-offset:2px}
  iframe{width:100%;height:360px;border:1px solid #E3EAF4;border-radius:10px;display:block;margin-top:10px}
  .footer{text-align:center;font-size:12px;color:#6B7A93;margin-top:18px}
  @media (max-width:420px){.row{flex-direction:column;gap:2px}.row dt{flex-basis:auto}h1{font-size:23px}}
  @yield('styles')
</style>
</head>
<body class="tone-{{ $tone }}">
  <header class="hero">
    <div class="bar">
      <img src="{{ asset('images/atlas-logo-white.png') }}" alt="Atlas">
      <span>@yield('page-title', 'Document Verification')</span>
    </div>
    <img class="art" src="{{ asset('images/verify/shield-'.$tone.'.svg') }}" alt="">
    <span class="chip">{{ $chip }}</span>
    <h1>@yield('headline')</h1>
    <p class="sub">@yield('sub')</p>
  </header>
  <main>
    @yield('content')
    <p class="footer">
      @hasSection('footer-note')@yield('footer-note')<br>@endif
      Checked {{ now('Asia/Manila')->format('F j, Y \a\t g:i A') }} (Philippine time)<br>
      Philippine Science High School – Caraga Region Campus
    </p>
  </main>
</body>
</html>
