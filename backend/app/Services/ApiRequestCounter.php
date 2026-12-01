<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Compteur de requêtes API-Football par jour (UTC, comme la remise à zéro du quota du fournisseur) et par type
 * (« fixtures (live) », « fixtures/statistics », « odds/live bet=23 »…). Alimenté par les événements du client HTTP de
 * Laravel : toutes les requêtes vers l’adresse API-Football configurée sont comptées, quel que soit l’appelant. Une
 * réponse reçue compte comme une requête ; un échec de connexion est compté à part. Le compteur ne bloque jamais un
 * scan : une erreur d’écriture est ignorée.
 */
final class ApiRequestCounter
{
    public const FAILURE_SUFFIX = ' (échec de connexion)';

    public function record(string $url, bool $failed = false): void
    {
        $type = self::type($url, (string) config('services.football_api.base_url'));
        if ($type === null) {
            return;
        }

        try {
            $now = CarbonImmutable::now('UTC');
            DB::table('api_request_counts')->upsert(
                [['day' => $now->toDateString(), 'type' => mb_substr($type.($failed ? self::FAILURE_SUFFIX : ''), 0, 96), 'requests' => 1, 'created_at' => $now, 'updated_at' => $now]],
                ['day', 'type'],
                ['requests' => DB::raw('requests + 1'), 'updated_at' => $now],
            );
        } catch (Throwable) {
            // Le compteur est une mesure : il ne doit jamais interrompre un appel au fournisseur.
        }
    }

    /**
     * Type d’une requête vers API-Football, null pour toute autre adresse (Telegram, autre fournisseur).
     */
    public static function type(string $url, string $baseUrl): ?string
    {
        $base = rtrim($baseUrl, '/');
        if ($base === '' || ! str_starts_with($url, $base.'/')) {
            return null;
        }

        $path = trim((string) parse_url(substr($url, strlen($base)), PHP_URL_PATH), '/');
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        return ($path === '' ? '/' : $path)
            .(isset($query['live']) ? ' (live)' : '')
            .(isset($query['ids']) ? ' (ids)' : '')
            .(isset($query['bet']) && is_scalar($query['bet']) ? ' bet='.$query['bet'] : '');
    }

    /**
     * Requêtes par jour, du plus récent au plus ancien : total, échecs de connexion et détail par type. Sans période, les
     * 14 derniers jours.
     *
     * @return list<array{day: string, total: int, failures: int, byType: array<string, int>}>
     */
    public function days(?string $from = null, ?string $to = null): array
    {
        $from ??= CarbonImmutable::now('UTC')->subDays(13)->toDateString();
        $rows = DB::table('api_request_counts')
            ->where('day', '>=', $from)
            ->when($to !== null, fn ($query) => $query->where('day', '<=', $to))
            ->orderByDesc('day')
            ->orderByDesc('requests')
            ->get(['day', 'type', 'requests']);

        $days = [];
        foreach ($rows as $row) {
            $day = substr((string) $row->day, 0, 10);
            $days[$day] ??= ['day' => $day, 'total' => 0, 'failures' => 0, 'byType' => []];
            $failed = str_ends_with($row->type, self::FAILURE_SUFFIX);
            $days[$day][$failed ? 'failures' : 'total'] += (int) $row->requests;
            $days[$day]['byType'][$row->type] = (int) $row->requests;
        }

        return array_values($days);
    }
}
