<x-mail::message>
# {{ $available ? 'Vehicle available' : 'Vehicle not available' }}

Hi {{ $name }},

{{ $lead }}

@foreach (array_filter($details) as $label => $value)
**{{ $label }}:** {{ $value }}  
@endforeach
@if ($services)
**Services:** {{ $services }}
@endif

{{ $closing }}

@if ($available)
{{-- Change 'rent-vehicle' to your passenger booking page route name. --}}
<x-mail::button :url="route('rent-vehicle')">Rent a vehicle</x-mail::button>
@endif

Thanks,<br>
{{ config('app.name') }}
</x-mail::message>