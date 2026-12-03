{{--
  Template Name: Find a Distributor
--}}

@extends('layouts.app-wide')

@section('content')
  {{--
    Find a Distributor.
    Header and footer come from layouts.app-wide.
    Section partials live in resources/views/partials/find-a-distributor/.
  --}}

  @include('partials.find-a-distributor.hero')
  @include('partials.find-a-distributor.results')
  @include('partials.cta-work-together', [
      'ctaIntro' => 'Tell us how you buy, stock and sell, and we\'ll build the right program around it.',
      'ctaSecondaryLabel' => __('Become a Distributor', 'sage'),
      'ctaSecondaryUrl' => \App\helpers()->pageUrlBySlug('become-a-distributor'),
      'ctaPadTop' => true,
  ])
@endsection
