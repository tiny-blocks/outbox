<?php

declare(strict_types=1);

namespace TinyBlocks\Outbox\Internal;

use DateInterval;

final readonly class Duration
{
    private const string WEEKDAY = '/(next|last|this|previous)\s+week\b|weekday|sun|mon(?!th)|tue|wed|thu|fri|sat/i';

    private const array SHORTENED = [
        '/\.?0+S\z/'         => 'S',
        '/(?<=[A-Z])0[A-Z]/' => '',
        '/T\z/'              => '',
        '/P\z/'              => 'PT0S'
    ];

    private const string ELAPSED_DAYS = '%rP%aDT%hH%iM';

    private const string CALENDAR_UNITS = '%rP%yY%mM%dDT%hH%iM';

    private function __construct(private DateInterval $interval)
    {
    }

    public static function from(DateInterval $interval): Duration
    {
        return new Duration(interval: $interval);
    }

    public function toText(): string
    {
        $relativeText = (get_object_vars($this->interval)['date_string'] ?? null);

        if (is_string($relativeText) && preg_match(self::WEEKDAY, $relativeText) === 1) {
            return $relativeText;
        }

        $hasMonths = ($this->interval->y !== 0 || $this->interval->m !== 0);
        $isDifference = is_int($this->interval->days);
        $units = $this->interval->format(($isDifference && $hasMonths) ? self::ELAPSED_DAYS : self::CALENDAR_UNITS);
        $template = '%s%.6FS';
        $text = sprintf($template, $units, ($this->interval->s + $this->interval->f));

        return (preg_replace(array_keys(self::SHORTENED), self::SHORTENED, $text) ?? $text);
    }
}
