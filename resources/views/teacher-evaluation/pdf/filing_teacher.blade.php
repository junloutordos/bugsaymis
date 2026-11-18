<div class="teacher-head">{{ $d['teacher'] }}</div>
<div class="rule" style="margin-top:2pt;"></div>
<p class="block-title" style="margin-top:0;">Conference</p>
@if ($d['conference'])
  <table class="meta">
    <tr><td class="k">Status</td><td class="v" style="width:85%;">{{ ucfirst(str_replace('_', ' ', $d['conference']['status'])) }}</td></tr>
    <tr><td class="k">Held</td><td class="v" style="width:85%;">{{ $d['conference']['held_at'] ?? '—' }}@if($d['conference']['venue']) · {{ $d['conference']['venue'] }}@endif</td></tr>
    <tr><td class="k">Conducted by</td><td class="v" style="width:85%;">{{ $d['conference']['conducted_by'] ?? '—' }} · Academic Unit Head: {{ $d['conference']['auh'] ?? '—' }}</td></tr>
    <tr><td class="k">Acknowledged</td><td class="v" style="width:85%;">{{ $d['conference']['acknowledged'] ? 'Yes' : 'No' }}</td></tr>
  </table>
@else
  <p class="muted small">—</p>
@endif
<p class="block-title">Improvement plan @if($d['plan'])<span class="muted" style="font-weight:normal;">({{ ucfirst(str_replace('_', ' ', $d['plan']['status'])) }})</span>@endif</p>
@if ($d['plan'] && ! $d['plan']['approved'])
  <p class="muted small">Not yet approved.</p>
@elseif ($d['plan'] && count($d['plan']['actions']))
  <table class="grid">
    <tr><th style="width:20%;">Focus</th><th style="width:38%;">Action</th><th style="width:16%;">Timeline</th><th style="width:14%;">Due</th><th style="width:12%;">Status</th></tr>
    @foreach ($d['plan']['actions'] as $a)
      <tr><td>{{ $a['focus'] }}</td><td>{{ $a['action'] }}</td><td>{{ $a['timeline'] }}</td><td>{{ $a['due'] }}</td><td>{{ ucfirst(str_replace('_', ' ', $a['status'])) }}</td></tr>
    @endforeach
  </table>
@else
  <p class="muted small">—</p>
@endif
