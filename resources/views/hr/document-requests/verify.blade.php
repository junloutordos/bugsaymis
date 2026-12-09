@extends('layouts.verify')

@section('page-title', 'HR Document Verification')
@section('tone', $valid ? 'valid' : 'invalid')
@section('headline', $valid ? 'Authentic issuance record' : 'Document not found')
@section('sub', $valid ? 'The control number and issuance metadata were found in Atlas.' : 'This verification token does not match an issued HR document.')

@section('content')
@if($valid)
  <div class="card">
    <div class="label">Record details</div>
    <dl class="rows">
      <div class="row"><dt>Control Number</dt><dd><strong>{{ $issued->control_number }}</strong></dd></div>
      <div class="row"><dt>Document Type</dt><dd>{{ $issued->request->type->name }}</dd></div>
      <div class="row"><dt>Employee</dt><dd>{{ $issued->request->requester->name }}</dd></div>
      <div class="row"><dt>Issued</dt><dd>{{ $issued->issued_at->format('F j, Y') }}</dd></div>
      <div class="row"><dt>Version</dt><dd>{{ $issued->version }}</dd></div>
      <div class="row"><dt>Record Status</dt><dd>{{ $fileExists ? 'Canonical file available' : 'Canonical file unavailable — contact HR' }}</dd></div>
    </dl>
  </div>
  <div class="card notice muted">For employee privacy, the document contents and compensation details are not publicly displayed. Compare the control number, employee name, document type, and issue date with the presented copy.</div>
@endif
  @isset($pdfRef)
    @include('partials.signature.pdf-check', ['ref' => $pdfRef])
  @endisset
@endsection
