@extends('layouts.verify')
@php
    // One state for the whole page; the controller's flags decide it.
    $state = match (true) {
        ! $valid => 'missing',
        $tampered && $reason === 'signature' => 'signature',
        (bool) $tampered => 'tampered',
        default => 'ok',
    };
    [$headline, $tone, $sub] = match ($state) {
        'missing' => ['Certificate Not Found', 'invalid', 'This QR code does not match any issued Certificate of Appearance in the Atlas system.'],
        'signature' => ['Signature Invalid', 'invalid', 'The digital signature record for this certificate failed verification. This certificate cannot be trusted.'],
        'tampered' => ['Certificate Tampered — Content Changed', 'invalid', "This certificate's details no longer match the version that was digitally signed. Do not trust this certificate."],
        default => ['Authentic & Unmodified', 'valid', $sig?->signature_type === 'kms'
            ? 'Cryptographically verified — digitally signed with AWS KMS (RSA-2048).'
            : 'Cryptographically verified — content hash matches the signed original.'],
    };
@endphp

@section('page-title', 'Certificate of Appearance Verification')
@section('tone', $tone)
@section('headline', $headline)
@section('sub', $sub)

@section('content')
@if(! $valid)
  <div class="card">
    <div class="label">What you can do</div>
    <ul style="margin-left:18px">
      <li>Scan the QR code again from the original certificate.</li>
      <li>Check that the address begins with mis.crc.pshs.edu.ph.</li>
      <li>Ask the issuing office to confirm the certificate.</li>
    </ul>
  </div>
@else
  <div class="card">
    <div class="label">Record details</div>
    <dl class="rows">
      <div class="row"><dt>Control No.</dt><dd><strong>{{ $certificate->control_number }}</strong></dd></div>
      <div class="row"><dt>Name</dt><dd>{{ $certificate->visitor_name }}</dd></div>
      @if($certificate->organization)
      <div class="row"><dt>Organization</dt><dd>{{ $certificate->organization }}</dd></div>
      @endif
      <div class="row"><dt>Date of Appearance</dt><dd>{{ $certificate->visit->date_from?->format('F d, Y') }}@if($certificate->visit->date_to && ! $certificate->visit->date_to->equalTo($certificate->visit->date_from)) – {{ $certificate->visit->date_to->format('F d, Y') }}@endif</dd></div>
      <div class="row"><dt>Purpose</dt><dd>{{ $certificate->visit->purpose }}</dd></div>
      <div class="row"><dt>Date Issued</dt><dd>{{ $certificate->visit->issued_at?->format('F d, Y \a\t g:i A') ?? '—' }}</dd></div>
      @if($sig)
      <div class="row"><dt>Issued By</dt><dd>{{ $sig->signer?->name ?? '—' }}<br><small class="muted">{{ $sig->signer?->position ?? '' }}</small></dd></div>
      @endif
    </dl>
  </div>

  <div class="card">
    <div class="label">System copy</div>
    <div class="muted">Compare this with the printed or emailed certificate. If the name, dates, or purpose differ, that copy may have been altered.</div>
    <iframe src="{{ $documentUrl }}" title="Original certificate"></iframe>
    <a href="{{ $documentUrl }}" target="_blank" class="button">View / Download Original Certificate</a>
  </div>

  @if($sig?->document_hash)
  <div class="card">
    <details>
      <summary>Technical details</summary>
      <div class="muted">Signed Document Hash (SHA-256{{ $sig->signature_type === 'kms' ? ', AWS KMS RSA-2048' : ', HMAC-SHA256' }}):</div>
      <div class="mono">{{ $sig->document_hash }}</div>
    </details>
  </div>
  @endif
@endif
  @isset($pdfRef)
    @include('partials.signature.pdf-check', ['ref' => $pdfRef])
  @endisset
@endsection
