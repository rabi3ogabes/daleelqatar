<?php

declare(strict_types=1);

namespace App\Support\Enrichment;

use App\Models\BusinessSuggestion;
use App\Models\User;
use App\Support\Deadline;
use App\Support\Directory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Reviewing many suggestions at once: the fields ticked on a page, or every
 * matching suggestion (minus the rows unticked) for the chosen kinds of field.
 *
 * Exactness rules: a field is applied only after it is checked again on the
 * server; in "all matching" mode only fields at or above the chosen confidence
 * are taken and a low-confidence one (a value Google shows differently, an
 * unconfirmed WhatsApp) never is; listings an owner manages and places closed
 * on Google Maps are left for a one-by-one review and reported. Fields not
 * chosen stay waiting in the same suggestion: nothing is dropped.
 */
final class SuggestionReview
{
    public const CONFIDENCE = ['high' => 3, 'medium' => 2, 'low' => 1];

    public const SOURCES = ['google', 'website', 'ai', 'directory', 'inferred', 'email'];

    public function __construct(private readonly SuggestionApplier $applier) {}

    /** Pending suggestions that still hold something, with the page's filters. */
    public function query(?string $search = null, ?string $field = null, ?string $source = null): Builder
    {
        $query = BusinessSuggestion::query()->pending()
            ->whereRaw("fields::jsonb not in ('{}'::jsonb, '[]'::jsonb)")
            ->whereHas('business', fn (Builder $b) => $b->whereNull('deleted_at'));

        if ($field !== null && in_array($field, Enricher::FIELD_ORDER, true)) {
            $query->whereRaw('jsonb_exists(fields::jsonb, ?)', [$field]);
        }
        if ($source !== null && in_array($source, self::SOURCES, true)) {
            $query->whereRaw("exists (select 1 from jsonb_each(fields::jsonb) f where f.value ->> 'source' = ?)", [$source]);
        }
        $search = trim((string) $search);
        if ($search !== '') {
            $like = '%'.addcslashes(mb_substr($search, 0, 80), '%_\\').'%';
            $query->whereHas('business', fn (Builder $b) => $b->where('name_en', 'ILIKE', $like)->orWhere('name_ar', 'ILIKE', $like));
        }

        return $query;
    }

    /**
     * Why a whole suggestion is left for a one-by-one review in bulk, or null.
     */
    public static function blockedReason(BusinessSuggestion $suggestion): ?string
    {
        if ($suggestion->business?->owner_id !== null) {
            return 'owner';
        }
        if (data_get($suggestion->match, 'status') === 'CLOSED_PERMANENTLY') {
            return 'closed';
        }

        return null;
    }

    /**
     * One step of a bulk action.
     *
     * @param  'approve'|'reject'  $action
     * @param  list<int>|null  $ids  the chosen rows, or null for "all matching"
     * @param  list<int>  $except  rows left out in "all matching" mode
     * @param  list<string>  $kinds  the kinds of field to act on ("all matching" mode; empty = every kind)
     * @param  array<int|string, list<string>>  $picks  suggestion id => the fields ticked on the page (rows mode)
     * @param  array<int|string, array<string, string>>  $edits  suggestion id => field => the admin's edited value
     * @param  array{q?: ?string, field?: ?string, source?: ?string}  $filters
     * @return array{processed: int, listings: int, fields: int, failed: list<array{id: int, name: ?string, field: string, error: string}>, skipped: list<array{id: int, name: ?string, reason: string}>, cursor: int, remaining: int, finished: bool}
     */
    public function run(string $action, ?array $ids, array $except, array $kinds, string $minConfidence, array $picks, array $edits, int $cursor, User $by, array $filters = [], float $seconds = 20.0): array
    {
        $started = microtime(true);
        $base = $this->query($filters['q'] ?? null, $filters['field'] ?? null, $filters['source'] ?? null)
            ->when($ids !== null, fn ($q) => $q->whereIn('id', $ids))
            ->when($ids === null && $except !== [], fn ($q) => $q->whereNotIn('id', $except));
        $minimum = self::CONFIDENCE[$minConfidence] ?? self::CONFIDENCE['high'];

        $result = ['processed' => 0, 'listings' => 0, 'fields' => 0, 'failed' => [], 'skipped' => []];
        do {
            $batch = (clone $base)->where('id', '>', $cursor)->orderBy('id')->limit(50)->get(['id']);
            foreach ($batch as $row) {
                $cursor = $row->id;
                $result['processed']++;
                try {
                    $this->one($action, $row->id, $ids === null, $kinds, $minimum, $picks[$row->id] ?? $picks[(string) $row->id] ?? null,
                        $edits[$row->id] ?? $edits[(string) $row->id] ?? [], $by, $result);
                } catch (HttpException) {
                    // Reviewed meanwhile (another admin or tab): nothing to do.
                }
                if (microtime(true) - $started > $seconds || ! Deadline::has(8)) {
                    break 2;
                }
            }
        } while ($batch->count() === 50);

        $remaining = (clone $base)->where('id', '>', $cursor)->count();
        if ($result['fields'] > 0) {
            Directory::flushCounts();
        }

        return $result + ['cursor' => $cursor, 'remaining' => $remaining, 'finished' => $remaining === 0];
    }

    /**
     * The fields of a suggestion that one bulk action takes.
     *
     * @param  list<string>|null  $picked  ticked on the page (rows mode), or null
     * @return list<string>
     */
    public static function chosen(BusinessSuggestion $suggestion, bool $allMatching, array $kinds, int $minimum, ?array $picked): array
    {
        $fields = (array) $suggestion->fields;
        if (! $allMatching && $picked !== null) {
            // What the admin ticked, field by field, is taken as it is.
            return array_values(array_intersect($picked, array_keys($fields)));
        }
        $out = [];
        foreach ($fields as $field => $f) {
            if ($kinds !== [] && ! in_array($field, $kinds, true)) {
                continue;
            }
            $level = self::CONFIDENCE[$f['confidence'] ?? 'low'] ?? 1;
            if ($level >= max(2, $minimum)) {
                $out[] = $field;
            }
        }

        return $out;
    }

    private function one(string $action, int $id, bool $allMatching, array $kinds, int $minimum, ?array $picked, array $edits, User $by, array &$result): void
    {
        DB::transaction(function () use ($action, $id, $allMatching, $kinds, $minimum, $picked, $edits, $by, &$result) {
            // Re-read under a lock: two admins (or two tabs) never act on the same row twice.
            $fresh = BusinessSuggestion::query()->with('business:id,name_en,owner_id,deleted_at')->lockForUpdate()->find($id);
            if (! $fresh || ! $fresh->isPending()) {
                return;
            }
            $fields = self::chosen($fresh, $allMatching, $kinds, $minimum, $picked);
            if ($fields === []) {
                return;
            }
            if ($action === 'reject') {
                $this->applier->rejectSome($fresh, $fields, $by);
                $result['listings']++;
                $result['fields'] += count($fields);

                return;
            }
            if (($reason = self::blockedReason($fresh)) !== null) {
                $result['skipped'][] = ['id' => $fresh->id, 'name' => $fresh->business?->name_en, 'reason' => $reason];

                return;
            }

            $approved = [];
            foreach ($fields as $field) {
                $edited = $edits[$field] ?? null;
                $approved[$field] = is_string($edited) && trim($edited) !== '' ? trim($edited) : null;
            }
            $outcome = $this->applier->applySome($fresh, $approved, $by);
            if ($outcome['applied'] !== []) {
                $result['listings']++;
                $result['fields'] += count($outcome['applied']);
            }
            foreach ($outcome['failed'] as $field => $error) {
                $result['failed'][] = ['id' => $fresh->id, 'name' => $fresh->business?->name_en, 'field' => $field, 'error' => $error];
            }
        });
    }
}
