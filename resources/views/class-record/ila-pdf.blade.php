<!doctype html>
<html>
<head>
  <meta charset="utf-8">
  <style>
@include('class-record.partials.ila-pdf-styles')
  </style>
</head>
<body>

<div class="page-body">

  @include('class-record.partials.ila-pdf-heading')

  @if($chunks->isEmpty())
    <p style="color:#94a3b8; font-style:italic; margin-top:4mm;">No ILA dates recorded for this quarter.</p>
  @else
    @foreach($chunks as $chunkIdx => $chunk)
      @php $isLast = $chunkIdx === $chunks->count() - 1; @endphp
      @include('class-record.partials.ila-pdf-table-block')
    @endforeach
  @endif

  @if($activities->isNotEmpty())
    @php $perColumn = (int) max(1, ceil($activities->count() / 2)); @endphp
    <p class="ila-block-title">Activity Details</p>
    <table class="ila-activities">
      <tr>
        @foreach($activities->chunk($perColumn) as $activityChunk)
          <td class="ila-activities-col">
            <table class="ila-activities-table">
              <tr><th width="22%">Date</th><th>Activity</th></tr>
              @foreach($activityChunk as $activity)
                <tr><td>{{ $activity['date']->format('M j, Y') }}</td><td>{{ $activity['title'] }}</td></tr>
              @endforeach
            </table>
          </td>
        @endforeach
      </tr>
    </table>
  @endif

  @include('class-record.partials.ila-pdf-signatories')

</div>
</body>
</html>
