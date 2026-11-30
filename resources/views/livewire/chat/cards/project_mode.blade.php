@if (! empty($attachment['project_name']))
    <p class="inline-flex max-w-full items-center gap-1 text-xs text-neutral" data-project-mode-tag>
        <i data-lucide="briefcase" class="size-3 shrink-0"></i>
        <span class="truncate">Proyek: {{ $attachment['project_name'] }}</span>
    </p>
@endif
