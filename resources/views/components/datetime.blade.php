@props(['date', 'format' => 'M j, Y g:i A'])

<time datetime="{{ $date->toIso8601String() }}">
    {{ userTime($date)->format($format) }}
</time>