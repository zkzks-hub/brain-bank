@extends('layout')

@section('content')
<section class="card stack measure">
    <h1>@yield('code') · @yield('message')</h1>
    <p><a href="{{ url('/') }}">Go to the start page</a></p>
</section>
@endsection
