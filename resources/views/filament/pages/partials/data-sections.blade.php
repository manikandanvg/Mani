{{-- Generic renderer for $sections built by Track / Report / wallet pages:
     each section = ['heading' => …, 'kv' => [label => value]] and/or
     ['columns' => […], 'rows' => [[cell, …]]]; 'marks' => [row index => true] tints a row red. Values are escaped — plain text only.

     Board 2026-08-11: tables are interactive DATA-TABLES — per-table search,
     click-to-sort (numeric-aware), pagination — powered by the tiny Alpine
     component below. Page-level CSV/Excel/PDF/Print exports live on the page. --}}

@once
<script>
    function lordDataTable() {
        return {
            q: '', page: 1, per: 10, sortCol: null, sortDir: 1, filtered: 0, total: 0, rows: [],
            init() {
                this.rows = Array.from(this.$refs.tbody.querySelectorAll('tr[data-row]'));
                this.total = this.rows.length;
                this.filtered = this.total;
                this.apply();
            },
            cellVal(tr, i) {
                const t = (tr.children[i]?.textContent ?? '').trim();
                const n = parseFloat(t.replace(/[₹,%\s,]/g, '').replace(/,/g, ''));
                return isNaN(n) || t === '' || /[a-zA-Z]{3,}/.test(t) ? t.toLowerCase() : n;
            },
            sortBy(i) {
                if (this.sortCol === i) { this.sortDir *= -1; } else { this.sortCol = i; this.sortDir = 1; }
                this.page = 1;
                this.apply();
            },
            search() { this.page = 1; this.apply(); },
            apply() {
                let list = this.rows.filter(tr => !this.q || tr.textContent.toLowerCase().includes(this.q.toLowerCase()));
                if (this.sortCol !== null) {
                    const i = this.sortCol, d = this.sortDir, val = tr => this.cellVal(tr, i);
                    list = list.slice().sort((a, b) => { const x = val(a), y = val(b); return (x < y ? -1 : x > y ? 1 : 0) * d; });
                }
                this.filtered = list.length;
                const maxPage = Math.max(1, Math.ceil(list.length / this.per));
                if (this.page > maxPage) this.page = maxPage;
                const start = (this.page - 1) * this.per;
                this.rows.forEach(tr => { tr.style.display = 'none'; });
                list.forEach((tr, i) => {
                    tr.parentNode.appendChild(tr);
                    if (i >= start && i < start + this.per) tr.style.display = '';
                });
                const empty = this.$refs.tbody.querySelector('tr[data-empty]');
                if (empty) empty.style.display = this.filtered === 0 ? '' : 'none';
                this.totals(list);
            },
            // Footer total of every AMOUNT column, over the rows the search leaves (all pages, not
            // just the 10 on screen). A column counts as an amount when each filled cell reads like
            // money — 1,23,456.00 — and its heading is not a rate, price, percentage or running balance.
            totals(list) {
                const foot = this.$refs.autofoot;
                if (!foot) return;
                const heads = Array.from(this.$el.querySelectorAll('thead th')).map(th => th.textContent.trim());
                const money = /^[₹]?\s?-?\d[\d,]*\.\d{2}$/;
                const skip = /rate|price|balance|%|per\s|pct|level|purity|weight|gram/i;
                let any = false;
                const cells = heads.map((h, i) => {
                    if (i === 0 || skip.test(h)) return '';
                    let sum = 0, n = 0, ok = true;
                    for (const tr of list) {
                        const t = (tr.children[i]?.textContent ?? '').trim();
                        if (t === '' || t === '—') continue;
                        if (!money.test(t)) { ok = false; break; }
                        sum += parseFloat(t.replace(/[₹,\s]/g, '')); n++;
                    }
                    if (!ok || n === 0) return '';
                    any = true;
                    return sum.toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
                });
                foot.style.display = any && list.length > 1 ? '' : 'none';
                Array.from(foot.children).forEach((td, i) => {
                    td.textContent = i === 0 ? '{{ __('Total') }}' + (this.q ? ' ({{ __('filtered') }})' : '') : (cells[i] || '');
                });
            },
            get pages() { return Math.max(1, Math.ceil(this.filtered / this.per)); },
            get fromRow() { return this.filtered === 0 ? 0 : (this.page - 1) * this.per + 1; },
            get toRow() { return Math.min(this.page * this.per, this.filtered); },
        };
    }
</script>
@endonce

@foreach ($sections as $section)
    <x-filament::section :heading="$section['heading'] ?? null" :compact="true">
        {{-- Support check (2026-12-10): the answers the desk reads out — red = blocked / action
             needed, amber = waiting, green = fine, blue = for information. --}}
        @if (! empty($section['findings']))
            @php $tone = ['bad' => '#dc2626', 'warn' => '#d97706', 'ok' => '#16a34a', 'info' => '#2563eb']; @endphp
            <ul class="space-y-2">
                @foreach ($section['findings'] as $f)
                    @php $c = $tone[$f['level'] ?? 'info'] ?? $tone['info']; @endphp
                    <li style="border-left:4px solid {{ $c }};padding:.35rem .75rem;background:{{ $c }}0f;border-radius:.375rem;">
                        <div class="text-sm font-semibold text-gray-900 dark:text-white">{{ $f['title'] ?? '' }}</div>
                        @if (! empty($f['note']))
                            <div class="mt-0.5 text-xs text-gray-700 dark:text-gray-300">{{ $f['note'] }}</div>
                        @endif
                    </li>
                @endforeach
            </ul>
        @endif

        {{-- Jump to the related Track screen with the search already filled. --}}
        @if (! empty($section['links']))
            <div class="{{ empty($section['findings']) ? 'mb-3' : 'mt-3' }} flex flex-wrap gap-2">
                @foreach ($section['links'] as $link)
                    <x-filament::button tag="a" size="xs" color="gray" icon="heroicon-m-arrow-top-right-on-square" :href="$link['url']">
                        {{ $link['label'] }}
                    </x-filament::button>
                @endforeach
            </div>
        @endif

        @if (! empty($section['kv']))
            <dl class="grid grid-cols-2 gap-x-6 gap-y-4 md:grid-cols-4">
                @foreach ($section['kv'] as $label => $value)
                    <div>
                        <dt class="text-xs font-medium text-gray-500 dark:text-gray-400">{{ $label }}</dt>
                        <dd class="mt-0.5 text-sm font-semibold text-gray-900 dark:text-white">{{ $value === null || $value === '' ? '—' : $value }}</dd>
                    </div>
                @endforeach
            </dl>
        @endif

        {{-- Road map (board 2026-11-15): billed → contract → redeemed → restocked, each with its date and branch. --}}
        @if (! empty($section['timeline']))
            <ol class="{{ empty($section['kv']) ? '' : 'mt-4' }}" style="position:relative;margin-left:.6rem;border-left:2px solid rgba(171,34,47,.25);">
                @foreach ($section['timeline'] as $step)
                    @php $done = $step['done'] ?? true; @endphp
                    <li style="position:relative;padding:0 0 1.1rem 1.4rem;">
                        <span style="position:absolute;left:-9px;top:2px;width:16px;height:16px;border-radius:9999px;border:2px solid #ab222f;background:{{ $done ? '#ab222f' : '#fff' }};"></span>
                        <div class="flex flex-wrap items-baseline gap-x-3 gap-y-1">
                            <span class="text-sm font-semibold {{ $done ? 'text-gray-900 dark:text-white' : 'text-gray-400' }}">{{ $step['title'] ?? '' }}</span>
                            <span class="text-xs text-gray-500 dark:text-gray-400">{{ $step['when'] ?? ($done ? '' : __('not yet')) }}</span>
                            @if (! empty($step['where']))
                                <span class="text-xs font-medium" style="color:#ab222f">{{ $step['where'] }}</span>
                            @endif
                        </div>
                        @if (! empty($step['note']))
                            <div class="mt-0.5 text-xs text-gray-600 dark:text-gray-300">{{ $step['note'] }}</div>
                        @endif
                    </li>
                @endforeach
            </ol>
        @endif

        @if (! empty($section['columns']))
            <div class="{{ empty($section['kv']) ? '' : 'mt-4' }}" x-data="lordDataTable()">
                @if (count($section['rows'] ?? []) > 5)
                    <div class="mb-2 flex flex-wrap items-center justify-between gap-2">
                        <input type="text" x-model="q" @input.debounce.300ms="search()"
                               placeholder="{{ __('Search…') }}"
                               class="rounded-lg border-gray-300 text-sm shadow-sm focus:border-primary-500 focus:ring-primary-500 dark:border-white/10 dark:bg-white/5 dark:text-white"
                               style="max-width:220px" />
                        <select x-model.number="per" @change="page=1;apply()"
                                class="rounded-lg border-gray-300 text-sm shadow-sm dark:border-white/10 dark:bg-white/5 dark:text-white">
                            <option value="10">10</option>
                            <option value="25">25</option>
                            <option value="50">50</option>
                            <option value="100">100</option>
                            <option value="200">200</option>
                            <option value="500">500</option>
                        </select>
                    </div>
                @endif

                <div class="overflow-x-auto icl-scroll-x">
                    <table class="w-full text-sm">
                        <thead>
                            <tr class="border-b border-gray-200 dark:border-white/10">
                                @foreach ($section['columns'] as $ci => $col)
                                    <th class="cursor-pointer select-none whitespace-nowrap px-3 py-2 text-left font-semibold text-gray-700 hover:text-primary-600 dark:text-gray-300"
                                        @click="sortBy({{ $ci }})">
                                        {{ $col }}
                                        <span x-show="sortCol === {{ $ci }}" x-cloak class="text-xs" x-text="sortDir === 1 ? '▲' : '▼'"></span>
                                    </th>
                                @endforeach
                            </tr>
                        </thead>
                        <tbody x-ref="tbody">
                            @forelse ($section['rows'] as $ri => $row)
                                @php $pick = $section['pick'][$ri] ?? null; @endphp
                                <tr data-row @if (! empty($section['marks'][$ri])) style="background:#dc26261f" @endif class="border-b border-gray-100 last:border-0 dark:border-white/5">
                                    @foreach ($row as $cell)
                                        <td class="whitespace-nowrap px-3 py-2 text-gray-900 dark:text-gray-100">
                                            {{-- 'pick' rows: the first cell opens that record on this page --}}
                                            @if ($loop->first && $pick !== null)
                                                <button type="button" class="font-semibold underline" style="color:#ab222f"
                                                        wire:click="pick(@js((string) $pick))">{{ $cell }}</button>
                                            @else
                                                {{ $cell === null || $cell === '' ? '—' : $cell }}
                                            @endif
                                        </td>
                                    @endforeach
                                </tr>
                            @empty
                            @endforelse
                            <tr data-empty style="{{ count($section['rows'] ?? []) ? 'display:none' : '' }}">
                                <td colspan="{{ count($section['columns']) }}" class="px-3 py-4 text-gray-500 dark:text-gray-400">
                                    {{ __('No records') }}
                                </td>
                            </tr>
                        </tbody>
                        {{-- Footer total (board 2026-11-15): stays put while the rows sort / page. A section
                             that brings its own totals keeps them; every other table gets the
                             automatic one, recalculated whenever the search box changes. --}}
                        @if (empty($section['totals']) && empty($section['no_totals']))
                            <tfoot>
                                <tr x-ref="autofoot" style="display:none" class="border-t-2 border-gray-300 dark:border-white/20">
                                    @foreach ($section['columns'] as $col)
                                        <td class="whitespace-nowrap px-3 py-2 font-bold text-gray-900 dark:text-white"></td>
                                    @endforeach
                                </tr>
                            </tfoot>
                        @endif
                        @if (! empty($section['totals']))
                            <tfoot>
                                <tr class="border-t-2 border-gray-300 dark:border-white/20">
                                    @foreach ($section['totals'] as $cell)
                                        <td class="whitespace-nowrap px-3 py-2 font-bold text-gray-900 dark:text-white">{{ $cell }}</td>
                                    @endforeach
                                </tr>
                            </tfoot>
                        @endif
                    </table>
                </div>

                @if (count($section['rows'] ?? []) > 5)
                    <div class="mt-2 flex flex-wrap items-center justify-between gap-2 text-xs text-gray-500 dark:text-gray-400">
                        <span x-text="`{{ __('Showing') }} ${fromRow}–${toRow} {{ __('of') }} ${filtered}`"></span>
                        <span class="inline-flex items-center gap-1">
                            <button type="button" class="rounded-md border border-gray-300 px-2 py-1 disabled:opacity-40 dark:border-white/10"
                                    :disabled="page <= 1" @click="page--; apply()">‹</button>
                            <span x-text="`${page} / ${pages}`"></span>
                            <button type="button" class="rounded-md border border-gray-300 px-2 py-1 disabled:opacity-40 dark:border-white/10"
                                    :disabled="page >= pages" @click="page++; apply()">›</button>
                        </span>
                    </div>
                @endif
            </div>
        @endif
    </x-filament::section>
@endforeach
