@extends('layout')
@section('title', 'Account')
@section('content')
<section class="box"><h1>Account</h1>
<table>
<tr><th scope="row">Name</th><td>{{ $player->display_name }}</td></tr>
<tr><th scope="row">Member since</th><td>{{ $player->created_at->format('j M Y') }}</td></tr>
</table></section>
@include('round')
@endsection
