<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8">
<style>
* { box-sizing: border-box; }
body { font-family: Arial, Helvetica, sans-serif; font-size: 6.2pt; color: #000; }
h1 { font-size: 11pt; text-align: center; margin: 0 0 1mm; letter-spacing: 1px; }
.center { text-align: center; }
.meta td { font-size: 7pt; padding: 0.4mm 0; }
table.grid { width: 100%; border-collapse: collapse; }
table.grid th, table.grid td { border: 0.2mm solid #000; padding: 0.7mm 0.9mm; }
table.grid th { font-weight: bold; text-align: center; font-size: 5.6pt; background: #f2f2f2; }
table.grid td.n { text-align: right; white-space: nowrap; }
table.grid td.name { white-space: nowrap; }
tr.section td { font-weight: bold; background: #e8e8e8; }
tr.total td { font-weight: bold; background: #f2f2f2; }
.cert { width: 100%; border-collapse: collapse; margin-top: 3mm; page-break-inside: avoid; }
.cert td { vertical-align: top; border: 0.2mm solid #000; padding: 1.5mm 2mm; font-size: 6.6pt; }
.sig-line { height: 9mm; }
.sig-name { font-weight: bold; font-size: 7pt; text-align: center; border-top: 0.2mm solid #000; padding-top: 0.5mm; }
.sig-desig { text-align: center; font-size: 6pt; }
.sig-img { max-height: 9mm; max-width: 40mm; }
.signed-note { font-size: 5.2pt; color: #333; text-align: center; }
.small { font-size: 6pt; }
.note { margin-top: 2mm; font-size: 6.4pt; }
</style>
</head>
<body>
@php
    $money = fn ($v) => ((float) $v == 0.0) ? '' : number_format((float) $v, 2);
    $mon = fn ($v) => number_format((float) $v, 2);
    $cell = fn ($line, $c) => (float) ($line->amounts->firstWhere('component_id', $c->id)->amount ?? 0);
    $earn = $components->where('kind', 'earning')->values();
    $ded = $components->where('kind', 'deduction')->values();
    $cols = 3 + $earn->count() + 1 + $ded->count() + 1 + 1 + 2;   // # name pos | earnings | gross | deductions | total ded | net | halves
@endphp

<h1>PAYROLL</h1>
<div class="center" style="font-size:7pt">For the period {{ $periodLabel }}</div>
<table class="meta" width="100%"><tr>
    <td>Entity Name : <strong>{{ $entity }}</strong></td>
    <td align="right">Payroll No. : <strong>{{ $period->payroll_no }}</strong></td>
</tr><tr>
    <td>Fund Cluster : <strong>{{ $period->fund_cluster }}</strong></td>
    <td align="right">&nbsp;</td>
</tr></table>
<div class="small" style="margin:1mm 0">We acknowledge receipt of cash shown opposite our name as full compensation for services rendered for the period covered.</div>

<table class="grid">
<thead>
<tr>
    <th rowspan="2" style="width:4mm">Serial No.</th><th rowspan="2" style="width:34mm">Name</th><th rowspan="2" style="width:14mm">Position</th>
    <th colspan="{{ $earn->count() + 1 }}">COMPENSATIONS</th>
    <th colspan="{{ $ded->count() + 1 }}">D E D U C T I O N S</th>
    <th colspan="3">NET PAY</th>
</tr>
<tr>
    @foreach ($earn as $c)<th>{{ $c->label }}</th>@endforeach
    <th>Gross Amount Earned</th>
    @foreach ($ded as $c)<th>{{ $c->label }}</th>@endforeach
    <th>Total Deductions</th>
    <th>Net Amount Due</th><th>1-15</th><th>16-31</th>
</tr>
</thead>
<tbody>
@foreach ($sections as $s)
    <tr class="section"><td colspan="{{ $cols }}">{{ $s['name'] }}</td></tr>
    @foreach ($s['lines'] as $l)
    <tr>
        <td class="n">{{ $l->serial }}</td><td class="name">{{ mb_strtoupper($l->name) }}</td><td>{{ $l->position }}</td>
        @foreach ($earn as $c)<td class="n">{{ $mon($cell($l, $c)) }}</td>@endforeach
        <td class="n">{{ $mon($l->gross) }}</td>
        @foreach ($ded as $c)<td class="n">{{ $money($cell($l, $c)) }}</td>@endforeach
        <td class="n">{{ $mon($l->total_deductions) }}</td>
        <td class="n"><strong>{{ $mon($l->net) }}</strong></td><td class="n">{{ $mon($l->first_half) }}</td><td class="n">{{ $mon($l->second_half) }}</td>
    </tr>
    @endforeach
@endforeach
<tr class="total">
    <td></td><td>GRAND TOTAL</td><td></td>
    @foreach ($earn as $c)<td class="n">{{ $mon($totals['by'][$c->id]) }}</td>@endforeach
    <td class="n">{{ $mon($totals['gross']) }}</td>
    @foreach ($ded as $c)<td class="n">{{ $money($totals['by'][$c->id]) }}</td>@endforeach
    <td class="n">{{ $mon($totals['ded']) }}</td>
    <td class="n">{{ $mon($totals['net']) }}</td><td class="n">{{ $mon($totals['first']) }}</td><td class="n">{{ $mon($totals['second']) }}</td>
</tr>
</tbody>
</table>

@php
    $block = function ($code) use ($sigs, $mode) {
        $s = $sigs[$code] ?? null;
        return $s;
    };
@endphp

<table class="cert">
<tr>
    <td width="40%">
        <strong>A</strong> &nbsp;CERTIFIED: Services duly rendered as stated.
        <table width="100%" style="margin-top:1mm"><tr>
            @foreach (['A1', 'A2'] as $code)
            @php $s = $sigs[$code] ?? null; @endphp
            <td width="50%" style="border:0">
                <div class="sig-line">@if ($s && $s['signed'] && $s['image'])<img class="sig-img" src="{{ $s['image'] }}">@endif</div>
                <div class="sig-name">{{ $s['name'] ?? '' }}</div>
                <div class="sig-desig">{{ $s['designation'] ?? '' }}</div>
                @if ($s && $s['signed'])<div class="signed-note">Digitally signed {{ $s['signed_at'] }}</div>@endif
            </td>
            @endforeach
        </tr></table>
    </td>
    <td width="30%">
        <strong>C</strong> &nbsp;APPROVED FOR PAYMENT:
        @php $s = $sigs['C'] ?? null; @endphp
        <div class="sig-line">@if ($s && $s['signed'] && $s['image'])<img class="sig-img" src="{{ $s['image'] }}">@endif</div>
        <div class="sig-name">{{ $s['name'] ?? '' }}</div>
        <div class="sig-desig">{{ $s['designation'] ?? '' }}</div>
        @if ($s && $s['signed'])<div class="signed-note">Digitally signed {{ $s['signed_at'] }}</div>@endif
    </td>
    <td width="30%" rowspan="2">
        <strong>E</strong><br>
        ORS/BURS No. : {{ $period->ors_burs_no ?: '__________________________' }}<br>
        Date : {{ $period->ors_date?->format('F j, Y') ?: '______________________________' }}<br><br>
        JEV No. : {{ $period->jev_no ?: '__________________________________' }}<br>
        Date : {{ $period->jev_date?->format('F j, Y') ?: '______________________________' }}
        @if ($qr)
        <div style="margin-top:2mm"><img src="data:image/svg+xml;base64,{{ $qr }}" style="width:16mm;height:16mm"><div class="signed-note" style="text-align:left">Scan to verify the digital signatures<br>{{ $verifyUrl }}</div></div>
        @endif
    </td>
</tr>
<tr>
    <td>
        <strong>B</strong> &nbsp;CERTIFIED: Supporting documents complete and proper; and cash available in the amount of &nbsp;<strong>P {{ $mon($totals['net']) }}</strong>
        <div class="small">{{ $words }}</div>
        @php $s = $sigs['B'] ?? null; @endphp
        <div class="sig-line">@if ($s && $s['signed'] && $s['image'])<img class="sig-img" src="{{ $s['image'] }}">@endif</div>
        <div class="sig-name">{{ $s['name'] ?? '' }}</div>
        <div class="sig-desig">{{ $s['designation'] ?? '' }}</div>
        @if ($s && $s['signed'])<div class="signed-note">Digitally signed {{ $s['signed_at'] }}</div>@endif
    </td>
    <td>
        <strong>D</strong> &nbsp;CERTIFIED: Each employee whose name appears on the payroll has been paid the amount as indicated opposite his/her name.
        @php $s = $sigs['D'] ?? null; @endphp
        <div class="sig-line">@if ($s && $s['signed'] && $s['image'])<img class="sig-img" src="{{ $s['image'] }}">@endif</div>
        <div class="sig-name">{{ $s['name'] ?? '' }}</div>
        <div class="sig-desig">{{ $s['designation'] ?? '' }}</div>
        @if ($s && $s['signed'])<div class="signed-note">Digitally signed {{ $s['signed_at'] }}</div>@endif
    </td>
</tr>
</table>

<div class="note"><strong>Note:</strong><br>PERA and LAWOP computation shall be based on previous month's attendance.</div>
</body>
</html>
