<!doctype html>
<html lang="en" xmlns="http://www.w3.org/1999/xhtml" xmlns:v="urn:schemas-microsoft-com:vml" xmlns:o="urn:schemas-microsoft-com:office:office">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <meta name="x-apple-disable-message-reformatting">
    <meta name="format-detection" content="telephone=no, date=no, address=no, email=no">
    <meta name="color-scheme" content="light">
    <meta name="supported-color-schemes" content="light">
    <title>@yield('email-title', 'Atlas Notification')</title>
    <!--[if mso]>
    <noscript><xml><o:OfficeDocumentSettings><o:PixelsPerInch>96</o:PixelsPerInch></o:OfficeDocumentSettings></xml></noscript>
    <style>body,table,td,p,a,span,h1{font-family:Arial,Helvetica,sans-serif!important}</style>
    <![endif]-->
    {{--
        Atlas email design system. These rules are inlined at send time by
        App\Mail\Support\InlineEmailCss so Gmail/Outlook render them; @media
        rules stay in <head> for clients that support them.
        Palette (from the Atlas logo): Blue #0068D6 · Sky #0088F0 · Navy #0A2A5E · Amber #FDA707.
    --}}
    <style>
        :root{color-scheme:light;supported-color-schemes:light}
        body{margin:0;padding:0;width:100%;background-color:#F4F6FA;-webkit-text-size-adjust:100%;-ms-text-size-adjust:100%}
        table{border-collapse:collapse;mso-table-lspace:0;mso-table-rspace:0}
        img{border:0;outline:none;text-decoration:none;-ms-interpolation-mode:bicubic}
        a{color:#0068D6}
        strong{color:#0F172A;font-weight:600}

        .shell{background-color:#F4F6FA;width:100%}
        .container{width:100%;max-width:600px}
        .masthead{padding:32px 8px 20px 8px}
        .logo-img{display:block;height:28px;width:auto}

        .card{background-color:#FFFFFF;border:1px solid #E3E8EF;border-radius:12px}
        .card-rule{height:4px;line-height:4px;font-size:4px;background-color:#0068D6;border-radius:12px 12px 0 0}
        .card-header{padding:32px 40px 0 40px;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,'Helvetica Neue',Arial,sans-serif}
        .eyebrow{margin:0 0 8px 0;font-size:12px;line-height:16px;font-weight:600;letter-spacing:.08em;text-transform:uppercase;color:#0068D6}
        .title{margin:0;font-size:22px;line-height:30px;font-weight:700;letter-spacing:-.01em;color:#0A2A5E}
        .header-rule{padding:24px 40px 0 40px}
        .header-rule-line{border-top:1px solid #EEF2F6;height:1px;line-height:1px;font-size:1px}

        .card-body{padding:24px 40px 8px 40px;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,'Helvetica Neue',Arial,sans-serif;font-size:15px;line-height:24px;color:#334155}
        .card-body p{margin:0 0 16px 0}
        .greeting{margin:0 0 12px 0;font-size:15px;line-height:24px;color:#0F172A}
        .lead{margin:0 0 20px 0;font-size:15px;line-height:24px;color:#334155}
        .muted{color:#64748B;font-size:13px;line-height:20px}
        .section-label{margin:24px 0 8px 0;font-size:12px;line-height:16px;font-weight:600;letter-spacing:.06em;text-transform:uppercase;color:#64748B}

        .details{width:100%;margin:4px 0 20px 0;background-color:#F8FAFC;border:1px solid #E8EDF3;border-radius:8px}
        .details td{padding:10px 16px;vertical-align:top;border-bottom:1px solid #EEF2F6;font-size:14px;line-height:20px}
        .details tr:last-child td{border-bottom:none}
        .lbl{width:36%;color:#64748B;font-weight:500;padding-right:12px}
        .val{color:#0F172A}

        .badge{display:inline-block;padding:2px 10px;border-radius:999px;font-size:12px;line-height:18px;font-weight:600;white-space:nowrap}
        .badge-blue,.badge-purple{background-color:#EAF2FD;color:#0054B0}
        .badge-cyan{background-color:#E6F6FD;color:#05628F}
        .badge-green{background-color:#E7F6EE;color:#047857}
        .badge-amber{background-color:#FEF5E1;color:#92400E}
        .badge-red{background-color:#FDECEC;color:#B91C1C}
        .badge-slate{background-color:#EEF2F6;color:#475569}
        .priority-urgent{background-color:#FDECEC;color:#B91C1C}
        .priority-high{background-color:#FEF5E1;color:#92400E}
        .priority-normal{background-color:#EAF2FD;color:#0054B0}
        .priority-low{background-color:#EEF2F6;color:#475569}

        .callout{margin:20px 0 8px 0;padding:14px 16px;border-radius:8px;border-left:3px solid #0068D6;background-color:#F0F6FE;color:#0A2A5E;font-size:14px;line-height:22px}
        .callout-blue{border-left-color:#0068D6;background-color:#F0F6FE;color:#0A2A5E}
        .callout-green{border-left-color:#059669;background-color:#EFF8F3;color:#064E3B}
        .callout-amber{border-left-color:#FDA707;background-color:#FFF8EB;color:#78350F}
        .callout-red{border-left-color:#DC2626;background-color:#FEF2F2;color:#7F1D1D}
        .callout-title{margin:0 0 4px 0;font-size:12px;line-height:16px;font-weight:700;letter-spacing:.06em;text-transform:uppercase}
        .reason-box{margin:16px 0;padding:14px 16px;border-radius:8px;border:1px solid #F5D0D0;background-color:#FEF7F7;color:#7F1D1D;font-size:14px;line-height:22px}

        .code-box{margin:8px 0 24px 0;padding:20px 24px;border:1px solid #E3E8EF;border-radius:10px;background-color:#F8FAFC;text-align:center}
        .code-label{margin:0 0 6px 0;font-size:12px;line-height:16px;font-weight:600;letter-spacing:.08em;text-transform:uppercase;color:#64748B}
        .code-value{margin:0;font-family:'SFMono-Regular',Menlo,Consolas,'Courier New',monospace;font-size:34px;line-height:42px;font-weight:700;letter-spacing:8px;color:#0A2A5E}

        .preview-callout{margin:20px 0 8px 0;padding:14px 16px;border:1px solid #F7DFA6;background-color:#FFF8EB;border-radius:8px}
        .preview-pill{display:inline-block;margin:0 0 8px 0;padding:2px 8px;border-radius:999px;background-color:#FEF0CC;color:#92400E;font-size:11px;line-height:16px;font-weight:700;letter-spacing:.06em;text-transform:uppercase}
        .preview-title{margin:0 0 4px 0;font-size:15px;font-weight:600;color:#0F172A}
        .preview-note{margin:0 0 8px 0;font-size:14px;line-height:22px;color:#475569}
        .preview-list{margin:0;padding:0 0 0 18px}
        .preview-list li{margin:0 0 4px 0;font-size:14px;line-height:22px;color:#475569}
        .change-group{margin:20px 0 4px 0}
        .change-group-title{margin:0 0 8px 0;font-size:12px;font-weight:600;letter-spacing:.06em;text-transform:uppercase;color:#64748B}
        .change-list{margin:0;padding:0;list-style:none}
        .change-item{position:relative;margin:0 0 8px 0;padding-left:16px;font-size:14px;line-height:22px;color:#475569}
        .change-dot-blue,.change-dot-slate{position:absolute;left:0;top:8px;display:inline-block;width:6px;height:6px;border-radius:50%}
        .change-dot-blue{background-color:#0068D6}
        .change-dot-slate{background-color:#CBD5E1}

        .rating-grid{width:100%;margin:8px 0 16px 0;font-size:13px;line-height:18px;border:1px solid #E3E8EF}
        .rating-grid th{padding:8px 6px;background-color:#F8FAFC;border:1px solid #E3E8EF;color:#64748B;font-size:11px;font-weight:600;letter-spacing:.04em;text-transform:uppercase;text-align:center}
        .rating-grid td{padding:9px 6px;border:1px solid #E3E8EF;color:#334155;text-align:center}
        .rating-grid .plan-col{text-align:left;color:#475569;font-size:12px}
        .rating-grid .avg-val{font-weight:700;color:#0A2A5E}
        .rating-grid .overall-row td{background-color:#F0F6FE;font-weight:700}

        .amount-box{margin:4px 0 20px 0;padding:20px 24px;border:1px solid #E3E8EF;border-left:3px solid #0068D6;border-radius:8px;background-color:#F8FAFC}
        .amount-label{margin:0 0 4px 0;font-size:12px;line-height:16px;font-weight:600;letter-spacing:.06em;text-transform:uppercase;color:#64748B}
        .amount-value{margin:0 0 10px 0;font-size:28px;line-height:36px;font-weight:700;letter-spacing:-.01em;color:#0A2A5E}
        .amount-note{margin:0;font-size:14px;line-height:22px;color:#334155}
        .data-table{width:100%;margin:0 0 20px 0;border:1px solid #E8EDF3;font-size:14px;line-height:20px}
        .data-table th{padding:9px 14px;background-color:#F8FAFC;border-bottom:1px solid #E8EDF3;color:#64748B;font-size:11px;font-weight:600;letter-spacing:.06em;text-transform:uppercase;text-align:left}
        .data-table td{padding:9px 14px;border-bottom:1px solid #EEF2F6;color:#334155}
        .data-table .num{text-align:right;white-space:nowrap;font-variant-numeric:tabular-nums;color:#0F172A}
        .data-table .total-row td{background-color:#F0F6FE;border-top:1px solid #D5DCE6;border-bottom:none;font-weight:600;color:#0A2A5E}

        .card-actions{padding:8px 40px 32px 40px;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,'Helvetica Neue',Arial,sans-serif}
        .btn-table{display:inline-block;margin:0 8px 8px 0;vertical-align:middle}
        .btn-cell{border-radius:8px;background-color:#0068D6}
        .btn-cell-secondary{border-radius:8px;background-color:#FFFFFF;border:1px solid #D5DCE6}
        /* .btn is applied to the <a> inside .btn-cell (see x-email.button). Legacy
           <a class="btn btn-*"> markup falls back to the same look. */
        .btn{display:inline-block;padding:12px 22px;border-radius:8px;background-color:#0068D6;color:#FFFFFF!important;font-size:14px;line-height:20px;font-weight:600;text-decoration:none!important;mso-padding-alt:0}
        .btn-primary,.btn-blue,.btn-cyan,.btn-green{background-color:#0068D6;color:#FFFFFF!important}
        .btn-secondary{background-color:#FFFFFF;color:#0A2A5E!important}
        .btn-danger{background-color:#FFFFFF;color:#B91C1C!important}
        .btn-red{background-color:#FFFFFF;color:#B91C1C!important;border:1px solid #D5DCE6}

        .fallback{padding:0 40px 28px 40px;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,'Helvetica Neue',Arial,sans-serif;font-size:12px;line-height:18px;color:#64748B}
        .fallback p{margin:0 0 6px 0}
        .fallback a{color:#0068D6;word-break:break-all}

        .footer{padding:24px 8px 40px 8px;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,'Helvetica Neue',Arial,sans-serif;font-size:12px;line-height:18px;color:#8492A6}
        .footer p{margin:0 0 8px 0}
        .footer a{color:#64748B;text-decoration:underline}
        hr.divider{border:none;border-top:1px solid #EEF2F6;margin:20px 0}

        @media only screen and (max-width:620px){
            .masthead{padding:24px 16px 16px 16px!important}
            .card-header{padding:28px 24px 0 24px!important}
            .header-rule{padding:20px 24px 0 24px!important}
            .card-body{padding:20px 24px 4px 24px!important}
            .card-actions{padding:4px 24px 28px 24px!important}
            .fallback{padding:0 24px 24px 24px!important}
            .footer{padding:20px 16px 32px 16px!important}
            .title{font-size:20px!important;line-height:28px!important}
            .lbl{width:40%!important}
            .btn-table{display:block!important;width:100%!important;margin:0 0 10px 0!important}
            .btn{display:block!important;text-align:center!important}
        }
    </style>
</head>
<body>
{{-- Inbox preview text (preheader). Falls back to the title so the inbox line never reads "Hello …". --}}
<div style="display:none;font-size:1px;line-height:1px;max-height:0;max-width:0;opacity:0;overflow:hidden;mso-hide:all;">
    @hasSection('preheader')@yield('preheader')@else @yield('header-title', 'Atlas notification')@endif
    &#847;&zwnj;&nbsp;&#847;&zwnj;&nbsp;&#847;&zwnj;&nbsp;&#847;&zwnj;&nbsp;&#847;&zwnj;&nbsp;&#847;&zwnj;&nbsp;&#847;&zwnj;&nbsp;&#847;&zwnj;&nbsp;&#847;&zwnj;&nbsp;&#847;&zwnj;&nbsp;&#847;&zwnj;&nbsp;&#847;&zwnj;&nbsp;
</div>

@php
    $atlasLogoSrc = isset($message) && method_exists($message, 'embed')
        ? $message->embed(public_path('images/atlas-logo-compact.png'))
        : asset('images/atlas-logo-compact.png');
@endphp

<table role="presentation" class="shell" width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="#F4F6FA">
<tr>
<td align="center" style="padding:0 12px;">
    <!--[if mso]><table role="presentation" width="600" cellpadding="0" cellspacing="0" border="0"><tr><td><![endif]-->
    <table role="presentation" class="container" width="100%" cellpadding="0" cellspacing="0" border="0" style="max-width:600px;">

        {{-- Masthead --}}
        <tr>
            <td class="masthead" align="left">
                <img src="{{ $atlasLogoSrc }}" alt="Atlas" class="logo-img" height="28" width="76" style="height:28px;width:auto;">
            </td>
        </tr>

        {{-- Card --}}
        <tr>
            <td>
                <table role="presentation" class="card" width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="#FFFFFF">
                    <tr><td class="card-rule" bgcolor="#0068D6">&nbsp;</td></tr>

                    <tr>
                        <td class="card-header">
                            <p class="eyebrow">@yield('header-subtitle', 'Atlas')</p>
                            <h1 class="title">@yield('header-title', 'Notification')</h1>
                        </td>
                    </tr>
                    <tr><td class="header-rule"><div class="header-rule-line">&nbsp;</div></td></tr>

                    <tr>
                        <td class="card-body">
                            @yield('content')
                        </td>
                    </tr>

                    @hasSection('actions')
                    <tr>
                        <td class="card-actions" align="left">
                            @yield('actions')
                        </td>
                    </tr>
                    @endif

                    @hasSection('fallback-links')
                    <tr>
                        <td class="fallback">
                            <p>If a button doesn't work, copy the link into your browser:</p>
                            @yield('fallback-links')
                        </td>
                    </tr>
                    @endif
                </table>
            </td>
        </tr>

        {{-- Footer --}}
        <tr>
            <td class="footer" align="left">
                @hasSection('footer-note')
                <p>@yield('footer-note')</p>
                @endif
                <p>Sent automatically by Atlas, the PSHS-CRC Management Information System. Replies to this address are not monitored.</p>
                <p>Philippine Science High School – Caraga Region Campus · Ampayon, Butuan City<br>
                    <a href="https://mis.crc.pshs.edu.ph">mis.crc.pshs.edu.ph</a></p>
            </td>
        </tr>
    </table>
    <!--[if mso]></td></tr></table><![endif]-->
</td>
</tr>
</table>
</body>
</html>
