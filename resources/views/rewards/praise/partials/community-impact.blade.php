<div class="field-row"><label>Project Title:</label> {{ $nomination->extra_fields['project_title'] ?? '' }}</div>
<div class="field-row"><label>Project Leader:</label> {{ $nomination->extra_fields['project_leader']['name'] ?? '' }} ({{ $nomination->extra_fields['project_leader']['role'] ?? '' }})</div>
<div class="field-row"><label>Duration:</label> {{ $nomination->extra_fields['duration_start'] ?? '' }} &ndash; {{ ($nomination->extra_fields['is_ongoing'] ?? false) ? 'ongoing' : ($nomination->extra_fields['duration_end'] ?? '') }}</div>
<div class="field-row"><label>Rationale:</label> {{ $nomination->extra_fields['rationale'] ?? '' }}</div>
<div class="field-row"><label>Major Outputs:</label> {{ $nomination->extra_fields['major_outputs'] ?? '' }}</div>
<div class="field-row"><label>Beneficiaries:</label> {{ $nomination->extra_fields['beneficiaries_description'] ?? '' }}</div>
