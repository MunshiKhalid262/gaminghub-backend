<?php

namespace App\Helpers;

use App\Models\Tournament;

/**
 * Generate RFC 5545 ICS (iCalendar) content for calendar events.
 * Use for attaching tournament as event to user's calendar.
 */
class IcsGenerator
{
    /**
     * Generate ICS file content for a tournament event.
     * Works with Google Calendar, Outlook, Apple Calendar, etc.
     *
     * @param Tournament $tournament
     * @param string|null $uid Optional unique id (default: tournament id + app url)
     * @return string ICS content (UTF-8)
     */
    public static function forTournament(Tournament $tournament, ?string $uid = null): string
    {
        $uid = $uid ?? ($tournament->id . '@' . (parse_url(config('app.url'), PHP_URL_HOST) ?: 'tournament'));
        $dtstamp = gmdate('Ymd\THis\Z');
        $summary = static::escapeIcsString($tournament->name ?? 'Tournament');
        $description = static::escapeIcsString(
            $tournament->tagline ?: $tournament->description ?: 'Tournament event. Good luck!'
        );
        $location = '';

        // DTSTART / DTEND: use start_date and end_date; if only one, use same or +1 day
        $start = $tournament->start_date;
        $end = $tournament->end_date;

        if ($start && ($start instanceof \Carbon\Carbon || $start instanceof \Illuminate\Support\Carbon)) {
            $dtstart = $start->copy()->utc()->format('Ymd\THis\Z');
        } else {
            $start = $tournament->registration_end_date ?? now();
            $dtstart = ($start instanceof \Carbon\Carbon || $start instanceof \Illuminate\Support\Carbon)
                ? $start->copy()->utc()->format('Ymd\THis\Z')
                : now()->utc()->format('Ymd\THis\Z');
        }

        if ($end && ($end instanceof \Carbon\Carbon || $end instanceof \Illuminate\Support\Carbon)) {
            $dtend = $end->copy()->utc()->format('Ymd\THis\Z');
        } else {
            $startCarbon = ($start instanceof \Carbon\Carbon || $start instanceof \Illuminate\Support\Carbon)
                ? $start->copy()
                : now();
            $dtend = $startCarbon->copy()->addDay()->utc()->format('Ymd\THis\Z');
        }

        $lines = [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//' . (parse_url(config('app.url'), PHP_URL_HOST) ?: 'App') . '//Tournament//EN',
            'CALSCALE:GREGORIAN',
            'METHOD:PUBLISH',
            'BEGIN:VEVENT',
            'UID:' . $uid,
            'DTSTAMP:' . $dtstamp,
            'DTSTART:' . $dtstart,
            'DTEND:' . $dtend,
            'SUMMARY:' . $summary,
            'DESCRIPTION:' . $description,
        ];

        if ($location !== '') {
            $lines[] = 'LOCATION:' . static::escapeIcsString($location);
        }

        $lines[] = 'END:VEVENT';
        $lines[] = 'END:VCALENDAR';

        return implode("\r\n", $lines);
    }

    /**
     * Escape string for ICS (fold long lines, escape special chars).
     */
    protected static function escapeIcsString(string $value): string
    {
        $value = str_replace(['\\', ';', ','], ['\\\\', '\\;', '\\,'], $value);
        $value = str_replace(["\r\n", "\n", "\r"], '\n', $value);
        $value = trim(mb_substr($value, 0, 1000));

        return $value;
    }
}
