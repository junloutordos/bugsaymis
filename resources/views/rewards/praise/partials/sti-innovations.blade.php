<div class="field-row"><label>Title:</label> {{ $nomination->extra_fields['title'] ?? '' }}</div>
<div class="field-row"><label>Description:</label> {{ $nomination->extra_fields['description'] ?? '' }}</div>
<div class="field-row"><label>Units Using:</label> {{ $nomination->extra_fields['units_using'] ?? '' }}</div>
<div class="field-row"><label>Months In Use:</label> {{ $nomination->extra_fields['months_in_use'] ?? '' }}</div>
<div class="field-row"><label>Internally Developed:</label> {{ ($nomination->extra_fields['internal_development_certified'] ?? false) ? 'Yes' : 'No' }}</div>
