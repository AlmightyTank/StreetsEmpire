<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>@yield('title') - StreetsEmpire</title>
<link rel="stylesheet" href="{{ asset('assets/game.css') }}">
</head>
<body><div class="wrap">
<header><a href="/">STREETSEMPIRE</a><span>@isset($player)<b class="gold">{{ $player->display_name }}</b>@endisset</span></header>
<div class="cols">
<nav aria-label="Main"><h2>Menu</h2>
@isset($player)
<a href="/headquarters" @if(request()->is('headquarters')) aria-current="page" @endif>Headquarters</a>
<a href="/account" @if(request()->is('account', 'join')) aria-current="page" @endif>Account</a>
<form method="post" action="/logout">@csrf<button>Log out</button></form>
@else
<a href="/" @if(request()->is('/')) aria-current="page" @endif>Home</a>
<a href="/register" @if(request()->is('register')) aria-current="page" @endif>Register</a>
<a href="/login" @if(request()->is('login')) aria-current="page" @endif>Log in</a>
@endisset
</nav>
<main>
@if(session('notice'))<div class="box notice" role="status"><p>{{ session('notice') }}</p></div>@endif
@if(isset($errors) && $errors->any())<div class="box error" role="alert"><p>{{ $errors->first() }}</p></div>@endif
@yield('content')
</main>
</div>
<footer>All times are UTC.</footer>
</div></body></html>
