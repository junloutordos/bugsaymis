<div style="font-family: Arial, Helvetica, sans-serif; font-size: 9.5pt; color: #111;">
  <div style="font-weight:bold; font-size:11pt; margin-bottom:6px;">{{ $d['teacher'] }}</div>
  <p style="margin:0 0 3px 0;"><b>Conference</b></p>
  @if ($d['conference'])
    <table width="100%" cellspacing="0" cellpadding="3" style="border-collapse:collapse; margin-bottom:8px;">
      <tr><td style="border:1px solid #333;" width="22%">Status</td><td style="border:1px solid #333;">{{ ucfirst(str_replace('_', ' ', $d['conference']['status'])) }}</td></tr>
      <tr><td style="border:1px solid #333;">Held</td><td style="border:1px solid #333;">{{ $d['conference']['held_at'] ?? '—' }} @if($d['conference']['venue']) · {{ $d['conference']['venue'] }} @endif</td></tr>
      <tr><td style="border:1px solid #333;">Conducted by</td><td style="border:1px solid #333;">{{ $d['conference']['conducted_by'] ?? '—' }}; Academic Unit Head: {{ $d['conference']['auh'] ?? '—' }}</td></tr>
      <tr><td style="border:1px solid #333;">Teacher acknowledged</td><td style="border:1px solid #333;">{{ $d['conference']['acknowledged'] ? 'Yes' : 'No' }}</td></tr>
    </table>
  @else
    <p>—</p>
  @endif
  <p style="margin:0 0 3px 0;"><b>Improvement plan</b> @if($d['plan']) ({{ ucfirst(str_replace('_', ' ', $d['plan']['status'])) }}) @endif</p>
  @if ($d['plan'] && ! $d['plan']['approved'])
    <p>Not yet approved.</p>
  @elseif ($d['plan'] && count($d['plan']['actions']))
    <table width="100%" cellspacing="0" cellpadding="3" style="border-collapse:collapse;">
      <tr style="background:#eee;"><td style="border:1px solid #333;"><b>Focus</b></td><td style="border:1px solid #333;"><b>Action</b></td><td style="border:1px solid #333;"><b>Timeline</b></td><td style="border:1px solid #333;"><b>Due</b></td><td style="border:1px solid #333;"><b>Status</b></td></tr>
      @foreach ($d['plan']['actions'] as $a)
        <tr><td style="border:1px solid #333;">{{ $a['focus'] }}</td><td style="border:1px solid #333;">{{ $a['action'] }}</td><td style="border:1px solid #333;">{{ $a['timeline'] }}</td><td style="border:1px solid #333;">{{ $a['due'] }}</td><td style="border:1px solid #333;">{{ ucfirst(str_replace('_', ' ', $a['status'])) }}</td></tr>
      @endforeach
    </table>
  @else
    <p>—</p>
  @endif
</div>
