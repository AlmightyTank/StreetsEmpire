@extends('layout')
@section('title', 'Register')
@section('content')
<section class="box"><h1>Register</h1>
@if($open)
<form method="post" action="/register">@csrf
<div class="field"><label for="name">Name</label>
<input id="name" name="name" value="{{ old('name') }}" required minlength="3" maxlength="32" pattern="[A-Za-z0-9][A-Za-z0-9_]*" autocomplete="username" aria-describedby="name-help">
<span id="name-help" class="dim">3 to 32 letters, numbers or underscores. Other players see it.</span></div>
<div class="field"><label for="password">Password</label>
<input id="password" name="password" type="password" required minlength="15" autocomplete="new-password" aria-describedby="password-help">
<span id="password-help" class="dim">At least 15 characters. A few unrelated words work well.</span></div>
<div class="field"><label for="password_again">Password again</label>
<input id="password_again" name="password_again" type="password" required autocomplete="new-password"></div>
<button>Create account</button>
</form>
<p class="dim">There is no password reset yet, so keep your password safe.</p>
@else
<p>Registration is closed.</p>
@endif
</section>
@endsection
