<!doctype html>
<html>
<head>
  <meta charset="utf-8">
  <style>
@include('class-record.partials.wat-pdf-styles')
  </style>
</head>
<body>

<div class="page-body">

  @include('class-record.partials.wat-pdf-heading')

  <table class="wat-table">
    <thead>
@include('class-record.partials.wat-pdf-thead-row')
    </thead>
    <tbody>
      @foreach($wat['days'] as $day)
        @foreach($day['chunks'] as $chunkIdx => $chunk)
          @if($chunk['items']->isEmpty())
            <tr class="wat-chunk-start">
              <td width="10%" class="wat-day">{{ $chunk['label'] }}</td>
              <td colspan="7" class="wat-empty">No assessments scheduled</td>
            </tr>
          @else
            @foreach($chunk['items'] as $idx => $item)
              <tr @if($idx === 0 && $chunkIdx === 0) class="wat-chunk-start" @endif>
                @if($idx === 0)
                  <td width="10%" class="wat-day" rowspan="{{ count($chunk['items']) }}">{{ $chunk['label'] }}</td>
                @endif
@include('class-record.partials.wat-pdf-item-cells')
              </tr>
            @endforeach
          @endif
        @endforeach
      @endforeach
    </tbody>
  </table>

  @php($sigs = $signatures ?? [])
  <table class="wat-signatories">
    <tr>
      @foreach([
        ['Consolidated by:', 'wat_coordinator_review', $coordinatorName ?? '', 'Homeroom Coordinator'],
        ['Reviewed by:', 'wat_acidaa_review', $acidaaName ?? '', 'Assistant CID Chief for Academic Affairs'],
        ['Approved by:', 'wat_cid_approval', $cidChiefName ?? '', 'CID Chief'],
      ] as [$caption, $stage, $fallbackName, $position])
        @php($sig = $sigs[$stage] ?? null)
        <td class="wat-signatory">
          <div class="wat-signatory-caption">{{ $caption }}</div>
          <div class="wat-signature-line">
            @if($sig && $sig['uri'])
              <img src="{{ $sig['uri'] }}" style="max-height:10mm; max-width:48mm;">
            @else
              &nbsp;
            @endif
          </div>
          <div class="wat-signatory-name"><b>{{ $sig['name'] ?? $fallbackName }}</b></div>
          <div class="wat-signatory-position">{{ $position }}</div>
          @if($sig)
            <table class="wat-esig"><tr>
              <td style="width:11mm; vertical-align:top;">
                <img src="data:image/svg+xml;base64,{{ base64_encode(app(\App\Services\DigitalSignatureService::class)->generateQrSvg($sig['token'], 60)) }}" style="width:10mm; height:10mm;">
              </td>
              <td style="vertical-align:top;">
                <div class="wat-esig-title">Digitally signed</div>
                <div class="wat-esig-meta">{{ \Carbon\Carbon::parse($sig['signed_at'])->timezone('Asia/Manila')->format('M j, Y g:i A') }}</div>
                <div class="wat-esig-meta">Scan to verify</div>
              </td>
            </tr></table>
          @endif
        </td>
      @endforeach
    </tr>
  </table>

  @if(! empty($wat['review']) && $wat['review']->status === 'reviewed')
    <p class="wat-reviewed">
      Reviewed (legacy, unsigned) by {{ $wat['review']->reviewedBy?->name }} on
      {{ \Carbon\Carbon::parse($wat['review']->reviewed_at)->format('F j, Y') }}
      @if($wat['review']->remarks) — &ldquo;{{ $wat['review']->remarks }}&rdquo; @endif
    </p>
  @endif

</div>
</body>
</html>
