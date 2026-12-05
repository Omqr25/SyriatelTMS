<!DOCTYPE html>
<html>
<head>
    <meta charset="UTF-8">
    <title>{{ $cancelled ? 'Interview Cancelled' : ($rescheduled ? 'Interview Rescheduled' : 'Interview Scheduled') }}</title>
</head>
<body>

<h2>{{ $cancelled ? 'Interview Cancelled' : ($rescheduled ? 'Interview Rescheduled' : 'Interview Scheduled') }}</h2>

<p><strong>Applicant:</strong> {{ $application->full_name }}</p>

<p>
    <strong>Department:</strong>
    {{ $interview->trainer?->department?->name ?? 'Not specified' }}
</p>

<p>
    @if ($cancelled)
        The interview appointment listed below has been cancelled. You do not need to attend.
    @elseif ($rescheduled)
        Your interview appointment has changed. Please use the updated details below.
    @else
        We are pleased to inform you that you have been selected for an interview for the training program.
    @endif
</p>

<p>
    <strong>Date:</strong>
    {{ $interview->time->format('Y-m-d') }}
</p>

<p>
    <strong>Time:</strong>
    {{ $interview->time->format('H:i') }}@if ($interview->end_time)–{{ $interview->end_time->format('H:i') }}@endif (Damascus time)
</p>

<p>
    <strong>Location:</strong>
    {{ $interview->location }}
</p>

@if ($mapsUrl = $interview->googleMapsUrl())
<p>
    <strong>Map Location:</strong>
    <a href="{{ $mapsUrl }}">{{ $mapsUrl }}</a>
    <br>
    <small>Coordinates: {{ $interview->latitude }}, {{ $interview->longitude }}</small>
</p>
@endif

<p>
    Please make sure to attend at the scheduled time.
</p>
@unless ($cancelled)
    <p>Please make sure to attend at the scheduled time.</p>
@endunless

<p>
    Best regards,<br>
    Syriatel Training Team
</p>

</body>
</html>
