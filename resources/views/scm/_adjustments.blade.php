@php
  $labels = \App\Services\SCM\ScmOverrideService::CATEGORY_LABELS;
  $att = $adj['attendance'] ?? [];
  $cases = $adj['cases'] ?? [];
  $prof = $adj['profile'] ?? [];
  $reasons = $adj['reasons'] ?? [];
@endphp
<div class="notes">These values were entered manually by the adviser or an authorised reviewer. The system-computed value is shown beside each adjusted value.</div>
@if ($att !== [])
  <div class="tbl-title">Attendance counts</div>
  <table class="grid">
    <tr><th class="l">Student</th><th class="l">Month</th><th class="l">Item</th><th class="c">System</th><th class="c">Adjusted</th><th class="l">Reason</th></tr>
    @foreach ($att as $a)
      <tr class="{{ $loop->even ? 'alt' : '' }}">
        <td class="l">{{ $a['name'] }}</td>
        <td class="l">{{ \App\Services\SCM\ScmOverrideService::monthLabel($a['month']) }}</td>
        <td class="l">{{ $labels[$a['category']] ?? $a['category'] }}</td>
        <td class="c">{{ $a['system'] }}</td>
        <td class="c"><b>{{ $a['value'] }}</b></td>
        <td class="l">{{ $a['reason'] }}</td>
      </tr>
    @endforeach
  </table>
@endif
@if ($cases !== [])
  <div class="tbl-title">Manually recorded discipline cases</div>
  <table class="grid">
    <tr><th class="l">Student</th><th class="l">Date</th><th class="l">Offense</th><th class="l">Status</th><th class="l">Action taken</th><th class="l">Reason</th></tr>
    @foreach ($cases as $c)
      <tr class="{{ $loop->even ? 'alt' : '' }}">
        <td class="l">{{ $c['name'] }}</td>
        <td class="l">{{ \Carbon\Carbon::parse($c['date'])->format('F j, Y') }}</td>
        <td class="l">{{ $c['offense'] }}</td>
        <td class="l">{{ ucfirst(str_replace('_', ' ', $c['status'])) }}</td>
        <td class="l">{{ $c['sanction'] }}</td>
        <td class="l">{{ $c['reason'] }}</td>
      </tr>
    @endforeach
  </table>
@endif
@if ($prof !== [])
  <div class="tbl-title">Scholar category</div>
  <table class="grid">
    <tr><th class="l">Student</th><th class="c">System</th><th class="c">Adjusted</th><th class="l">Reason</th></tr>
    @foreach ($prof as $p)
      <tr class="{{ $loop->even ? 'alt' : '' }}">
        <td class="l">{{ $p['name'] }}</td><td class="c">{{ $p['system'] }}</td><td class="c"><b>{{ $p['value'] }}</b></td><td class="l">{{ $p['reason'] }}</td>
      </tr>
    @endforeach
  </table>
@endif
@if ($reasons !== [])
  <div class="tbl-title">Underlying reasons (manual lists replace the system list)</div>
  <table class="grid">
    <tr><th class="l">Table</th><th class="c">System responses</th><th class="l">Manual list</th><th class="l">Reason for manual list</th></tr>
    @foreach ($reasons as $r)
      <tr class="{{ $loop->even ? 'alt' : '' }}">
        <td class="l">{{ \App\Services\SCM\ScmOverrideService::REASON_LABELS[$r['kind']] ?? $r['kind'] }}</td>
        <td class="c">{{ $r['system_total'] }}</td>
        <td class="l">{{ collect($r['rows'])->map(fn ($x) => $x['reason'].' ('.$x['count'].')')->implode('; ') }}</td>
        <td class="l">{{ $r['reason'] }}</td>
      </tr>
    @endforeach
  </table>
@endif
