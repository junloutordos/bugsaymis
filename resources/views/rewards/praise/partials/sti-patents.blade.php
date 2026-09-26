<div class="field-row"><label>Type:</label> {{ ucwords(str_replace('_', ' ', $nomination->extra_fields['invention_type'] ?? '')) }}</div>
<div class="field-row"><label>Title:</label> {{ $nomination->extra_fields['title'] ?? '' }}</div>
<div class="field-row"><label>Registration No.:</label> {{ $nomination->extra_fields['registration_no'] ?? '' }}</div>
<div class="field-row"><label>Date Issued:</label> {{ $nomination->extra_fields['date_issued'] ?? '' }}</div>
<div class="field-row"><label>Description:</label> {{ $nomination->extra_fields['description'] ?? '' }}</div>
