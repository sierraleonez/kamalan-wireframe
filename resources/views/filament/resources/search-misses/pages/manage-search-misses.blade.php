<x-filament-panels::page>
    <div class="flex flex-wrap items-center gap-2">
        <span class="text-sm text-gray-500 dark:text-gray-400">Rentang:</span>
        @foreach ([7 => '7 hari', 30 => '30 hari', 90 => '90 hari'] as $d => $label)
            <x-filament::button
                size="sm"
                :color="$days === $d ? 'primary' : 'gray'"
                :outlined="$days !== $d"
                wire:click="setDays({{ $d }})"
            >{{ $label }}</x-filament::button>
        @endforeach
    </div>

    {{ $this->table }}
</x-filament-panels::page>
