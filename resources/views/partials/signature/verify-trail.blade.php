{{-- Signature trail shared by the multi-signature verification pages. $entries: stage, signer, position, signed_at, valid, signature_uri, verification_token, badge_id, metadata --}}
@if($entries->isEmpty())
  <div class="card muted">No digital signatures recorded for this document.</div>
@else
  <div class="card">
    <div class="label">Signature trail</div>
    <ol class="trail">
      @foreach($entries as $entry)
        <li class="step {{ $entry['valid'] ? '' : 'bad' }}">
          <span class="dot" aria-hidden="true">{{ $entry['valid'] ? '✓' : '✕' }}</span>
          <div class="step-body">
            <div class="stage">{{ $entry['stage'] }}</div>
            @if($entry['signature_uri'])
              <img class="sig-img" src="{{ $entry['signature_uri'] }}" alt="Signature">
            @endif
            <div class="muted">Digitally signed by</div>
            <div class="signer">{{ $entry['signer'] }}</div>
            <div class="muted">{{ $entry['position'] }}</div>
            @if($entry['badge_id'])<div class="muted">Badge No. {{ $entry['badge_id'] }}</div>@endif
            @if(!empty($entry['metadata']['title']))<div class="muted">{{ $entry['metadata']['title'] }}</div>@endif
            <div class="muted">{{ $entry['signed_at'] }} ·
              <span class="{{ $entry['valid'] ? 'valid-text' : 'invalid-text' }}">{{ $entry['valid'] ? 'Signature Valid' : 'Signature Invalid' }}</span>
            </div>
            <details>
              <summary>Verification token</summary>
              <div class="mono">{{ $entry['verification_token'] }}</div>
            </details>
          </div>
        </li>
      @endforeach
    </ol>
  </div>
@endif
