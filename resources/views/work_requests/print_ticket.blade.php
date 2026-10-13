<!doctype html>
<html>
<head>
  <meta charset="utf-8">
  <title>Work Request #{{ $workRequest->id }}</title>
  <style>
    body { font-family: Arial, Helvetica, sans-serif; color: #111; }
    .container { width: 800px; margin: 0 auto; }
    .header { text-align: center; margin-bottom: 12px }
    .section { margin-bottom: 10px; }
    .label { font-weight: 700; }
    table { width: 100%; border-collapse: collapse; }
    td, th { padding: 6px; vertical-align: top; }
    .box { border: 1px solid #333; padding: 8px; min-height: 36px }
    .sign { height: 60px; }
    .small { font-size: 12px; }
    .two-cols { display:flex; gap:16px }
    .col { flex:1 }
    .right { text-align:right }
    .sig-img { max-height:55px; max-width:170px; object-fit:contain; display:block; margin:4px auto; }
  </style>
</head>
<body onload="window.print()">
  <div class="container">
    <div class="header">
      <h2>PHILIPPINE SCIENCE HIGH SCHOOL SYSTEM</h2>
      <h3>WORK REQUEST FORM</h3>
    </div>

    <div class="section">
      <table>
        <tr>
          <td style="width:25%" class="label">Issue</td>
          <td class="box">{{ $workRequest->issue ?? '—' }}</td>
        </tr>
        <tr>
          <td class="label">Where</td>
          <td class="box">{{ optional($workRequest->division)->name ?? '—' }} {{ optional($workRequest->office)->name ? ' / ' . optional($workRequest->office)->name : '' }}</td>
        </tr>
        <tr>
          <td class="label">Purpose / Description</td>
          <td class="box">{{ $workRequest->description ?? '—' }}</td>
        </tr>
      </table>
    </div>

    <div class="two-cols section small">
      <div class="col">
        <div><strong>Requested by:</strong></div>
        @if(isset($sigs['submission']['uri']))
          <img src="{{ $sigs['submission']['uri'] }}" alt="requestor signature" class="sig-img" />
        @endif
        <div class="box">{{ optional($workRequest->requester)->name ?? '—' }}</div>
        @if(isset($sigs['submission']))
          @include('partials.signature.stamp', ['signedAt' => $sigs['submission']['signed_at']])
        @endif
        <div style="margin-top:8px">Signature Over Printed Name</div>
      </div>
      <div class="col">
        <div><strong>Date of Request</strong></div>
        <div class="box">{{ $workRequest->created_at ? $workRequest->created_at->format('F j, Y') : '—' }}</div>
      </div>
      <div class="col">
        <div><strong>Expected Completion Date</strong></div>
        <div class="box">{{ $workRequest->expected_completion_date ? \Carbon\Carbon::parse($workRequest->expected_completion_date)->format('F j, Y') : '—' }}</div>
      </div>
    </div>

    <div class="section">
      <table>
        <tr>
          <td class="label" style="width:30%">Pre-Repair Inspection</td>
          <td class="box">
            @if($inspection)
              {{ ucfirst($inspection->status) }}
              @if($inspection->inspector)
                - Inspected by {{ $inspection->inspector->name }}
              @endif
              @if($inspection->inspected_at)
                on {{ $inspection->inspected_at->format('F j, Y') }}
              @endif
            @else
              {{ $workRequest->requires_pre_repair_inspection ? 'Required - pending' : 'Not required / legacy request' }}
            @endif
          </td>
        </tr>
        @if($inspection)
        <tr>
          <td class="label">Inspector Findings</td>
          <td class="box">
            <strong>Nature of Defect:</strong> {{ $inspection->nature_of_defect ?? '—' }}<br>
            <strong>Cause of Defect:</strong> {{ $inspection->cause_of_defect ?? '—' }}<br>
            <strong>Recommendations:</strong> {{ $inspection->recommendations ?? '—' }}
          </td>
        </tr>
        @endif
        <tr>
          <td class="label" style="width:30%">Assigned Personnel</td>
          <td class="box">{{ optional($workRequest->assignedUser)->name ?? '—' }}</td>
        </tr>
        <tr>
          <td class="label">Acted By (Completed by)</td>
          <td class="box">{{ optional($workRequest->actedBy)->name ?? '—' }}</td>
        </tr>
        <tr>
          <td class="label">Action Taken</td>
          <td class="box">{{ $workRequest->action_taken ?? '—' }}</td>
        </tr>
        <tr>
          <td class="label">Date Completed</td>
          <td class="box">{{ $workRequest->date_completed ? \Carbon\Carbon::parse($workRequest->date_completed)->format('F j, Y') : '—' }}</td>
        </tr>
      </table>
    </div>

    <div class="section">
      <div class="label">Item C - To be filled-up and signed by FAD/PPF Representative/Inspector</div>
      <table>
        <tr>
          <td class="label" style="width:20%">Acted by</td>
          <td class="box">{{ optional($workRequest->actedBy)->name ?? optional($workRequest->assignedUser)->name ?? '—' }}</td>
          <td class="label" style="width:20%">Inspected by</td>
          <td class="box">{{ optional($inspection?->inspector)->name ?? '—' }}</td>
        </tr>
        <tr>
          <td class="label">Remarks</td>
          <td class="box" colspan="3">
            @if(in_array($workRequest->status, ['Completed', 'Rated']))
              Tasks successfully completed and functional/working.
            @elseif($inspection && str_contains(strtolower($inspection->recommendations ?? ''), 'replace'))
              Task may require replacement or further action based on inspection recommendation.
            @elseif($inspection)
              {{ $inspection->recommendations ?? '—' }}
            @else
              —
            @endif
          </td>
        </tr>
      </table>
    </div>

    <div class="two-cols section">
      <div class="col">
        <div class="label">FAD Chief</div>
        @if(isset($sigs['fad_approval']['uri']))
          <img src="{{ $sigs['fad_approval']['uri'] }}" alt="FAD signature" class="sig-img" />
        @endif
        <div class="box sign">&nbsp;</div>
        @if(isset($sigs['fad_approval']))
          @include('partials.signature.stamp', ['signedAt' => $sigs['fad_approval']['signed_at'], 'name' => $sigs['fad_approval']['name']])
        @endif
        <div class="small">Signature / Date</div>
      </div>
      <div class="col right">
        <div class="label">Approved</div>
        <div style="margin-top:12px">Status: <strong>{{ $workRequest->status }}</strong></div>
      </div>
    </div>

    <div style="margin-top:18px; font-size:11px; color:#444">Form generated by Atlas - {{ now()->toDateTimeString() }}</div>

    {{-- ── QR Verify Section ──────────────────────────────── --}}
    @if(!empty($qrSvg))
      @include('partials.signature.verify-footer', [
          'footer' => ['qr' => $qrSvg, 'url' => $verifyUrl, 'count' => count($sigs ?? [])],
      ])
    @endif
  </div>
</body>
</html>
