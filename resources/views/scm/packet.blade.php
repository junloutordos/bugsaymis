<!doctype html>
<html>
<head>
  <meta charset="utf-8">
  <style>
    body { font-family: Arial, Helvetica, sans-serif; font-size: 8pt; color: #000; }
    .header { text-align: center; }
    .header .system { font-size: 10pt; font-weight: bold; text-transform: uppercase; }
    .header .campus { font-size: 8pt; margin-top: 1mm; }
    .title { text-align: center; font-size: 11pt; font-weight: bold; text-transform: uppercase; margin: 3mm 0 1mm; }
    .sub { text-align: center; font-size: 8.5pt; text-transform: uppercase; }
    table.grid { width: 100%; border-collapse: collapse; margin-top: 3mm; }
    table.grid th, table.grid td { border: 0.4pt solid #333; padding: 1mm 1.5mm; font-size: 7.5pt; vertical-align: top; }
    table.grid th { background: #e5e7eb; font-weight: bold; text-transform: uppercase; font-size: 7pt; }
    table.grid tr.heading td { background: #f3f4f6; font-weight: bold; text-transform: uppercase; }
    table.grid.dense th, table.grid.dense td { padding: 0.4mm 0.2mm; font-size: 5.5pt; }
    .l { text-align: left; } .r { text-align: right; } .c { text-align: center; }
    .tbl-title { font-weight: bold; margin-top: 4mm; font-size: 8.5pt; }
    .notes { font-size: 7pt; color: #374151; margin-top: 1.5mm; }
    table.sig { width: 100%; margin-top: 8mm; page-break-inside: avoid; }
    table.sig td { vertical-align: top; padding: 0 3mm; }
    .sigline { border-top: 0.5pt solid #000; margin-top: 9mm; padding-top: 0.8mm; font-weight: bold; text-transform: uppercase; font-size: 8pt; }
    .sigrole { font-size: 7.5pt; color: #374151; }
    .siglbl { font-size: 7.5pt; margin-top: 3mm; font-weight: bold; }
    .box { border: 0.4pt solid #333; padding: 1.5mm 2mm; margin-top: 1.5mm; font-size: 7.5pt; }
    .box b { font-size: 7pt; text-transform: uppercase; }
  </style>
</head>
<body>
@php($docs = \App\Services\SCM\ScmDocuments::class)
@foreach ($keys as $key)
  @if (! $loop->first)
    <pagebreak orientation="{{ in_array($key, $docs::LANDSCAPE, true) ? 'L' : 'P' }}" />
  @endif
  @include('scm._header', ['title' => $docs::TITLES[$key]])
  @if (view()->exists('scm.docs.'.$key))
    @include('scm.docs.'.$key, ['doc' => $vm['documents'][$key]])
  @else
    @include('scm._tables', ['tables' => $tables[$key]])
  @endif
  @include('scm._signatures', ['blocks' => $signatures[$key]])
@endforeach
</body>
</html>
