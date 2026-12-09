@extends('layouts.verify')
@php
    // One state for the whole page; the controller's flags decide it.
    $state = match (true) {
        ! $valid => 'missing',
        $tampered && $reason === 'signature' => 'signature',
        $tampered && $reason === 'content' => 'content',
        (bool) $tampered => 'tampered',
        $reason === 'no_signature' => 'unsigned',
        default => 'ok',
    };
    [$headline, $tone, $sub] = match ($state) {
        'missing' => ['Document Not Found', 'invalid', 'This QR code does not match any released issuance in the Atlas system.'],
        'signature' => ['Signature Invalid', 'invalid', 'The digital signature record for this document failed verification. This document cannot be trusted.'],
        'content' => ['Document Tampered — Content Changed', 'invalid', "This document's content no longer matches the version that was digitally signed. Do not trust this document."],
        'tampered' => ['Document May Be Tampered', 'warning', 'The content hash does not match the original. This document may have been altered after signing.'],
        'unsigned' => ['Valid Record — Not Digitally Signed', 'warning', 'This issuance was found in the system, but has no digital signature on file. Its integrity cannot be cryptographically verified.'],
        default => ['Authentic & Unmodified', 'valid', match (true) {
            $reason === 'legacy_ok' => 'This issuance has been verified as authentic via content hash (legacy check — no digital signature on file).',
            $sig?->signature_type === 'kms' => 'Cryptographically verified — digitally signed with AWS KMS (RSA-2048).',
            default => 'Cryptographically verified — content hash matches the signed original.',
        }],
    };
@endphp

@section('page-title', 'Issuance Verification')
@section('tone', $tone)
@section('headline', $headline)
@section('sub', $sub)

@section('content')
@if(! $valid)
  <div class="card">
    <div class="label">What you can do</div>
    <ul style="margin-left:18px">
      <li>Scan the QR code again from the original document.</li>
      <li>Check that the address begins with mis.crc.pshs.edu.ph.</li>
      <li>Ask the issuing office to confirm the document.</li>
    </ul>
  </div>
@else
    @if($issuance->archived_at)
    <div class="card notice">
      <div>
        <div class="signer">Archived Official Record</div>
        <div class="muted">This remains an authentic released document, but it has been moved to the records archive.</div>
      </div>
    </div>
    @endif
    @if($parentIssuance)
    <div class="card notice">
      <div>
        <div class="signer">Related Document</div>
        <div class="muted">
          {{ $issuance->display_number }} supplements
          <a href="{{ route('issuances.verify', $parentIssuance->qr_token) }}">{{ $parentIssuance->control_number }}</a>.
        </div>
      </div>
    </div>
    @endif

    @if($supplements->isNotEmpty())
    <div class="card notice {{ $supplements->contains(fn($item) => in_array($item->document_kind, ['erratum', 'corrigendum'], true)) ? 'warn' : '' }}">
      <div>
        <div class="signer">Official Related Document{{ $supplements->count() === 1 ? '' : 's' }} Available</div>
        <div class="muted">Review the following signed records together with this issuance:</div>
        <ul>
          @foreach($supplements as $item)
          <li>
            <a href="{{ route('issuances.verify', $item->qr_token) }}">{{ $item->display_number }}</a>
            — {{ $item->title }}{{ $item->archived_at ? ' (archived)' : '' }}
          </li>
          @endforeach
        </ul>
      </div>
    </div>
    @endif

    <div class="card">
      <div class="label">Record details</div>
      <dl class="rows">
        <div class="row"><dt>Control No.</dt><dd><strong>{{ $issuance->display_number }}</strong></dd></div>
        <div class="row"><dt>Type</dt><dd>{{ $issuance->isSupplement() ? $issuance->document_kind_label : $issuance->type_label }}</dd></div>
        <div class="row"><dt>Title</dt><dd>{{ $issuance->title }}</dd></div>
        <div class="row"><dt>Issued By</dt><dd>{{ $issuance->creator?->name ?? '—' }}<br><small class="muted">{{ $issuance->creator?->position ?? '' }}</small></dd></div>
        <div class="row"><dt>Date Released</dt><dd>{{ $issuance->released_at?->format('F d, Y \a\t g:i A') ?? '—' }}</dd></div>
        @if($sig)
        <div class="row"><dt>Digitally Signed</dt><dd>{{ $sig->signed_at?->format('F d, Y \a\t g:i A') }}</dd></div>
        @endif
      </dl>
    </div>

    @if($sig)
    <div class="card">
      <div class="label">Signed by</div>
      @if($sigUri)
      <img src="{{ $sigUri }}" class="sig-img" alt="Digital Signature">
      @endif
      <div class="signer">{{ $sig->signer?->name ?? '—' }}</div>
      <div class="muted">{{ $sig->signer?->position ?? '' }}</div>
    </div>
    @endif

    <div class="card">
      <div class="label">System copy</div>
      <div class="muted">Compare this with the printed document in your hand. If the text, names, dates, or amounts differ, the printed copy may have been altered.</div>
      <iframe src="{{ $documentUrl }}" title="Original document"></iframe>
      <a href="{{ $documentUrl }}" target="_blank" class="button">View / Download Original Document</a>
    </div>

    @if($sig?->document_hash || $issuance->content_hash)
    <div class="card">
      <details>
        <summary>Technical details</summary>
        @if($sig?->document_hash)
        <div class="muted">Signed Document Hash (SHA-256{{ $sig->signature_type === 'kms' ? ', AWS KMS RSA-2048' : ', HMAC-SHA256' }}):</div>
        <div class="mono">{{ $sig->document_hash }}</div>
        @else
        <div class="muted">SHA-256 Content Hash:</div>
        <div class="mono">{{ $issuance->content_hash }}</div>
        @endif
      </details>
    </div>
    @endif
@endif
  @isset($pdfRef)
    @include('partials.signature.pdf-check', ['ref' => $pdfRef])
  @endisset
@endsection
