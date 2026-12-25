{!! $title !!}

When: {!! $happenedAt !!} (Cairo)
@foreach ($details as $label => $value)
{!! $label !!}: {!! $value !!}
@endforeach

What to do: {!! $action !!}
@if ($code)

Code: {!! $code !!}
@endif
