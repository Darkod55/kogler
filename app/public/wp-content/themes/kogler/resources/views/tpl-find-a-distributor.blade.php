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

  {{-- Later: search, then results and map. --}}
@endsection
