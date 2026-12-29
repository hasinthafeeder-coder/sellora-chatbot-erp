{!! $productName !!}

@foreach ($lines as $line)
{!! $line !!}

@endforeach
@if ($actionUrl)
Open: {!! $actionUrl !!}

@endif
This is an automated billing message. Do not reply with card or bank login details.
