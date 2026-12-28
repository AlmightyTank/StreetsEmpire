@foreach($effects as $label => $percent)<span class="{{ $percent > 0 ? 'up' : 'down' }}">{{ $label }} {{ $percent > 0 ? '+' : '−' }}{{ abs($percent) }}%</span>{{ $loop->last ? '' : ', ' }}@endforeach
