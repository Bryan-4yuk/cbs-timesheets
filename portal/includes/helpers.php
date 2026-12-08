<?php
/**
 * Domain helpers — CBS Timesheet Portal
 *
 * Hours, pay periods and overtime. These are the calculations a payroll
 * dispute will turn on, so each one states its rule in a comment.
 */

declare(strict_types=1);

if (!defined('CBS_PORTAL')) {
    http_response_code(404);
    exit;
}

/* =====================================================================
   TIME
   ===================================================================== */

/**
 * Hours between two "HH:MM" times, minus unpaid break minutes.
 *
 * A clock-out earlier than the clock-in means the shift crossed
 * midnight, so a day is added rather than returning a negative.
 */
function shift_hours(string $start, string $end, int $breakMinutes = 0): float
{
    $s = strtotime('1970-01-01 ' . $start . ':00 UTC');
    $t = strtotime('1970-01-01 ' . $end   . ':00 UTC');
    if ($s === false || $t === false) {
        return 0.0;
    }
    if ($t <= $s) {
        $t += 86400;   // overnight shift
    }

    $hours = ($t - $s) / 3600 - ($breakMinutes / 60);
    return max(0.0, round($hours, 2));
}

/**
 * Split a week into regular and overtime hours.
 *
 * Alberta Employment Standards, the "8/44 rule": overtime is the GREATER
 * of daily hours over 8 or weekly hours over 44 — never the sum, which
 * would double-count a long day inside a long week.
 *
 * @param float[] $dailyHours One entry per worked day.
 * @return array{regular:float, overtime:float, total:float}
 */
function split_overtime(array $dailyHours): array
{
    $total = round(array_sum($dailyHours), 2);

    // Client billing mode: every hour at one rate, as on the invoices.
    if (OT_MODE !== 'alberta') {
        return ['regular' => $total, 'overtime' => 0.0, 'total' => $total];
    }

    $dailyOt = 0.0;
    foreach ($dailyHours as $h) {
        $dailyOt += max(0.0, $h - OT_DAILY_THRESHOLD_HOURS);
    }

    $weeklyOt = max(0.0, $total - OT_WEEKLY_THRESHOLD_HOURS);

    $overtime = round(max($dailyOt, $weeklyOt), 2);

    return [
        'regular'  => round($total - $overtime, 2),
        'overtime' => $overtime,
        'total'    => $total,
    ];
}

/** First day of the week containing $date (WEEK_STARTS_ON: 7 = Sunday). */
function period_start(string $date = 'today'): string
{
    $d = new DateTimeImmutable($date, new DateTimeZone(APP_TIMEZONE));
    $offset = ((int) $d->format('N') - WEEK_STARTS_ON + 7) % 7;
    return $d->modify("-{$offset} days")->format('Y-m-d');
}

function period_end(string $date = 'today'): string
{
    return (new DateTimeImmutable(period_start($date)))
        ->modify('+6 days')->format('Y-m-d');
}

/** "Mon 21 Aug" — short enough for a phone, unambiguous about the day. */
function fmt_day(string $date): string
{
    return (new DateTimeImmutable($date))->format('D j M');
}

function fmt_date(string $date): string
{
    return (new DateTimeImmutable($date))->format('j M Y');
}

function fmt_datetime(?string $ts): string
{
    return $ts ? (new DateTimeImmutable($ts))->format('j M Y, H:i') : '—';
}

/** Hours as "7.5 h", never "7.50000000001". */
function fmt_hours(float $h): string
{
    return rtrim(rtrim(number_format($h, 2, '.', ''), '0'), '.') . ' h';
}

/* =====================================================================
   STATUS
   ===================================================================== */

/**
 * Timesheet statuses and how they present.
 * Colour is never the only signal — each carries a label.
 */
function status_meta(string $status): array
{
    return [
        // Exactly the timesheets.status ENUM in schema.sql. Adding a value
        // here without adding it there produces a silent write failure.
        'draft'                => ['label' => 'Draft',                'tone' => 'muted'],
        'submitted'            => ['label' => 'Submitted',            'tone' => 'info'],
        'supervisor_approved'  => ['label' => 'Supervisor approved',  'tone' => 'info'],
        'client_approved'      => ['label' => 'Approved',             'tone' => 'ok'],
        'rejected'             => ['label' => 'Returned for edit',    'tone' => 'error'],
    ][$status] ?? ['label' => ucfirst(str_replace('_', ' ', $status)), 'tone' => 'muted'];
}

function status_pill(string $status): string
{
    $m = status_meta($status);
    return '<span class="pill pill--' . e($m['tone']) . '">' . e($m['label']) . '</span>';
}

/* =====================================================================
   MISC
   ===================================================================== */

/** First initial + last initial, for the avatar chip. */
function initials(string $name): string
{
    $parts = preg_split('/\s+/', trim($name)) ?: [];
    $first = mb_substr($parts[0] ?? '', 0, 1);
    $last  = count($parts) > 1 ? mb_substr(end($parts), 0, 1) : '';
    return mb_strtoupper($first . $last);
}

/* =====================================================================
   MONEY — invoices
   ===================================================================== */

/** Round half up to cents, the way the paper invoices were checked. */
function money_round(float $v): float
{
    return round($v + 0.0, 2, PHP_ROUND_HALF_UP);
}

/** "4,830.00" */
function fmt_money(float $v): string
{
    return number_format($v, 2, '.', ',');
}

/**
 * Invoice figures for a number of hours.
 * GST is charged on labour only.
 *
 * @return array{hours:float, rate:float, gst_rate:float, subtotal:float, gst:float, total:float}
 */
function invoice_figures(float $hours, float $rate, float $gstRate): array
{
    $subtotal = money_round($hours * $rate);
    $gst      = money_round($subtotal * $gstRate / 100);
    return [
        'hours'    => round($hours, 2),
        'rate'     => $rate,
        'gst_rate' => $gstRate,
        'subtotal' => $subtotal,
        'gst'      => $gst,
        'total'    => money_round($subtotal + $gst),
    ];
}

/** 5071 -> "Five thousand seventy-one" (0 … 999,999,999). */
function number_words(int $n): string
{
    $ones = ['zero','one','two','three','four','five','six','seven','eight','nine','ten',
             'eleven','twelve','thirteen','fourteen','fifteen','sixteen','seventeen','eighteen','nineteen'];
    $tens = ['', '', 'twenty','thirty','forty','fifty','sixty','seventy','eighty','ninety'];

    $under1000 = static function (int $n) use ($ones, $tens): string {
        $out = [];
        if ($n >= 100) {
            $out[] = $ones[intdiv($n, 100)] . ' hundred';
            $n %= 100;
        }
        if ($n >= 20) {
            $out[] = $tens[intdiv($n, 10)] . ($n % 10 ? '-' . $ones[$n % 10] : '');
        } elseif ($n > 0) {
            $out[] = $ones[$n];
        }
        return implode(' ', $out);
    };

    if ($n === 0) {
        return 'Zero';
    }
    $parts = [];
    foreach ([1_000_000 => 'million', 1_000 => 'thousand', 1 => ''] as $size => $word) {
        if ($n >= $size) {
            $chunk = intdiv($n, $size);
            $n    %= $size;
            $parts[] = trim($under1000($chunk) . ' ' . $word);
        }
    }
    return ucfirst(implode(' ', $parts));
}

/** 5071.50 -> "Five thousand seventy-one Canadian dollars and fifty cents." */
function money_words(float $amount): string
{
    $cents   = (int) round($amount * 100);
    $dollars = intdiv($cents, 100);
    $c       = $cents % 100;
    return number_words($dollars) . ' Canadian dollar' . ($dollars === 1 ? '' : 's')
         . ' and ' . ($c === 0 ? 'zero' : lcfirst(number_words($c))) . ' cent' . ($c === 1 ? '' : 's') . '.';
}

/* =====================================================================
   PROJECT DEFAULTS — the "usual shift" used to auto-fill a week
   ===================================================================== */

/** Day indexes (0 = Sunday … 6 = Saturday) the project normally works. */
function project_days(?string $csv): array
{
    $days = array_filter(array_map('trim', explode(',', (string) $csv)), 'is_numeric');
    return array_values(array_unique(array_map('intval', $days)));
}

/** Rate for a project: its own override, else the client's rate. */
function project_rate(array $p): ?float
{
    if (isset($p['hourly_rate']) && $p['hourly_rate'] !== null && $p['hourly_rate'] !== '') {
        return (float) $p['hourly_rate'];
    }
    if (isset($p['client_rate']) && $p['client_rate'] !== null && $p['client_rate'] !== '') {
        return (float) $p['client_rate'];
    }
    return null;
}

/** Marks the active item in the portal nav. */
function nav_active(string $file): string
{
    return basename($_SERVER['SCRIPT_NAME']) === $file ? ' is-current' : '';
}
