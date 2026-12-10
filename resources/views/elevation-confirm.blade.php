<x-layouts::app :title="__('Elevation required')">
    <div x-data class="flex flex-col items-start gap-4">
        <flux:heading size="xl">{{ __('Elevation required') }}</flux:heading>
        <flux:text>{{ __('Activate elevation to continue to the requested page.') }}</flux:text>
        <flux:button x-on:click="$dispatch('request-elevation')">{{ __('Elevate session') }}</flux:button>
    </div>
</x-layouts::app>
