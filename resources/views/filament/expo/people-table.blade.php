{{-- The people a branch brings: $people (ExpoParticipant), $remove as in cart-table. --}}
@php
    $money = fn ($v) => '₹' . \App\Support\Money::group((float) $v);
    $remove ??= null;
    $th = 'px-3 py-2 text-left text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400 whitespace-nowrap';
    $td = 'px-3 py-3 align-top';
@endphp
<div class="overflow-x-auto rounded-xl ring-1 ring-gray-950/5 dark:ring-white/10">
    <table class="w-full text-sm">
        <thead><tr class="bg-gray-50 dark:bg-white/5">
            <th class="{{ $th }}">#</th>
            <th class="{{ $th }}">{{ __('Name') }}</th>
            <th class="{{ $th }}">{{ __('User ID') }}</th>
            <th class="{{ $th }}">{{ __('Phone') }}</th>
            <th class="{{ $th }}" style="text-align:right">{{ __('Participant fees') }}</th>
            @if ($remove)
                <th></th>
            @endif
        </tr></thead>
        <tbody>
            @forelse ($people as $p)
                <tr class="border-t border-gray-100 dark:border-white/5" wire:key="expo-person-{{ $p->id }}">
                    <td class="{{ $td }} text-gray-500 dark:text-gray-400">{{ $loop->iteration }}</td>
                    <td class="{{ $td }} font-semibold text-gray-950 dark:text-white">{{ $p->member?->name }}</td>
                    <td class="{{ $td }}">{{ $p->member?->member_code }}
                        @if ($p->pass_no && \App\Filament\Resources\ExpoResource::isHq())
                            <a href="{{ route('expo.pass', $p) }}" target="_blank" class="text-xs font-semibold underline" style="display:block;color:#ab222f">{{ __('Premium Pass') }} {{ $p->pass_no }}</a>
                        @elseif ($p->pass_no)
                            <div class="text-xs text-gray-500 dark:text-gray-400">{{ __('Premium Pass') }} {{ $p->pass_no }}</div>
                        @endif
                    </td>
                    <td class="{{ $td }}">{{ $p->member?->phone ?: '—' }}</td>
                    <td class="{{ $td }}" style="text-align:right;white-space:nowrap">{{ $money($p->fee) }}</td>
                    @if ($remove)
                        <td class="{{ $td }}" style="text-align:right">{{ $remove($p->id) }}</td>
                    @endif
                </tr>
            @empty
                <tr><td colspan="6" class="{{ $td }} text-gray-500 dark:text-gray-400" style="text-align:center;padding:1.5rem">{{ __('No participants yet.') }}</td></tr>
            @endforelse
        </tbody>
        @if (count($people))
            <tfoot><tr class="border-t-2 border-gray-200 bg-gray-50 font-bold text-gray-950 dark:border-white/10 dark:bg-white/5 dark:text-white">
                <td class="{{ $td }}" colspan="4">{{ __('Total') }}: {{ count($people) }}</td>
                <td class="{{ $td }}" style="text-align:right;white-space:nowrap">{{ $money($people->sum('fee')) }}</td>
                @if ($remove)
                    <td></td>
                @endif
            </tr></tfoot>
        @endif
    </table>
</div>
