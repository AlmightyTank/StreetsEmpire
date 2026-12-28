@extends('layout')
@section('title', 'Headquarters')
@section('content')
@php($r = $empire['round'])
<section class="box"><h1>Headquarters</h1>
<table>
@if($empire['name'])
<tr><th scope="row">Empire</th><td><b>{{ $empire['name'] }}</b></td></tr>
@endif
@if($empire['type'])
<tr><th scope="row">Type</th><td>{{ $empire['type']['name'] }}: @include('effects', ['effects' => $empire['type']['good'] + $empire['type']['bad']])</td></tr>
@endif
<tr><th scope="row">Cash</th><td class="gold">${{ number_format(intdiv($empire['cash'], 100)) }}.{{ sprintf('%02d', $empire['cash'] % 100) }}</td></tr>
<tr><th scope="row">Turns</th><td>{{ number_format($empire['turns']) }} of {{ number_format($empire['cap']) }}
@if($empire['next']) <span class="dim">(+{{ $empire['grant'] }} at {{ gmdate('H:i', $empire['next']) }})</span>@endif</td></tr>
<tr><th scope="row">Round</th><td>
@if((int) $r->now >= (int) $r->ends) Ended {{ gmdate('j M Y, H:i', (int) $r->ends) }}
@elseif((int) $r->now < (int) $r->starts) Starts {{ gmdate('j M Y, H:i', (int) $r->starts) }}
@else Ends {{ gmdate('j M Y, H:i', (int) $r->ends) }}
@endif</td></tr>
</table></section>
<section class="box"><h2>Organization</h2>
<table>
<tr><th scope="row">Crew morale</th><td>{{ $empire['crewMorale'] }}%</td></tr>
<tr><th scope="row">Enforcer morale</th><td>{{ $empire['enforcerMorale'] }}%</td></tr>
<tr><th scope="row">Crew pay</th><td>{{ $empire['payout'] }}% of income</td></tr>
@foreach($empire['items'] as [$name, $amount])
<tr><th scope="row">{{ $name }}</th><td>{{ number_format($amount) }}</td></tr>
@endforeach
</table>
<p class="dim">There are no actions to take yet. Your type's effects start working as each action is added.</p></section>
@endsection
