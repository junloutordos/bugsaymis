<!doctype html>
<html>
<head>
  <meta charset="utf-8">
  <style>
    *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }

    body { font-family: Arial, Helvetica, sans-serif; font-size: 9pt; line-height: 1.35; color: #0f172a; }

    .copy { padding-bottom: 5mm; }
    .copy-divider { border-top: 1px dashed #94a3b8; margin: 2.5mm 0 5mm; }

    .header { text-align: center; margin-bottom: 1mm; }
    .header .system { font-size: 11pt; font-weight: bold; text-transform: uppercase; letter-spacing: 0.3pt; }
    .header .campus { font-size: 9pt; }
    .title { text-align: center; font-size: 12pt; font-weight: bold; text-transform: uppercase; letter-spacing: 0.5pt; margin: 1.5mm 0 3mm; }

    .to-line { margin-bottom: 2mm; }

    /* Each name part sits in its own column so its caption on row 2 lines
       up under it regardless of name length (auto table layout sizes each
       column to its widest row). The border-bottom on every name-part cell
       forms one continuous underline via border-collapse, matching the
       QMS form's single blank line. */
    table.admit-table { width: 100%; border-collapse: collapse; margin-bottom: 1mm; }
    .admit-prefix, .admit-part { border-bottom: 0.75pt solid #0f172a; padding-bottom: 0.75mm; vertical-align: bottom; white-space: nowrap; }
    .admit-prefix { padding-right: 1.5mm; }
    .admit-part { font-weight: bold; padding-right: 2mm; }
    .admit-mi { padding-right: 5mm; }
    .yearsec-cell { width: 48mm; text-align: right; white-space: nowrap; vertical-align: bottom; padding-bottom: 0.75mm; }
    .sub { font-size: 6.75pt; color: #64748b; margin-top: 0.5mm; letter-spacing: 0.2pt; font-weight: normal; }

    table.grid { width: 100%; border-collapse: collapse; margin-bottom: 2.5mm; table-layout: fixed; }
    table.grid td { vertical-align: top; padding: 0 2mm; }
    .col-offense { width: 34%; border-right: 0.5pt solid #cbd5e1; }
    .col-subjects { width: 22%; border-right: 0.5pt solid #cbd5e1; }
    /* mPDF renders borders on nested <div>s unreliably (they fragment per
       text line instead of forming a box) but renders <td> borders
       correctly, so the registrar box border and every blank-line below use
       a table cell, never a div, for the border. */
    /* padding-bottom on this bordered <td> is silently ignored by mPDF
       (verified: 1.5mm through 6mm all rendered identically), so the
       bottom gap comes from an explicit spacer element instead — see
       .registrar-spacer below. */
    .col-registrar { width: 44%; padding: 2mm !important; border: 0.75pt solid #0f172a; }
    /* mPDF collapses an empty block to zero height, so this needs actual
       text content (a &nbsp;) to occupy a real line box. */
    .registrar-spacer { font-size: 8pt; line-height: 1; }

    .box-label { font-weight: bold; font-size: 8pt; text-transform: uppercase; letter-spacing: 0.3pt; margin-bottom: 1.5mm; padding-bottom: 0.75mm; border-bottom: 0.5pt solid #cbd5e1; }
    .offense-row { margin: 1mm 0; }
    .check { display: inline-block; width: 3.5mm; }
    .excused-row span { margin-right: 4mm; }
    .sig-caption { font-size: 6.75pt; color: #64748b; margin-top: 0.5mm; text-align: center; letter-spacing: 0.2pt; }

    .field-line { margin: 2mm 0; }
    .field-label { font-weight: bold; }

    table.sigline-row { width: 100%; border-collapse: collapse; }
    .sigline-label { white-space: nowrap; padding-right: 1.5mm; vertical-align: bottom; }
    .sigline-blank-center { border-bottom: 0.75pt solid #0f172a; text-align: center; font-weight: bold; font-size: 9pt; padding: 1mm 2mm 1.5mm; vertical-align: bottom; }

    /* "Certified by" mirrors the Noted-by grid's own column widths below
       (fixed, shorter blanks instead of stretching to fill the row) — see
       .noted-label / .sigline-label / .sigline-blank-center overrides. */
    table.certified-grid { width: 100%; border-collapse: collapse; margin: 2.5mm 0; table-layout: fixed; }
    .certified-grid td { padding: 0.75mm 1mm 1.5mm 0; vertical-align: bottom; }
    .certified-grid .noted-label { width: 13%; }
    .certified-grid .sigline-label { width: 26%; }
    .certified-grid .sigline-blank-center { width: 20%; }
    .certified-grid .sigline-label:last-of-type { padding-left: 3mm; width: 21%; }

    table.noted-grid { width: 100%; border-collapse: collapse; margin: 2.5mm 0; table-layout: fixed; }
    .noted-grid td { padding: 0.75mm 1mm 1.5mm 0; vertical-align: bottom; }
    .noted-label { width: 13%; font-weight: bold; vertical-align: top; padding-top: 0.5mm !important; }
    .noted-grid .sigline-label { width: 25%; }
    .noted-grid .sigline-blank-center { width: 20.66%; }

    .footer-note { margin-top: 3.5mm; font-size: 6.75pt; color: #334155; }
    .footer-code { margin-top: 1mm; font-size: 6.75pt; font-weight: bold; }
  </style>
</head>
<body>
  @include('homeroom-attendance.partials.admission-slip-copy')
  <div class="copy-divider"></div>
  @include('homeroom-attendance.partials.admission-slip-copy')
</body>
</html>
