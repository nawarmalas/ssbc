<ul>
    @forelse($rows as $row)
        <li class="border-t border-gray-200">
            <a class="flex items-center justify-between gap-3 px-5 py-3 text-sm hover:bg-ssbc-beige/40"
               href="{{ route($showRoute, $row) }}">
                <span class="min-w-0">
                    <span class="block font-semibold text-ssbc-dark break-words">{{ ($row->display_name ?? $row->name ?? null) ?: '#'.$row->id }}</span>
                    <span class="text-xs text-ssbc-dark/70">{{ ($row->submitted_at ?? $row->created_at)?->format('d M Y H:i') }}</span>
                </span>
                <span class="ssbc-status-badge ssbc-status-{{ $row->status }}">{{ __('admin.status_'.$row->status) }}</span>
            </a>
        </li>
    @empty
        <li class="border-t border-gray-200 px-5 py-4 text-sm text-ssbc-sage">{{ __('admin.no_records') }}</li>
    @endforelse
</ul>
