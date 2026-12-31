<x-filament-panels::page>
    <form wire:submit.prevent class="space-y-4">
        {{ $this->form }}
    </form>

    <?php
        $c = $this->chart();
        $s = $c['summary'];
        $statusColor = ['achieved' => '#2f7d4f', 'on_track' => '#2563eb', 'behind' => '#b45309', 'missed' => '#ab222f', 'pending' => '#6b7280'];
        $statusLabel = \App\Models\TaskAssignment::STATUS_LABELS;
    ?>

    @if (! $c['member'])
        <x-filament::section>
            <div style="color:#6b7280">{{ __('Pick a distributor to see the Duty Chart.') }}</div>
        </x-filament::section>
    @else
        <x-filament::section>
            <div style="display:flex;flex-wrap:wrap;gap:1.5rem;align-items:center">
                <div>
                    <div style="font-size:12px;color:#6b7280">{{ __('Distributor') }}</div>
                    <div style="font-weight:600">{{ $c['member']->member_code }} — {{ $c['member']->name }}</div>
                </div>
                <div>
                    <div style="font-size:12px;color:#6b7280">{{ __('Rank') }}</div>
                    <div style="font-weight:600">{{ $c['rank'] ?: '—' }}</div>
                </div>
                @if ($s['branch'])
                    <div>
                        <div style="font-size:12px;color:#6b7280">{{ __('Branch') }}</div>
                        <div style="font-weight:600">{{ $s['branch']['name'] }} · {{ $s['branch']['level'] }}</div>
                    </div>
                @endif
                <div>
                    <div style="font-size:12px;color:#6b7280">{{ __('Month') }}</div>
                    <div style="font-weight:600">{{ $s['month_label'] }}</div>
                </div>
                <div>
                    <div style="font-size:12px;color:#6b7280">{{ __('Score') }}</div>
                    <div style="font-weight:600">
                        @if ($s['score'])
                            {{ rtrim(rtrim(number_format($s['score']['pct'], 1), '0'), '.') }}% · {{ __($s['score']['label']) }}
                            · {{ $s['score']['tasks_achieved'] }}/{{ $s['score']['tasks_total'] }}
                        @else
                            —
                        @endif
                    </div>
                </div>
                @if ($c['trial'])
                    <div style="margin-left:auto;padding:.25rem .7rem;border-radius:999px;background:#fef3c7;color:#92400e;font-size:12px;font-weight:600">
                        {{ __('Trial month — no payout is affected') }}
                    </div>
                @endif
            </div>
        </x-filament::section>

        @foreach ([[__('My duties'), $s['employee_tasks']], [$s['branch'] ? __('Branch duties') . ' — ' . $s['branch']['name'] : null, $s['branch']['tasks'] ?? collect()]] as [$heading, $rows])
            @continue($heading === null)
            <x-filament::section>
                <x-slot name="heading">{{ $heading }}</x-slot>
                @if (count($rows) === 0)
                    <div style="color:#6b7280">{{ __('No duties assigned for this month.') }}</div>
                @else
                    <div style="overflow-x:auto">
                        <table style="width:100%;font-size:14px;border-collapse:collapse">
                            <thead>
                                <tr style="text-align:left;color:#6b7280">
                                    <th style="padding:.4rem .75rem .4rem 0">{{ __('Duty') }}</th>
                                    <th style="padding:.4rem .75rem;text-align:right">{{ __('Target') }}</th>
                                    <th style="padding:.4rem .75rem;text-align:right">{{ __('Achieved') }}</th>
                                    <th style="padding:.4rem .75rem;min-width:11rem">{{ __('Progress') }}</th>
                                    <th style="padding:.4rem 0 .4rem .75rem">{{ __('Status') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($rows as $t)
                                    <?php $pct = max(0, min(100, (float) $t['pct'])); $col = $statusColor[$t['status']] ?? '#6b7280'; ?>
                                    <tr style="border-top:1px solid rgba(128,128,128,.25)">
                                        <td style="padding:.5rem .75rem .5rem 0">
                                            <div style="font-weight:600">{{ $t['title'] }}</div>
                                            @if ($t['description'])
                                                <div style="font-size:12px;color:#6b7280">{{ $t['description'] }}</div>
                                            @endif
                                        </td>
                                        <td style="padding:.5rem .75rem;text-align:right;white-space:nowrap">{{ $t['target_label'] }}</td>
                                        <td style="padding:.5rem .75rem;text-align:right;white-space:nowrap">{{ $t['achieved_label'] }}</td>
                                        <td style="padding:.5rem .75rem">
                                            <div style="display:flex;align-items:center;gap:.5rem">
                                                <div style="flex:1;height:8px;border-radius:4px;background:rgba(128,128,128,.25);overflow:hidden">
                                                    <div style="height:100%;width:{{ $pct }}%;background:{{ $col }}"></div>
                                                </div>
                                                <span style="width:3rem;text-align:right;font-variant-numeric:tabular-nums">{{ number_format((float) $t['pct'], 0) }}%</span>
                                            </div>
                                        </td>
                                        <td style="padding:.5rem 0 .5rem .75rem;white-space:nowrap">
                                            <span style="color:{{ $col }};font-weight:600">{{ __($statusLabel[$t['status']] ?? $t['status']) }}</span>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </x-filament::section>
        @endforeach

        @if (count($s['downlines']) > 0)
            <x-filament::section collapsible collapsed>
                <x-slot name="heading">{{ __('My team') }} ({{ count($s['downlines']) }})</x-slot>
                <div style="overflow-x:auto">
                    <table style="width:100%;font-size:14px;border-collapse:collapse">
                        <thead>
                            <tr style="text-align:left;color:#6b7280">
                                <th style="padding:.4rem .75rem .4rem 0">{{ __('Distributor') }}</th>
                                <th style="padding:.4rem .75rem;text-align:right">{{ __('Duties done') }}</th>
                                <th style="padding:.4rem 0 .4rem .75rem;text-align:right">{{ __('Score') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($s['downlines'] as $d)
                                <tr style="border-top:1px solid rgba(128,128,128,.25)">
                                    <td style="padding:.4rem .75rem .4rem 0">{{ $d['member_code'] }} — {{ $d['name'] }}</td>
                                    <td style="padding:.4rem .75rem;text-align:right">{{ $d['tasks_achieved'] }}/{{ $d['tasks_total'] }}</td>
                                    <td style="padding:.4rem 0 .4rem .75rem;text-align:right">{{ $d['score_pct'] !== null ? number_format((float) $d['score_pct'], 0) . '%' : '—' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </x-filament::section>
        @endif
    @endif
</x-filament-panels::page>
