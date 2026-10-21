@php
    $dateCount = $chunk->count();
    $numColPct = 4;
    $nameColPct = 18;
    $totalColPct = $isLast ? 8 : 0;
    $dateColPct = max(2, (100 - $numColPct - $nameColPct - ($totalColPct * 2)) / max($dateCount, 1));
@endphp

<div class="ila-block @if($chunkIdx > 0) ila-block-break @endif">
  @if($chunkIdx > 0)
    <p class="ila-block-title">Independent Learning Activity Summary (continued) — Dates {{ $chunk->first()->date->format('M j') }}&ndash;{{ $chunk->last()->date->format('M j') }}</p>
  @endif

  <table class="ila-table">
    <thead>
      <tr>
        <th width="{{ $numColPct }}%">#</th>
        <th width="{{ $nameColPct }}%" class="ila-th-name">Student</th>
        @foreach($chunk as $date)
          <th width="{{ $dateColPct }}%" title="{{ $date->assessment?->title ?: ($date->title ?: 'Independent Learning Activity') }}">{{ $date->date->format('n/j') }}</th>
        @endforeach
        @if($isLast)
          <th width="{{ $totalColPct }}%" class="ila-th-total-c">Total C</th>
          <th width="{{ $totalColPct }}%" class="ila-th-total-nc">Total NC</th>
        @endif
      </tr>
    </thead>
    <tbody>
      @foreach($students as $idx => $student)
        <tr>
          <td class="ila-td-num">{{ $idx + 1 }}</td>
          <td class="ila-td-name">{{ $student->full_name }}</td>
          @foreach($chunk as $date)
            @php $status = $recordsMap->get("{$student->id}_{$date->id}"); @endphp
            <td>
              @if($status === 'compliant')
                <span class="ila-mark-c">C</span>
              @elseif($status === 'non_compliant')
                <span class="ila-mark-nc">NC</span>
              @else
                <span class="ila-mark-none">&mdash;</span>
              @endif
            </td>
          @endforeach
          @if($isLast)
            <td class="ila-td-total-c">{{ $totals[$student->id]['compliant'] ?? 0 }}</td>
            <td class="ila-td-total-nc">{{ $totals[$student->id]['non_compliant'] ?? 0 }}</td>
          @endif
        </tr>
      @endforeach
    </tbody>
  </table>
</div>
