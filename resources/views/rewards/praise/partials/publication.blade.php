<div class="field-row"><label>Journal:</label> {{ $nomination->extra_fields['journal_title'] ?? '' }} ({{ $nomination->extra_fields['publisher'] ?? '' }}, {{ $nomination->extra_fields['year'] ?? '' }})</div>
<div class="field-row"><label>Authorship Role:</label> {{ ucfirst($nomination->extra_fields['authorship_role'] ?? '') }}</div>
<div class="field-row"><label>DOI:</label> {{ $nomination->extra_fields['doi'] ?? '—' }}</div>
<div class="field-row"><label>Indexed In:</label> {{ $nomination->extra_fields['indexed_in'] ?? '—' }}</div>
<div class="field-row"><label>Abstract:</label> {{ $nomination->extra_fields['abstract'] ?? '' }}</div>
