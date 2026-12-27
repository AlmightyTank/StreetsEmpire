@extends('layout')
@section('title', 'Home')
@section('content')
<section class="box"><h1>Build an empire, one turn at a time</h1>
<p>A text-based multiplayer strategy game in the style of the early 2000s. It is in development: you can register and join a round, but there are no actions to take yet.</p>
<p><a href="/register">Register</a> or <a href="/login">log in</a>.</p>
<p class="dim">Version v{{ $version }}</p></section>
@include('round')
@endsection
