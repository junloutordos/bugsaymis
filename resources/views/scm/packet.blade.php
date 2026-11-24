<!doctype html>
<html>
<head>
  <meta charset="utf-8">
  <style>
    div.P { padding: 0 14mm; }
    div.L { padding: 0 12mm; }
    body { font-family: Arial, Helvetica, sans-serif; font-size: 8pt; color: #0f2a43; }
    .title { text-align: center; font-size: 12.5pt; font-weight: bold; text-transform: uppercase; letter-spacing: 0.4pt; color: #0b2545; margin: 1mm 0 0.8mm; }
    .rule { width: 18mm; height: 0.6mm; background-color: #1f4e79; margin: 1.2mm auto 1.6mm; }
    .sub { text-align: center; font-size: 8.5pt; color: #3d5266; }
    .sub b { color: #0b2545; }
    table.grid { width: 100%; border-collapse: collapse; margin-top: 3.5mm; }
    table.grid th, table.grid td { border: 0.3pt solid #aebccc; padding: 1.1mm 1.6mm; font-size: 7.5pt; vertical-align: top; }
    table.grid th { background-color: #dfe8f1; color: #0b2545; font-weight: bold; text-transform: uppercase; font-size: 6.8pt; border-color: #93a6bb; }
    table.grid tr.subhead td { background-color: #f4f7fa; color: #52657a; font-size: 6.5pt; font-style: italic; padding-top: 0.4mm; padding-bottom: 0.4mm; border-color: #93a6bb; }
    table.grid tr.alt td { background-color: #f4f7fa; }
    table.grid tr.heading td { background-color: #eaf0f6; color: #0b2545; font-weight: bold; text-transform: uppercase; border-top: 0.6pt solid #93a6bb; }
    table.grid.dense th, table.grid.dense td { padding: 0.5mm 0.25mm; font-size: 5.5pt; }
    .l { text-align: left; } .r { text-align: right; } .c { text-align: center; }
    .tbl-title { font-weight: bold; margin-top: 4.5mm; font-size: 8.5pt; color: #0b2545; border-bottom: 0.4pt solid #93a6bb; padding-bottom: 0.6mm; }
    .notes { font-size: 7pt; color: #52657a; margin-top: 1.5mm; }
    table.sig { width: 100%; margin-top: 7mm; page-break-inside: avoid; }
    table.sig td { vertical-align: bottom; padding: 0 3mm 0 0; }
    .signame { font-weight: bold; font-size: 8pt; color: #0b2545; }
    .sigrole { font-size: 7.5pt; color: #52657a; }
    .siglbl { font-size: 7.5pt; font-weight: bold; color: #1f4e79; text-transform: uppercase; letter-spacing: 0.3pt; }
    table.sigs { width: 100%; margin-top: 8mm; page-break-inside: avoid; border-collapse: collapse; }
    table.sigs td { vertical-align: bottom; text-align: center; padding: 0; }
    table.sigs td.sigs-lbl { text-align: left; font-size: 7pt; font-weight: bold; color: #1f4e79; text-transform: uppercase; letter-spacing: 0.9pt; border-left: 1.4pt solid #1f4e79; padding: 0.6mm 0 0.6mm 2mm; }
    table.sigs tr.sigs-gap td { height: 4mm; font-size: 1pt; }
    table.sigs td.sigs-line { border-top: 0.6pt solid #0b2545; padding-top: 1.2mm; }
    .sigs-name { font-weight: bold; font-size: 8.2pt; color: #0b2545; }
    .sigs-role { font-size: 7pt; color: #52657a; margin-top: 0.4mm; }
    .box { border: 0.3pt solid #aebccc; border-left: 1.2pt solid #1f4e79; background-color: #f8fafc; padding: 1.6mm 2.2mm; margin-top: 1.8mm; font-size: 7.5pt; }
    .box b { font-size: 7pt; text-transform: uppercase; color: #0b2545; }
  </style>
</head>
<body>
@foreach (['P', 'L'] as $o)
  <htmlpageheader name="hdr{{ $o }}"><img src="{{ $letterhead[$o]['header'] }}" style="width:100%; display:block;"></htmlpageheader>
  <htmlpagefooter name="ftr{{ $o }}">@include('scm._footer', ['lh' => $letterhead[$o]])</htmlpagefooter>
@endforeach
@php($docs = \App\Services\SCM\ScmDocuments::class)
@foreach ($keys as $key)
  @php($o = in_array($key, $docs::LANDSCAPE, true) ? 'L' : 'P')
  @if (! $loop->first)
    <pagebreak orientation="{{ $o }}" margin-left="0mm" margin-right="0mm" margin-top="{{ $letterhead[$o]['top'] }}mm" margin-bottom="{{ $letterhead[$o]['bottom'] }}mm" margin-header="0mm" margin-footer="0mm" odd-header-name="hdr{{ $o }}" odd-header-value="1" odd-footer-name="ftr{{ $o }}" odd-footer-value="1" />
  @endif
  <div class="{{ $o }}">
    @include('scm._header', ['title' => $docs::TITLES[$key]])
    @if (view()->exists('scm.docs.'.$key))
      @include('scm.docs.'.$key, ['doc' => $vm['documents'][$key], 'signed' => $signed ?? [], 'adviserName' => (string) ($vm['meta']['adviser'] ?? ''), 'signatories' => collect($vm['signatories'] ?? [])->keyBy('role_key')->all()])
    @else
      @include('scm._tables', ['tables' => $tables[$key]])
    @endif
    @include('scm._signatures', ['blocks' => $signatures[$key], 'sigFooter' => $docFooters[$key] ?? null])
  </div>
@endforeach
@php($adj = $vm['adjustments'] ?? [])
@if (($withAdjustments ?? false) && array_filter($adj) !== [])
  <pagebreak orientation="P" margin-left="0mm" margin-right="0mm" margin-top="{{ $letterhead['P']['top'] }}mm" margin-bottom="{{ $letterhead['P']['bottom'] }}mm" margin-header="0mm" margin-footer="0mm" odd-header-name="hdrP" odd-header-value="1" odd-footer-name="ftrP" odd-footer-value="1" />
  <div class="P">
    @include('scm._header', ['title' => 'Adjustments to System Data'])
    @include('scm._adjustments', ['adj' => $adj])
  </div>
@endif
</body>
</html>
