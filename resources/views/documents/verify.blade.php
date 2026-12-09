@extends('layouts.verify')
@php
    $totalCount = $entries->count();
    $validCount = $entries->filter(fn ($e) => $e['valid'])->count();
    $state = $totalCount === 0 ? 'none' : ($validCount === $totalCount ? 'all' : 'partial');
@endphp
@section('page-title', 'Document Verification')
@section('tone', $state === 'all' ? 'valid' : ($state === 'partial' ? 'warning' : 'invalid'))
@section('headline', $state === 'all' ? 'Signatures Verified' : ($state === 'partial' ? 'Partially Verified' : 'No Signatures Found'))
@section('sub')
@if($state === 'all')All {{ $totalCount }} digital signature(s) are authentic. To check that a PDF has not been changed, use “Check a PDF file” below.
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

  @isset($pdfRef)
    @include('partials.signature.pdf-check', ['ref' => $pdfRef])
  @endisset
@endsection

@section('footer-note', 'These signatures are checked against the system record. A PDF file can be checked for changes with “Check a PDF file”.')
