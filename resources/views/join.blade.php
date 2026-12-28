@extends('layout')
@section('title', 'Join the round')
@section('content')
<section class="box"><h1>Join the round</h1>
<form method="post" action="/join">@csrf<input type="hidden" name="round" value="{{ $round }}">
<div class="field"><label for="name">Empire name</label>
<input id="name" name="name" value="{{ old('name') }}" maxlength="24" required autocomplete="off" aria-describedby="name-help">
<span id="name-help" class="dim">3 to 24 letters, numbers, spaces, hyphens or apostrophes. Every player sees it.</span></div>
@if($types)
<table class="types">
<caption>Choose a type</caption>
<thead><tr><th scope="col">Type</th><th scope="col">Strengths</th><th scope="col">Weaknesses</th></tr></thead>
<tbody>
@foreach($types as $id => $type)
<tr><td><label><input type="radio" name="type" value="{{ $id }}" required @checked(old('type') === $id)> <b>{{ $type['name'] }}</b></label><span class="dim">{{ $type['summary'] }}</span></td>
<td>@include('effects', ['effects' => $type['good']])</td><td>@include('effects', ['effects' => $type['bad']])</td></tr>
@endforeach
</tbody></table>
<p class="dim">These effects start working as each action is added; there are no actions yet.</p>
@endif
<p>You cannot change {{ $types ? 'the name or type' : 'the name' }} during the round.</p>
<button>Create empire</button></form></section>
@endsection
