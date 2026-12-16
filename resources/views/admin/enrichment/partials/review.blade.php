{{-- Bulk review of waiting suggestions. Expects $items (paginator of suggestions), $reviewFilters. --}}
@php
    use App\Support\Enrichment\Enricher;
    use App\Support\Enrichment\SuggestionReview;
    use Illuminate\Support\Str;

    $editable = ['name_ar', 'phone', 'whatsapp', 'website', 'email', 'address_en', 'address_ar', 'tagline_en', 'tagline_ar', 'location'];
    $display = function (string $key, array $f): array {
        $v = $f['value'] ?? null;
        $text = match ($key) {
            'location' => is_array($v) ? ($v['lat'] ?? '').', '.($v['lng'] ?? '') : (string) $v,
            'google_place' => __('enrichment.open_in_maps'),
            'opening_hours' => implode(' · ', array_slice((array) ($v['lines'] ?? []), 0, 2)).(count((array) ($v['lines'] ?? [])) > 2 ? ' …' : ''),
            'services' => trans_choice('enrichment.bulk_review.services_count', count((array) $v), ['count' => count((array) $v)]),
            'social' => implode(', ', array_map('ucfirst', array_keys((array) $v))),
            'category' => (string) (is_array($v) ? ($v['label'] ?? '') : $v),
            'extra_phones', 'extra_emails' => implode(', ', (array) $v),
            'logo' => __('enrichment.bulk_review.logo_found'),
            default => is_scalar($v) ? (string) $v : '',
        };
        $link = match ($key) {
            'website' => is_string($v) ? $v : null,
            'google_place' => is_array($v) ? ($v['maps_url'] ?? null) : null,
            'location' => is_array($v) && isset($v['lat']) ? 'https://www.google.com/maps?q='.$v['lat'].','.$v['lng'] : null,
            'logo' => is_string($v) ? $v : null,
            default => null,
        };
        $current = $f['current'] ?? null;
        $current = is_array($current) ? (isset($current['lat']) ? $current['lat'].', '.$current['lng'] : null) : (filled($current) ? (string) $current : null);

        return ['text' => Str::limit($text, 160), 'full' => $key === 'location' ? $text : (is_scalar($v) ? (string) $v : null), 'link' => $link, 'current' => $current ? Str::limit($current, 80) : null];
    };

    $rows = $items->getCollection()->map(function ($s) use ($display, $editable) {
        $fields = [];
        foreach ((array) $s->fields as $key => $f) {
            $d = $display($key, (array) $f);
            $fields[] = [
                'key' => $key,
                'label' => __('enrichment.fields.'.$key),
                'text' => $d['text'],
                'full' => $d['full'],
                'link' => $d['link'],
                'current' => $d['current'],
                'conf' => in_array($f['confidence'] ?? null, ['high', 'medium', 'low'], true) ? $f['confidence'] : 'low',
                'source' => $f['source'] ?? '',
                'note' => ! empty($f['note']) ? __('enrichment.notes.'.$f['note'], (array) ($f['note_params'] ?? [])) : null,
                'editable' => in_array($key, $editable, true),
                'rtl' => str_ends_with($key, '_ar'),
            ];
        }

        return [
            'id' => $s->id,
            'name' => (string) $s->business?->name_en,
            'nameAr' => (string) $s->business?->name_ar,
            'meta' => collect([$s->business?->category?->t('name'), $s->business?->municipality?->t('name')])->filter()->implode(' · '),
            'blocked' => SuggestionReview::blockedReason($s),
            'score' => $s->match_confidence,
            'url' => route('admin.enrichment.show', $s),
            'fields' => $fields,
        ];
    })->values();

    $kinds = collect($rows)->flatMap(fn ($r) => array_column($r['fields'], 'key'))->countBy()->sortKeysUsing(fn ($a, $b) => array_search($a, Enricher::FIELD_ORDER) <=> array_search($b, Enricher::FIELD_ORDER));
    $cfg = [
        'url' => route('admin.enrichment.review'),
        'total' => $items->total(),
        'rows' => $rows,
        'kinds' => $kinds->map(fn ($n, $k) => ['key' => $k, 'label' => __('enrichment.fields.'.$k), 'count' => $n])->values(),
        'filters' => ['q' => $reviewFilters['q'] ?: null, 'field' => $reviewFilters['field'], 'source' => $reviewFilters['source']],
        'labels' => trans('enrichment.fields'),
        'i18n' => trans('enrichment.bulk_review'),
    ];
@endphp
<div x-data="suggestionReview(@js($cfg))" @keydown.window.escape="busy || clear()">
    {{-- Filters --}}
    <form method="GET" action="{{ route('admin.enrichment.index') }}" class="flex flex-wrap items-end gap-3 border-b border-navy-50 p-4">
        <input type="hidden" name="tab" value="pending">
        <x-form.input name="q" :value="$reviewFilters['q']" :label="__('common.search')" icon="search" class="w-full sm:w-64" :placeholder="__('enrichment.bulk_review.search_placeholder')" />
        <x-form.select name="field" :label="__('enrichment.bulk_review.has_field')" :value="$reviewFilters['field']" :placeholder="__('common.all')"
            :options="collect(Enricher::FIELD_ORDER)->mapWithKeys(fn ($f) => [$f => __('enrichment.fields.'.$f)])->all()" />
        <x-form.select name="source" :label="__('enrichment.bulk_review.source')" :value="$reviewFilters['source']" :placeholder="__('common.all')"
            :options="collect(SuggestionReview::SOURCES)->mapWithKeys(fn ($s) => [$s => __('enrichment.sources.'.$s)])->all()" />
        <x-form.select name="per_page" :label="__('enrichment.bulk_review.per_page')" :value="$reviewFilters['per_page']"
            :options="collect(\App\Http\Controllers\Admin\EnrichmentController::PAGE_SIZES)->mapWithKeys(fn ($n) => [$n => $n])->all()" />
        <button class="btn btn-primary" data-no-busy><x-icon name="filter" class="size-4" />{{ __('common.apply') }}</button>
        @if($reviewFilters['q'] || $reviewFilters['field'] || $reviewFilters['source'])<a href="{{ route('admin.enrichment.index', ['tab' => 'pending']) }}" class="btn btn-ghost">{{ __('common.reset') }}</a>@endif
    </form>

    @if($items->isEmpty())
        <div class="p-5"><x-empty-state icon="sparkles" :title="__('enrichment.empty.pending')" :text="$reviewFilters['q'] || $reviewFilters['field'] || $reviewFilters['source'] ? __('enrichment.bulk_review.no_match') : __('enrichment.empty.pending_text')" /></div>
    @else
        {{-- What a bulk action takes --}}
        <div class="space-y-3 border-b border-navy-50 bg-navy-50/40 px-4 py-3">
            <div class="flex flex-wrap items-center gap-2">
                <span class="text-xs font-semibold text-muted-strong">{{ __('enrichment.bulk_review.kinds') }}</span>
                <template x-for="k in cfg.kinds" :key="k.key">
                    <button type="button" @click="toggleKind(k.key)" :disabled="busy" :aria-pressed="kindOn(k.key).toString()"
                        class="inline-flex items-center gap-1.5 rounded-full border px-2.5 py-1 text-xs font-medium transition"
                        :class="kindOn(k.key) ? 'border-navy-900 bg-navy-900 text-white' : 'border-navy-200 bg-white text-muted-strong line-through decoration-navy-300'">
                        <span x-text="k.label"></span><span class="rounded-full px-1 text-[0.65rem] tabular-nums" :class="kindOn(k.key) ? 'bg-white/20' : 'bg-navy-100'" x-text="k.count"></span>
                    </button>
                </template>
            </div>
            <div class="flex flex-wrap items-center gap-3 text-xs text-muted-strong">
                <label class="inline-flex items-center gap-2">
                    <span class="font-semibold">{{ __('enrichment.bulk_review.confidence') }}</span>
                    <select class="select h-8 py-0 text-xs" x-model="confidence" @change="retick()" :disabled="busy">
                        <option value="high">{{ __('enrichment.bulk_review.high_only') }}</option>
                        <option value="medium">{{ __('enrichment.bulk_review.high_medium') }}</option>
                    </select>
                </label>
                <span class="flex items-center gap-1.5"><x-icon name="shield-check" class="size-4 text-success" />{{ __('enrichment.bulk_review.safety') }}</span>
            </div>
        </div>

        {{-- "Select all matching" banner --}}
        <div class="border-b border-gold-200 bg-gold-50/70 px-4 py-2.5 text-sm text-navy-900" x-show="pageAll && cfg.total > cfg.rows.length && !allMatching" x-cloak>
            <span x-text="t('page_selected').replace(':count', cfg.rows.length)"></span>
            <button type="button" class="ms-1 font-semibold text-gold-800 underline-offset-2 hover:underline" @click="selectAllMatching()" x-text="t('select_all').replace(':count', cfg.total.toLocaleString())"></button>
        </div>
        <div class="border-b border-gold-200 bg-gold-50/70 px-4 py-2.5 text-sm text-navy-900" x-show="allMatching" x-cloak>
            <span class="font-semibold" x-text="t('all_selected').replace(':count', count.toLocaleString())"></span>
            <span class="text-xs text-muted-strong" x-text="t('all_rule')"></span>
            <button type="button" class="ms-1 font-semibold text-gold-800 underline-offset-2 hover:underline" @click="clear()">{{ __('enrichment.bulk_review.clear') }}</button>
        </div>

        <ul class="divide-y divide-navy-50">
            <li class="flex items-center gap-3 bg-white px-4 py-2 text-xs font-semibold text-muted-strong">
                <input type="checkbox" class="checkbox" :checked="pageAll" x-effect="$el.indeterminate = pageSome && !pageAll" @change="togglePage($event.target.checked)" :disabled="busy" aria-label="{{ __('enrichment.bulk_review.select_page') }}">
                <span class="flex-1">{{ __('enrichment.bulk_review.select_page_hint') }}</span>
                <button type="button" class="btn btn-sm btn-outline" @click="tickAll(true)" :disabled="busy"><x-icon name="circle-check" class="size-4" />{{ __('enrichment.bulk_review.tick_all') }}</button>
                <button type="button" class="btn btn-sm btn-ghost" x-show="pageSome" x-cloak @click="tickAll(false)" :disabled="busy">{{ __('enrichment.bulk_review.untick_all') }}</button>
            </li>
            <template x-for="(row, index) in cfg.rows" :key="row.id">
                <li class="px-4 py-3 transition" :class="rowClass(row)">
                    <div class="flex items-start gap-3">
                        <input type="checkbox" class="checkbox mt-1" :checked="isSelected(row.id)" @click="toggle(row.id, index, $event)" :disabled="busy || !!done[row.id]" :aria-label="row.name">
                        <div class="min-w-0 flex-1">
                            <div class="flex flex-wrap items-center gap-x-2 gap-y-1">
                                <a :href="row.url" class="font-semibold text-navy-900 hover:text-gold-700" dir="ltr" x-text="row.name"></a>
                                <span class="text-xs text-muted" dir="rtl" x-show="row.nameAr" x-text="row.nameAr"></span>
                                <span class="text-xs text-muted" x-text="row.meta"></span>
                                <span class="badge badge-info" x-show="row.score !== null" x-text="t('match').replace(':score', row.score)"></span>
                                <span class="badge badge-warning" x-show="row.blocked === 'owner'" x-text="t('blocked_owner')"></span>
                                <span class="badge badge-danger" x-show="row.blocked === 'closed'" x-text="t('blocked_closed')"></span>
                                <span class="badge badge-success" x-show="done[row.id]" x-text="done[row.id]"></span>
                            </div>
                            <div class="mt-2 flex flex-wrap gap-1.5">
                                <template x-for="f in row.fields" :key="f.key">
                                    <div class="group relative max-w-full">
                                        <template x-if="editing === row.id + ':' + f.key">
                                            <span class="inline-flex items-center gap-1 rounded-lg border border-gold-400 bg-white px-2 py-1">
                                                <span class="text-[0.7rem] font-semibold text-muted-strong" x-text="f.label"></span>
                                                <input type="text" class="w-64 max-w-[60vw] border-0 p-0 text-sm focus:ring-0" :dir="f.rtl ? 'rtl' : 'ltr'" :value="value(row, f)"
                                                    x-init="$nextTick(() => $el.focus())" @keydown.enter.prevent="saveEdit(row, f, $event.target.value)" @blur="saveEdit(row, f, $event.target.value)" @keydown.escape.stop="editing = null">
                                            </span>
                                        </template>
                                        <template x-if="editing !== row.id + ':' + f.key">
                                            <button type="button" @click="toggleField(row, f)" :disabled="busy || !!done[row.id]" :title="f.note || ''"
                                                class="inline-flex max-w-full items-start gap-1.5 rounded-lg border px-2 py-1 text-start text-xs transition"
                                                :class="chipClass(row, f)">
                                                <span class="mt-0.5 flex size-3.5 shrink-0 items-center justify-center rounded border"
                                                    :class="ticked(row, f) ? 'border-navy-900 bg-navy-900 text-white' : 'border-navy-300 bg-white'"><x-icon name="check" class="size-2.5" x-show="ticked(row, f)" /></span>
                                                <span class="min-w-0">
                                                    <span class="font-semibold" x-text="f.label"></span>
                                                    <span class="ms-1 rounded px-1 text-[0.6rem] font-bold uppercase" :class="{'bg-success-soft text-success': f.conf === 'high', 'bg-warning-soft text-warning': f.conf === 'medium', 'bg-danger-soft text-danger': f.conf === 'low'}" x-text="t('conf_' + f.conf)"></span>
                                                    <span class="block break-words text-navy-800" :dir="f.rtl ? 'rtl' : 'ltr'" x-text="value(row, f)"></span>
                                                    <span class="block text-[0.65rem] text-muted" x-show="f.current" x-text="t('now') + ' \u2068' + f.current + '\u2069'"></span>
                                                    <span class="block text-[0.65rem] font-semibold text-gold-800" x-show="isEdited(row, f)" x-text="t('edited')"></span>
                                                </span>
                                            </button>
                                        </template>
                                        <span class="absolute -end-1 -top-1 hidden gap-0.5 group-hover:flex group-focus-within:flex [@media(hover:none)]:flex" x-show="editing !== row.id + ':' + f.key && !done[row.id]">
                                            <button type="button" x-show="f.editable" @click="startEdit(row, f)" class="flex size-5 items-center justify-center rounded-full bg-gold-400 text-navy-950 shadow" :title="t('edit')"><x-icon name="pencil" class="size-3" /></button>
                                            <a x-show="f.link" :href="f.link" target="_blank" rel="noopener noreferrer nofollow" class="flex size-5 items-center justify-center rounded-full bg-navy-900 text-white shadow" :title="t('open_link')"><x-icon name="external-link" class="size-3" /></a>
                                        </span>
                                    </div>
                                </template>
                            </div>
                            <p class="mt-1.5 text-xs text-danger" x-show="errors[row.id]" x-text="errors[row.id]" x-cloak></p>
                        </div>
                        <a :href="row.url" class="btn btn-ghost btn-sm shrink-0" :title="t('open')"><x-icon name="external-link" class="size-4" /><span class="sr-only" x-text="t('open')"></span></a>
                    </div>
                </li>
            </template>
        </ul>
        <div class="px-5 pb-28">{{ $items->links() }}</div>

        {{-- Floating action bar --}}
        <div class="fixed inset-x-0 bottom-4 z-40 flex justify-center px-4" x-show="count > 0 || busy || summary" x-cloak
            x-transition:enter="transition ease-out duration-200" x-transition:enter-start="translate-y-4 opacity-0" x-transition:enter-end="translate-y-0 opacity-100">
            <div class="max-h-[60vh] w-full max-w-3xl overflow-y-auto rounded-2xl bg-navy-900 p-3 text-white shadow-2xl ring-1 ring-gold-400/30 sm:p-4" role="region" aria-label="{{ __('enrichment.bulk_review.bar_label') }}" aria-live="polite">
                <template x-if="busy">
                    <div>
                        <div class="flex items-center justify-between gap-3 text-sm">
                            <span class="flex items-center gap-2"><x-icon name="loader-circle" class="size-4 animate-spin text-gold-300" /><span x-text="action === 'approve' ? t('approving') : t('rejecting')"></span></span>
                            <span class="tabular-nums text-white/70"><span x-text="progress.processed.toLocaleString()"></span> / <span x-text="progress.total.toLocaleString()"></span></span>
                        </div>
                        <div class="mt-2 h-2 overflow-hidden rounded-full bg-white/10"><div class="h-full rounded-full bg-gradient-to-r from-gold-400 to-gold-600 transition-all duration-300" :style="`width: ${percent}%`"></div></div>
                        <div class="mt-2 flex justify-end"><button type="button" class="text-xs font-semibold text-white/70 hover:text-white" @click="stopping = true" x-show="!stopping">{{ __('enrichment.bulk.stop') }}</button></div>
                    </div>
                </template>
                <template x-if="!busy && summary">
                    <div class="text-sm">
                        <p class="flex items-center gap-2 font-semibold"><x-icon name="circle-check" class="size-5 text-gold-300" /><span x-text="summary.text"></span></p>
                        <template x-if="summary.skipped.length">
                            <div class="mt-3">
                                <p class="text-xs font-semibold text-gold-200" x-text="t('skipped_title')"></p>
                                <ul class="mt-1 space-y-0.5 text-xs text-white/80">
                                    <template x-for="s in summary.skipped" :key="'s' + s.id"><li><span class="font-semibold" x-text="s.name"></span> — <span x-text="t('blocked_' + s.reason)"></span></li></template>
                                </ul>
                            </div>
                        </template>
                        <template x-if="summary.failed.length">
                            <div class="mt-3">
                                <p class="text-xs font-semibold text-gold-200" x-text="t('failed_title')"></p>
                                <ul class="mt-1 space-y-0.5 text-xs text-white/80">
                                    <template x-for="(f, i) in summary.failed" :key="'f' + i"><li><span class="font-semibold" x-text="f.name"></span> · <span x-text="f.label"></span>: <span x-text="f.error"></span></li></template>
                                </ul>
                            </div>
                        </template>
                        <div class="mt-3 flex justify-end gap-2">
                            <button type="button" class="btn btn-gold btn-sm" @click="window.location.reload()">{{ __('enrichment.bulk_review.reload') }}</button>
                            <button type="button" class="btn btn-ghost btn-sm !text-white/80" @click="summary = null">{{ __('common.close') }}</button>
                        </div>
                    </div>
                </template>
                <template x-if="!busy && !summary">
                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <div class="flex items-center gap-3 text-sm">
                            <span class="flex h-8 min-w-8 items-center justify-center rounded-full bg-gold-400 px-2 font-bold tabular-nums text-navy-950" x-text="count > 999 ? '999+' : count"></span>
                            <span>
                                <span class="font-semibold" x-text="allMatching ? t('selected_all').replace(':count', count.toLocaleString()) : t('selected').replace(':fields', fieldCount).replace(':count', count)"></span>
                                <span class="text-xs text-gold-300" x-show="blockedCount > 0" x-text="t('blocked_note').replace(':count', blockedCount)"></span>
                                <span class="block text-xs font-semibold text-danger-soft" x-show="!allMatching && lowCount > 0" x-text="t('low_note').replace(':count', lowCount)"></span>
                                <button type="button" class="ms-2 text-xs text-white/60 hover:text-white" @click="clear()">{{ __('enrichment.bulk_review.clear') }}</button>
                            </span>
                        </div>
                        <div class="flex gap-2">
                            <button type="button" class="btn btn-sm border border-white/20 !text-white hover:bg-white/10" @click="bulk('reject')" :disabled="!allMatching && fieldCount === 0"><x-icon name="x" class="size-4" />{{ __('enrichment.bulk_review.reject') }}</button>
                            <button type="button" class="btn btn-gold btn-sm" @click="bulk('approve')" :disabled="!allMatching && fieldCount === 0"><x-icon name="check" class="size-4" />{{ __('enrichment.bulk_review.approve') }}</button>
                        </div>
                    </div>
                </template>
            </div>
        </div>
    @endif
</div>
