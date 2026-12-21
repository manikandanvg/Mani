{{-- Figures at a glance: $tiles = [label => value] or [label => ['value' => …, 'color' => '#…']]. --}}
<dl style="display:grid;grid-template-columns:repeat(auto-fit,minmax(9.5rem,1fr));gap:.75rem">
    @foreach ($tiles as $label => $tile)
        @php $tile = is_array($tile) ? $tile : ['value' => $tile]; @endphp
        <div class="rounded-xl bg-gray-50 ring-1 ring-gray-950/5 dark:bg-white/5 dark:ring-white/10" style="padding:.7rem 1rem">
            <dt class="text-xs font-medium text-gray-500 dark:text-gray-400">{{ $label }}</dt>
            <dd class="text-gray-950 dark:text-white" style="margin-top:.15rem;font-size:1.1rem;font-weight:700;line-height:1.4;{{ empty($tile['color']) ? '' : 'color:' . $tile['color'] }}">{{ $tile['value'] }}</dd>
        </div>
    @endforeach
</dl>
