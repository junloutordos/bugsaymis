{{--
    Shared layout for the browser pages people land on after clicking an
    Approve / Decline link in an Atlas email. Mirrors the email design
    (resources/views/emails/layouts/base.blade.php).

    Sections:
      page-title  <title>
      status      success | danger | warning | info  (icon + eyebrow colour)
      eyebrow     module name, e.g. "Gate Pass"
      title       main heading
      content     body (use .lead, .details, form markup)
      actions     buttons (.btn .btn-primary / .btn-secondary / .btn-danger)
      note        small text under the card (e.g. auto-close notice)
    Page scripts go in @push('scripts').
--}}
@php
    $status = trim($__env->yieldContent('status', 'info'));
@endphp
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>@yield('page-title', 'Atlas') · Atlas</title>
    <link rel="icon" href="{{ asset('favicon.ico') }}">
    <style>
        *{box-sizing:border-box}
        html,body{margin:0;padding:0}
        body{min-height:100vh;display:flex;flex-direction:column;align-items:center;padding:0 16px 40px;background:#EEF3FA;color:#334155;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,'Helvetica Neue',Arial,sans-serif;font-size:15px;line-height:1.6;-webkit-font-smoothing:antialiased}
        main{width:100%;max-width:480px;position:relative}
        .band{position:absolute;top:0;left:0;right:0;height:190px;background-color:#0068D6;background-image:radial-gradient(rgba(255,255,255,.16) 1.2px,transparent 1.2px);background-size:18px 18px}
        body{position:relative}
        main{padding-top:36px}
        .brand{display:block;margin:0 0 20px}
        .brand img{display:block;height:40px;width:auto;margin:0 auto}

        .card{background:#FFFFFF;border:1px solid #DFE8F4;border-radius:18px;overflow:hidden;box-shadow:0 10px 30px rgba(10,42,94,.10)}
        .card-inner{padding:32px}

        .status-icon{display:inline-flex;align-items:center;justify-content:center;width:40px;height:40px;margin:0 0 20px;border-radius:999px}
        .status-icon svg{width:22px;height:22px}
        .status-success .status-icon{background:#E7F6EE;color:#047857}
        .status-danger  .status-icon{background:#FDECEC;color:#B91C1C}
        .status-warning .status-icon{background:#FEF5E1;color:#B45309}
        .status-info    .status-icon{background:#EAF2FD;color:#0068D6}

        .eyebrow{margin:0 0 6px;font-size:12px;line-height:16px;font-weight:600;letter-spacing:.08em;text-transform:uppercase;color:#0068D6}
        h1{margin:0;font-size:22px;line-height:30px;font-weight:700;letter-spacing:-.01em;color:#0A2A5E}
        .lead{margin:12px 0 0;color:#334155}

        .details{margin:24px 0 0;padding:0;border:1px solid #E8EDF3;border-radius:8px;background:#F8FAFC}
        .details div{display:flex;gap:16px;justify-content:space-between;padding:10px 16px;border-bottom:1px solid #EEF2F6;font-size:14px;line-height:20px}
        .details div:last-child{border-bottom:none}
        .details dt{color:#64748B;font-weight:500;flex:0 0 auto}
        .details dd{margin:0;color:#0F172A;text-align:right;overflow-wrap:anywhere}
        .mono{font-family:'SFMono-Regular',Menlo,Consolas,monospace;font-size:13px}

        .badge{display:inline-block;padding:2px 10px;border-radius:999px;font-size:12px;line-height:18px;font-weight:600;background:#EAF2FD;color:#0054B0}
        .reason{margin:20px 0 0;padding:14px 16px;border:1px solid #F5D0D0;border-radius:8px;background:#FEF7F7;color:#7F1D1D;font-size:14px;line-height:22px}
        .reason-label{display:block;margin:0 0 4px;font-size:12px;font-weight:700;letter-spacing:.06em;text-transform:uppercase}

        form{margin:24px 0 0}
        label{display:block;margin:0 0 6px;font-size:14px;font-weight:600;color:#0F172A}
        .req{color:#B91C1C}
        textarea{display:block;width:100%;min-height:120px;padding:10px 12px;border:1px solid #D5DCE6;border-radius:8px;background:#FFFFFF;color:#0F172A;font:inherit;font-size:14px;line-height:22px;resize:vertical}
        textarea:focus{outline:none;border-color:#0068D6;box-shadow:0 0 0 3px rgba(0,104,214,.18)}
        .hint{margin:6px 0 0;font-size:13px;color:#64748B}
        .errors{margin:16px 0 0;padding:10px 14px;border-radius:8px;background:#FEF2F2;color:#991B1B;font-size:14px}

        .actions{display:flex;flex-wrap:wrap;gap:10px;margin:28px 0 0}
        .btn{display:inline-flex;align-items:center;justify-content:center;min-height:42px;padding:10px 20px;border-radius:8px;border:1px solid transparent;font:inherit;font-size:14px;font-weight:600;line-height:20px;text-decoration:none;cursor:pointer;transition:background-color .15s ease,border-color .15s ease}
        .btn:focus-visible{outline:none;box-shadow:0 0 0 3px rgba(0,104,214,.28)}
        .btn-primary{background:#0068D6;color:#FFFFFF}
        .btn-primary:hover{background:#0054B0}
        .btn-secondary{background:#FFFFFF;border-color:#D5DCE6;color:#0A2A5E}
        .btn-secondary:hover{background:#F8FAFC}
        .btn-danger{background:#B91C1C;color:#FFFFFF}
        .btn-danger:hover{background:#991B1B}

        .note{margin:16px 4px 0;font-size:13px;line-height:20px;color:#64748B}
        footer{margin:24px 4px 0;font-size:12px;line-height:18px;color:#6B7A93;text-align:center}
        footer a{color:#64748B}

        @media (max-width:520px){
            body{justify-content:flex-start;padding:24px 12px}
            .card-inner{padding:24px}
            .details div{flex-direction:column;gap:2px}
            .details dd{text-align:left}
            .actions .btn{flex:1 1 100%}
        }
        @media (prefers-reduced-motion:reduce){.btn{transition:none}}
    </style>
</head>
<body>
<div class="band" aria-hidden="true"></div>
<main>
    <a class="brand" href="{{ url('/') }}" aria-label="Atlas home">
        <img src="{{ asset('images/atlas-logo-white.png') }}" alt="Atlas" height="40">
    </a>

    <section class="card status-{{ $status }}" @if(in_array($status, ['success','danger','warning'])) role="status" @endif aria-labelledby="page-title">
        <div class="card-inner">
            <span class="status-icon" aria-hidden="true">
                @switch($status)
                    @case('success')
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12.5l4.5 4.5L19 7.5"/></svg>
                        @break
                    @case('danger')
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M7 7l10 10M17 7L7 17"/></svg>
                        @break
                    @case('warning')
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 8v5M12 16.5v.01"/><circle cx="12" cy="12" r="9"/></svg>
                        @break
                    @default
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M4 7h16M4 12h16M4 17h10"/></svg>
                @endswitch
            </span>

            @hasSection('eyebrow')<p class="eyebrow">@yield('eyebrow')</p>@endif
            <h1 id="page-title">@yield('title')</h1>

            @yield('content')

            @hasSection('actions')
            <div class="actions">@yield('actions')</div>
            @endif
        </div>
    </section>

    @hasSection('note')
    <p class="note">@yield('note')</p>
    @endif

    <footer>
        Atlas · PSHS-CRC Management Information System ·
        <a href="{{ url('/') }}">mis.crc.pshs.edu.ph</a>
    </footer>
</main>
@stack('scripts')
</body>
</html>
