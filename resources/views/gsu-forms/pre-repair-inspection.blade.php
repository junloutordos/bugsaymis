@php
    use App\Support\GsuFormUi as U;
    $isBuilding  = $inspection->asset_type === 'building_facility';
    $isEquipment = $inspection->asset_type === 'equipment_machinery';
    $materials = array_values($inspection->material_items ?? []);
    $labor     = array_values($inspection->labor_items ?? []);
    $matRows   = max(6, count($materials));
    $labRows   = max(3, count($labor));
@endphp
<!doctype html>
<html>
<head>
  <meta charset="utf-8">
  @include('gsu-forms._style')
  <style>
    body { font-size: 9pt; }
    .grid { width: 100%; border: .8pt solid #000; }
    .grid th { border: .6pt solid #000; font-weight: normal; font-size: 8.5pt; padding: 2pt 3pt; text-align: center; }
    .grid td { border-left: .6pt solid #000; border-right: .6pt solid #000; padding: 1pt 3pt; font-size: 9pt; height: 13pt; vertical-align: middle; }
    .grid tr.last td { border-bottom: .6pt solid #000; }
    .num { text-align: right; }
    .tot td { border: none; border-top: .6pt solid #000; border-bottom: .6pt solid #000; height: 14pt; }
    .box td { padding: 3pt 6pt; vertical-align: top; }
  </style>
</head>
<body>

  <div class="org" style="font-weight:normal;">PHILIPPINE SCIENCE HIGH SCHOOL SYSTEM</div>
  <div class="campus"><span style="font-weight:normal;">Campus/Office:</span> <span style="border-bottom:.6pt solid #000;padding:0 36pt;">CARAGA REGION</span></div>
  <div class="title" style="margin-top:6pt;font-size:10.5pt;letter-spacing:.4pt;font-weight:normal;">PRE-REPAIR INSPECTION REPORT</div>

  <table class="w100" style="margin-top:6pt;">
    <tr>
      <td>I. Reported/Verified by: Equipment Ownership/Supplier Officer/PPF Head</td>
      <td style="width:42%;"><table class="w100"><tr><td style="width:50pt;">Reference:</td><td class="rule">WR-{{ $workRequest->id }}</td></tr></table></td>
    </tr>
  </table>

  {{-- Reported box --}}
  <table class="w100 box" style="margin-top:3pt;">
    <tr>
      <td style="width:32%;border:.8pt solid #000;">
        <table class="w100"><tr><td style="width:16pt;">{!! U::box($isBuilding) !!}</td><td style="font-size:9pt;">BUILDING /<br>FACILITIES</td></tr></table>
        <div style="margin-top:6pt;">Building/ Facility<br>&nbsp;&nbsp;Description:</div>
        <div class="rule" style="margin-top:4pt;min-height:12pt;">{{ $isBuilding ? $inspection->building_facility : '' }}</div>
        <div style="margin-top:8pt;">Location of Defect:</div>
        <div class="rule" style="margin-top:4pt;min-height:12pt;">{{ $isBuilding ? $inspection->location_of_defect : '' }}</div>
        <div class="rule" style="margin-top:6pt;min-height:12pt;">&nbsp;</div>
      </td>
      <td style="border:.8pt solid #000;border-left:none;">
        <table class="w100"><tr><td style="width:16pt;">{!! U::box($isEquipment) !!}</td><td style="font-size:9pt;">EQUIPMENT / MACHINERY</td></tr></table>
        <table class="w100" style="margin-top:6pt;">
          <tr>
            <td style="width:64pt;">Property No.:</td><td class="rule" style="width:36%;">{{ $inspection->property_no }}</td>
            <td style="width:8pt;"></td>
            <td style="width:42pt;">Location:</td><td class="rule">{{ $inspection->location }}</td>
          </tr>
        </table>
        <table class="w100" style="margin-top:5pt;"><tr><td style="width:64pt;">Description:</td><td class="rule">{{ $inspection->description }}</td></tr></table>
        <table class="w100" style="margin-top:5pt;"><tr><td style="width:64pt;">Serial No.</td><td class="rule">{{ $inspection->serial_no }}</td></tr></table>
        <table class="w100" style="margin-top:5pt;">
          <tr>
            <td style="width:84pt;white-space:nowrap;">Date of Purchase:</td><td class="rule" style="width:26%;">{{ U::date($inspection->date_of_purchase) }}</td>
            <td style="width:8pt;"></td>
            <td style="width:74pt;white-space:nowrap;">Purchase Cost:</td><td class="rule">{{ $inspection->purchase_cost !== null ? 'Php ' . U::money($inspection->purchase_cost) : '' }}</td>
          </tr>
        </table>
        <table class="w100" style="margin-top:10pt;">
          <tr>
            <td style="width:50%;">{!! U::box($inspection->warranty_status === 'with_warranty') !!} With Warranty</td>
            <td>{!! U::box($inspection->warranty_status === 'without_warranty') !!} Without Warranty</td>
          </tr>
        </table>
      </td>
    </tr>
  </table>

  <div style="margin-top:6pt;text-align:center;">
    <div style="width:46%;margin:0 auto;border-bottom:.6pt solid #000;height:18pt;">&nbsp;</div>
    <div style="font-size:8.5pt;margin-top:1pt;">Property Officer/PPF Head</div>
  </div>

  {{-- II --}}
  <div style="margin-top:6pt;border-top:.6pt solid #000;border-bottom:1.4pt solid #000;text-align:center;padding:1pt 0;">II. Inspector's Findings and Recommendations</div>

  <table class="w100" style="margin-top:8pt;">
    <tr><td style="width:78pt;">Nature of Defect:</td><td class="rule">{{ $inspection->nature_of_defect }}</td></tr>
    <tr><td style="width:78pt;padding-top:5pt;">Cause of Defect:</td><td class="rule" style="padding-top:5pt;">{{ $inspection->cause_of_defect }}</td></tr>
    <tr><td style="width:78pt;padding-top:8pt;vertical-align:top;">Recommendations:</td><td class="rule" style="padding-top:8pt;">{{ $inspection->recommendations }}</td></tr>
  </table>

  {{-- A. Materials --}}
  <div style="margin-top:9pt;">A. Estimated Cost of Repair Materials:</div>
  <table class="grid" style="margin-top:2pt;">
    <tr>
      <th style="width:6%;">No.</th><th>Item Description/Material</th><th style="width:9%;">Qty</th><th style="width:15%;">Unit Cost</th><th style="width:15%;">Total</th>
    </tr>
    @for($i = 0; $i < $matRows; $i++)
      @php $m = $materials[$i] ?? null; @endphp
      <tr @if($i === $matRows - 1) class="last" @endif>
        <td style="text-align:center;">{{ $m ? $i + 1 : '' }}</td>
        <td>{{ $m['item_description'] ?? '' }}</td>
        <td class="num">{{ $m ? rtrim(rtrim(number_format((float) ($m['qty'] ?? 0), 2), '0'), '.') : '' }}</td>
        <td class="num">{{ $m ? U::money($m['unit_cost'] ?? 0) : '' }}</td>
        <td class="num">{{ $m ? U::money($m['total'] ?? ((float) ($m['qty'] ?? 0) * (float) ($m['unit_cost'] ?? 0))) : '' }}</td>
      </tr>
    @endfor
    <tr class="tot">
      <td colspan="4" style="text-align:center;">Total Estimated Cost - MATERIALS</td>
      <td>Php <span style="float:right;">{{ U::money($inspection->total_material_cost) }}</span></td>
    </tr>
  </table>

  {{-- B. Labor --}}
  <div style="margin-top:8pt;">B. Estimated Labor Cost :</div>
  <table class="grid" style="margin-top:2pt;">
    <tr>
      <th style="width:6%;">No.</th><th>Work Description / Scope of Work</th><th style="width:15%;">No. of Man-days</th><th style="width:14%;">Labor Rate</th><th style="width:15%;">Total</th>
    </tr>
    @for($i = 0; $i < $labRows; $i++)
      @php $l = $labor[$i] ?? null; @endphp
      <tr @if($i === $labRows - 1) class="last" @endif>
        <td style="text-align:center;">{{ $l ? $i + 1 : '' }}</td>
        <td>{{ $l['work_description'] ?? '' }}</td>
        <td class="num">{{ $l ? rtrim(rtrim(number_format((float) ($l['man_days'] ?? 0), 2), '0'), '.') : '' }}</td>
        <td class="num">{{ $l ? U::money($l['labor_rate'] ?? 0) : '' }}</td>
        <td class="num">{{ $l ? U::money($l['total'] ?? ((float) ($l['man_days'] ?? 0) * (float) ($l['labor_rate'] ?? 0))) : '' }}</td>
      </tr>
    @endfor
    <tr class="tot">
      <td colspan="4" style="text-align:center;">Total Estimated Cost - LABOR</td>
      <td>Php <span style="float:right;">{{ U::money($inspection->total_labor_cost) }}</span></td>
    </tr>
  </table>

  <table class="w100" style="margin-top:8pt;">
    <tr>
      <td style="padding-left:22pt;">C. Estimated Indirect Cost (Profit, Taxes, etc.)</td>
      <td style="width:15%;">Php <span style="float:right;">{{ U::money($inspection->indirect_cost) }}</span></td>
    </tr>
  </table>
  <table class="w100" style="margin-top:8pt;border-top:.6pt solid #000;border-bottom:.6pt solid #000;">
    <tr>
      <td style="padding:2pt 0 2pt 4pt;">TOTAL ESTIMATED REPAIR COST</td>
      <td style="width:15%;padding:2pt 0;">Php <span style="float:right;">{{ U::money($inspection->total_estimated_repair_cost) }}</span></td>
    </tr>
  </table>

  {{-- Signatories --}}
  <table class="w100" style="margin-top:8pt;">
    <tr>
      <td style="width:50%;padding-left:6pt;">Inspected by:</td>
      <td style="padding-left:20pt;">Noted by:</td>
    </tr>
    <tr>
      <td style="padding:0 50pt 0 6pt;">
        @include('gsu-forms._sig', ['signer' => $inspectorSig, 'h' => 26])
        <div class="rule name" style="padding:0 0 1pt;text-align:left;">{!! $inspectorSig['name'] ? e($inspectorSig['name']) : '&nbsp;' !!}</div>
        <div class="cap">PPF Maintenance Personnel / Inspector</div>
        <table class="w100" style="margin-top:2pt;"><tr><td class="cap" style="padding:0;width:30pt;">Date :</td><td class="rule" style="font-size:9pt;">{{ U::date($inspection->inspected_at) }}</td></tr></table>
      </td>
      <td style="padding:0 40pt 0 20pt;">
        @include('gsu-forms._sig', ['signer' => $notedSig, 'h' => 26])
        <div class="rule name" style="padding:0 0 1pt;text-align:left;">{!! $notedSig['name'] ? e($notedSig['name']) : '&nbsp;' !!}</div>
        <div class="cap">PPF Head</div>
        <table class="w100" style="margin-top:2pt;"><tr><td class="cap" style="padding:0;width:30pt;">Date:</td><td class="rule" style="font-size:9pt;">{{ U::date($inspection->noted_at) }}</td></tr></table>
      </td>
    </tr>
  </table>

  <div class="code" style="margin-top:4pt;font-weight:normal;">PSHS-00-F-GSM-14-Ver02-Rev1-12/31/21</div>

</body>
</html>
