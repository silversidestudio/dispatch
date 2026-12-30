{{ $organisationName }}
{{ $subject }}

@foreach($paragraphs as $paragraph)
{{ $paragraph }}

@endforeach
@if($action)Review in {{ config('app.name') }}: {{ $action }}

@endif
{{ $footer ?: config('app.name').' · System notification' }}
