<section class="box"><h2>Current round</h2>
@if($round)
<table>
<tr><th scope="row">Round</th><td>{{ $round->id }}</td></tr>
<tr><th scope="row">Starts</th><td>{{ gmdate('j M Y, H:i', (int) $round->starts) }}</td></tr>
<tr><th scope="row">Ends</th><td>{{ gmdate('j M Y, H:i', (int) $round->ends) }}</td></tr>
</table>
<p class="dim">Joining a round is not built yet. This version has accounts only.</p>
@else
<p>No round is scheduled.</p>
@endif
</section>
