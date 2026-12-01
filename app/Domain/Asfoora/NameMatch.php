<?php

namespace App\Domain\Asfoora;

use Illuminate\Support\Facades\DB;

/**
 * Live 2026-12-01: an Aman sheet photo of 8 customers - she searched each name letter by letter and missed
 * «ناديه» for «نادية», «عبد الستار» for «عبدالستار», and her reading «شبيه» / «معاذ» for «شيبه» / «معتز».
 * Names are compared word by word after the usual spelling differences are evened out, and a word one letter
 * off (or two letters swapped) still counts.
 */
class NameMatch
{
    public static function normalize(string $name): string
    {
        $t = preg_replace('/[\x{064B}-\x{0652}\x{0640}]/u', '', $name);
        $t = strtr($t, ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ٱ' => 'ا', 'ة' => 'ه', 'ى' => 'ي', 'ؤ' => 'و', 'ئ' => 'ي']);
        $t = preg_replace('/[^\p{L}\s]/u', ' ', $t);
        // «عبد الستار» = «عبدالستار», «ابو سريع» = «ابوسريع»
        $t = preg_replace('/(?<!\p{L})(عبد|ابو)\s+/u', '$1', $t);

        return trim(preg_replace('/\s+/u', ' ', $t));
    }

    /** @return list<string> */
    private static function words(string $name): array
    {
        return array_values(array_filter(explode(' ', self::normalize($name))));
    }

    private static function same(string $a, string $b): bool
    {
        if ($a === $b) {
            return true;
        }
        $la = mb_strlen($a);
        if ($la < 4 || abs($la - mb_strlen($b)) > 1) {
            return false;
        }
        $chars = fn ($s) => preg_split('//u', $s, -1, PREG_SPLIT_NO_EMPTY);
        [$x, $y] = [$chars($a), $chars($b)];
        // two letters swapped («شبيه» / «شيبه»)
        if (count($x) === count($y)) {
            $diff = array_keys(array_diff_assoc($x, $y));
            if (count($diff) === 2 && $diff[1] === $diff[0] + 1 && $x[$diff[0]] === $y[$diff[1]] && $x[$diff[1]] === $y[$diff[0]]) {
                return true;
            }
        }

        return self::distance($x, $y) <= 1;
    }

    private static function distance(array $x, array $y): int
    {
        $prev = range(0, count($y));
        foreach ($x as $i => $cx) {
            $cur = [$i + 1];
            foreach ($y as $j => $cy) {
                $cur[] = min($prev[$j + 1] + 1, $cur[$j] + 1, $prev[$j] + ($cx === $cy ? 0 : 1));
            }
            $prev = $cur;
        }

        return end($prev);
    }

    /** share of the asked name's words found in the candidate, in order-free match */
    public static function score(string $asked, string $candidate): float
    {
        $q = self::words($asked);
        $c = self::words($candidate);
        if ($q === [] || $c === []) {
            return 0.0;
        }
        $hit = 0;
        foreach ($q as $w) {
            foreach ($c as $k => $cw) {
                if (self::same($w, $cw)) {
                    $hit++;
                    unset($c[$k]);

                    break;
                }
            }
        }

        return round($hit / count($q), 2);
    }

    /**
     * Each name against every live request.
     *
     * @param  list<string>  $names
     */
    public static function find(array $names): array
    {
        $statuses = \App\Filament\Resources\DeliveryResource::STATUS_LABELS;
        $staff = \App\Models\Staff::pluck('name', 'id');
        $rows = DB::table('installment_requests')->whereNull('deleted_at')->where(fn ($q) => $q->whereNull('request_type')->orWhere('request_type', '!=', 'fake'))
            ->get(['id', 'applicant_name', 'applicant_phone', 'status', 'staff_id', 'installment_type', 'created_at']);
        $out = [];
        foreach (array_slice(array_values(array_filter(array_map('strval', $names))), 0, 100) as $name) {
            $first = self::words($name)[0] ?? '';
            $hits = [];
            foreach ($rows as $r) {
                $words = self::words((string) $r->applicant_name);
                // the first name must be there (or close to the first word: a misread «معاذ» for «معتز»),
                // else «محمد ...» matches half the list
                $chars = fn ($w) => preg_split('//u', $w, -1, PREG_SPLIT_NO_EMPTY);
                $firstOk = $first !== '' && (collect($words)->contains(fn ($w) => self::same($first, $w))
                    || ($words !== [] && self::distance($chars($first), $chars($words[0])) <= 2));
                if (! $firstOk) {
                    continue;
                }
                $score = self::score($name, (string) $r->applicant_name);
                if ($score >= 0.6) {
                    $hits[] = ['id' => $r->id, 'name' => trim((string) $r->applicant_name), 'score' => $score, 'status' => $statuses[$r->status] ?? $r->status,
                        'status_code' => $r->status, 'employee' => $staff[$r->staff_id] ?? null, 'system' => $r->installment_type, 'uploaded' => substr((string) $r->created_at, 0, 10)];
                }
            }
            usort($hits, fn ($a, $b) => [$b['score'], $b['uploaded']] <=> [$a['score'], $a['uploaded']]);
            $hits = array_slice($hits, 0, 4);
            $sure = $hits !== [] && $hits[0]['score'] >= 0.75 && (count($hits) === 1 || $hits[1]['score'] < $hits[0]['score']);
            $out[] = ['asked' => $name, 'match' => $sure ? $hits[0] : null, 'candidates' => $sure ? [] : $hits,
                'verdict' => $sure ? 'found' : ($hits ? 'several or unsure - ask him which' : 'not in the system')];
        }

        return ['results' => $out, 'found' => count(array_filter($out, fn ($o) => $o['match'])), 'asked' => count($out)];
    }
}
