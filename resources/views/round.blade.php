<section class="box"><h2>Current round</h2>
@if($summary)
@php($r = $summary['round'])
<table>
<tr><th scope="row">Round</th><td>{{ $r->id }}</td></tr>
<tr><th scope="row">Status</th><td>{{ (int) $r->now >= (int) $r->ends ? 'Ended' : ((int) $r->now >= (int) $r->starts ? 'Running' : 'Not started') }}</td></tr>
<tr><th scope="row">Players</th><td>{{ number_format($summary['players']) }} of {{ number_format((int) $r->capacity) }}</td></tr>
<tr><th scope="row">Starts</th><td>{{ gmdate('j M Y, H:i', (int) $r->starts) }}</td></tr>
<tr><th scope="row">Ends</th><td>{{ gmdate('j M Y, H:i', (int) $r->ends) }}</td></tr>
@if((int) $r->closes < (int) $r->ends)
<tr><th scope="row">Joining closes</th><td>{{ gmdate('j M Y, H:i', (int) $r->closes) }}</td></tr>
@endif
</table>
@if($summary['joined'])
<p>You are in this round. <a href="/headquarters">Go to Headquarters</a></p>
@elseif(!$summary['open'])
<p class="dim">This round is not open for joining.</p>
@elseif($summary['full'])
<p class="dim">This round is full.</p>
@elseif(isset($player))
<form method="post" action="/join">@csrf<input type="hidden" name="round" value="{{ $r->id }}"><button>Join this round</button></form>
@else
<p class="dim">Log in to join.</p>
@endif
@else
<p>No round is scheduled.</p>
@endif
</section>
