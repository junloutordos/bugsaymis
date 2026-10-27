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

  @if(! empty($revisionChanges))
    <table class="wat-table" style="margin-top:4mm">
      <thead>
        <tr><th colspan="5" style="text-align:left">Changes in this revision (accepted reschedules)</th></tr>
        <tr><th>Subject</th><th>Assessment</th><th>Teacher</th><th>From → To</th><th>Reason</th></tr>
      </thead>
      <tbody>
        @foreach($revisionChanges as $change)
          <tr>
            <td>{{ $change['subject'] }}</td>
            <td>{{ $change['title'] }}</td>
            <td>{{ $change['teacher'] }}</td>
            <td>{{ $change['from'] }} → {{ $change['to'] }}</td>
            <td>{{ $change['reason'] }}</td>
          </tr>
        @endforeach
      </tbody>
    </table>
  @endif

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
            @include('partials.signature.signed-image', [
                'image'     => $sig['uri'] ?? null,
                'signed'    => (bool) $sig,
                'signedAt'  => $sig['signed_at'] ?? null,
                'boxHeight' => '11mm',
                'imgHeight' => '10mm',
                'imgWidth'  => '30mm',
            ])
          </div>
          <div class="wat-signatory-name"><b>{{ $sig['name'] ?? $fallbackName }}</b></div>
          <div class="wat-signatory-position">{{ $position }}@if(! empty($sig['on_behalf_of_name'])) — for {{ $sig['on_behalf_of_name'] }}@endif</div>
        </td>
      @endforeach
    </tr>
  </table>

  @if(! empty($wat['review']) && ! empty($sigs))
    @include('partials.signature.verify-footer', [
        'footer'    => app(\App\Services\DigitalSignatureService::class)->documentFooter(\App\Models\ClassRecord\WatReview::class, $wat['review']->id),
        'reference' => 'Weekly Assessment Tracker',
    ])
  @endif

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
