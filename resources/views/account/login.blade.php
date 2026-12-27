@extends('layout')
@section('title', 'Log in')
@section('content')
<section class="box"><h1>Log in</h1>
<form method="post" action="/login">@csrf
<div class="field"><label for="name">Name</label>
<input id="name" name="name" value="{{ old('name') }}" required maxlength="32" autocomplete="username"></div>
<div class="field"><label for="password">Password</label>
<input id="password" name="password" type="password" required autocomplete="current-password"></div>
<button>Log in</button>
</form></section>
@endsection
