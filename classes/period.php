<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

namespace local_bunnyanalytics;

/**
 * The date period a report is filtered on (URL params "from" and "to", as YYYY-MM-DD in the user's timezone).
 *
 * Sessions are counted in a period when they started in it. No dates means all time.
 *
 * @package    local_bunnyanalytics
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class period {

    /** @var string First day, YYYY-MM-DD, or '' for no lower limit. */
    public $from = '';

    /** @var string Last day, YYYY-MM-DD, or '' for no upper limit. */
    public $to = '';

    /** @var int|null Start of the first day. */
    public $timefrom = null;

    /** @var int|null End of the last day (inclusive). */
    public $timeto = null;

    /**
     * Constructor. Invalid dates are ignored; swapped dates are put in order.
     *
     * @param string $from YYYY-MM-DD
     * @param string $to YYYY-MM-DD
     */
    public function __construct(string $from = '', string $to = '') {
        $tz = \core_date::get_user_timezone_object();
        $start = self::parse($from, $tz);
        $end = self::parse($to, $tz);
        if ($start && $end && $start > $end) {
            [$start, $end] = [$end, $start];
            [$from, $to] = [$to, $from];
        }
        if ($start) {
            $this->from = $from;
            $this->timefrom = $start->getTimestamp();
        }
        if ($end) {
            $this->to = $to;
            $this->timeto = $end->modify('+1 day')->getTimestamp() - 1;
        }
    }

    /**
     * The period from the current request.
     *
     * @return self
     */
    public static function from_request(): self {
        return new self(optional_param('from', '', PARAM_ALPHANUMEXT), optional_param('to', '', PARAM_ALPHANUMEXT));
    }

    /**
     * A period with exact unix times (used by the portal API), both inclusive.
     *
     * @param int|null $timefrom
     * @param int|null $timeto
     * @return self
     */
    public static function from_times(?int $timefrom, ?int $timeto): self {
        $period = new self();
        $period->timefrom = $timefrom;
        $period->timeto = $timeto;
        return $period;
    }

    /**
     * Parses YYYY-MM-DD as midnight in the given timezone.
     *
     * @param string $date
     * @param \DateTimeZone $tz
     * @return \DateTime|null
     */
    protected static function parse(string $date, \DateTimeZone $tz): ?\DateTime {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            return null;
        }
        $d = \DateTime::createFromFormat('!Y-m-d', $date, $tz);
        return ($d && $d->format('Y-m-d') === $date) ? $d : null;
    }

    /**
     * Whether no dates are set.
     *
     * @return bool
     */
    public function is_all_time(): bool {
        return $this->timefrom === null && $this->timeto === null;
    }

    /**
     * URL parameters to keep the period when following links.
     *
     * @return array
     */
    public function params(): array {
        return array_filter(['from' => $this->from, 'to' => $this->to]);
    }

    /**
     * "Showing 01/12/2026 – 07/12/2026".
     *
     * @return string
     */
    public function label(): string {
        $component = 'local_bunnyanalytics';
        $format = get_string('strftimeperiod', $component);
        if ($this->is_all_time()) {
            return get_string('period_all', $component);
        }
        if ($this->timeto === null) {
            return get_string('period_from', $component, userdate($this->timefrom, $format));
        }
        if ($this->timefrom === null) {
            return get_string('period_until', $component, userdate($this->timeto, $format));
        }
        return get_string('period_range', $component, (object) [
            'from' => userdate($this->timefrom, $format),
            'to' => userdate($this->timeto, $format),
        ]);
    }

    /**
     * Part of a download file name, e.g. "20261201-20261207" or "alltime".
     *
     * @return string
     */
    public function filename(): string {
        if ($this->is_all_time()) {
            return 'alltime';
        }
        return ($this->from !== '' ? str_replace('-', '', $this->from) : 'start') . '-'
            . ($this->to !== '' ? str_replace('-', '', $this->to) : 'today');
    }

    /**
     * Quick choices: Last 7 days, Last 30 days, Course start to today, All time.
     *
     * @param \stdClass $course
     * @return array of [label, from, to]
     */
    public static function presets(\stdClass $course): array {
        $component = 'local_bunnyanalytics';
        $tz = \core_date::get_user_timezone_object();
        $today = new \DateTime('now', $tz);
        $day = fn(int $daysago) => (clone $today)->modify("-{$daysago} days")->format('Y-m-d');
        $presets = [
            [get_string('period_last7', $component), $day(6), $day(0)],
            [get_string('period_last30', $component), $day(29), $day(0)],
        ];
        if (!empty($course->startdate) && $course->startdate <= time()) {
            $start = (new \DateTime('@' . $course->startdate))->setTimezone($tz)->format('Y-m-d');
            $presets[] = [get_string('period_coursestart', $component), $start, $day(0)];
        }
        $presets[] = [get_string('period_alltime', $component), '', ''];
        return $presets;
    }

    /**
     * SQL to keep sessions that started in this period.
     *
     * @param string $field e.g. "s.timestart"
     * @return array [sql (may be empty), params]
     */
    public function sql(string $field): array {
        $where = [];
        $params = [];
        if ($this->timefrom !== null) {
            $where[] = "$field >= :periodfrom";
            $params['periodfrom'] = $this->timefrom;
        }
        if ($this->timeto !== null) {
            $where[] = "$field <= :periodto";
            $params['periodto'] = $this->timeto;
        }
        return [implode(' AND ', $where), $params];
    }
}
