@extends('layouts.verify')
@php
    $totalCount = $entries->count();
    $validCount = $entries->filter(fn ($e) => $e['valid'])->count();
    $state = $totalCount === 0 ? 'none' : ($validCount === $totalCount ? 'all' : 'partial');
@endphp
@section('page-title', 'Document Verification')
@section('tone', $state === 'all' ? 'valid' : ($state === 'partial' ? 'warning' : 'invalid'))
@section('headline', $state === 'all' ? 'Document Verified' : ($state === 'partial' ? 'Partially Verified' : 'No Signatures Found'))
@section('sub')
@if($state === 'all')All {{ $totalCount }} digital signature(s) are authentic and the document has not been altered.
@elseif($state === 'partial'){{ $validCount }} of {{ $totalCount }} signatures verified. Some signatures may be invalid.
@else This document has no recorded digital signatures.
@endif
@endsection

@section('content')
  <div class="card">
    <div class="label">{{ $documentLabel }}</div>
    <div class="heading">{{ $documentTitle }}</div>
    @if($documentMeta)<div class="muted">{{ $documentMeta }}</div>@endif
  </div>

  @include('partials.signature.verify-trail', ['entries' => $entries])
@endsection

@section('footer-note', 'Tampering with the document will invalidate all digital signatures.')
