<?php

namespace App\Services\Picnic;

use Illuminate\Support\Carbon;

/** What was spent at Picnic, worked out from the orders of the account. */
class Spending
{
    private const MONTHS = 12;

    /**
     * @param  list<array{at: string, cents: int|null}>  $deliveries
     * @return array<string, mixed>
     */
    public static function summary(array $deliveries, Carbon $now): array
    {
        usort($deliveries, fn (array $a, array $b) => strtotime($a['at']) <=> strtotime($b['at']));
        $known = array_filter($deliveries, fn (array $delivery) => $delivery['cents'] !== null);

        $first = $now->copy()->startOfMonth()->subMonths(self::MONTHS - 1);
        $months = [];
        for ($i = 0; $i < self::MONTHS; $i++) {
            $months[$first->copy()->addMonths($i)->format('Y-m')] = 0;
        }
        foreach ($known as ['at' => $at, 'cents' => $cents]) {
            $month = substr($at, 0, 7); // Picnic gives local time
            if (isset($months[$month])) {
                $months[$month] += $cents;
            }
        }

        $since = $now->copy()->subMonths(self::MONTHS)->getTimestamp();
        $year = array_values(array_filter($deliveries, fn (array $delivery) => strtotime($delivery['at']) >= $since));
        $amounts = array_filter(array_column($year, 'cents'), is_int(...));
        $days = count($year) > 1 ? (strtotime(end($year)['at']) - strtotime($year[0]['at'])) / 86400 / (count($year) - 1) : null;

        return [
            'deliveries' => count($deliveries),
            'total_cents' => array_sum(array_column($known, 'cents')),
            'average_cents' => $amounts === [] ? null : (int) round(array_sum($amounts) / count($amounts)),
            'every_days' => $days === null ? null : max(1, (int) round($days)),
            'unknown' => count($deliveries) - count($known),
            'months' => array_map(fn (string $month, int $cents) => ['month' => $month, 'cents' => $cents], array_keys($months), $months),
        ];
    }
}
