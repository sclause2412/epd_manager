@props([
    'src',
    'width',
    'height',
    'nativeSize' => false,
    'showCanvasBorder' => false,
    'alt' => __('Rendered content preview'),
])

<div class="{{ $showCanvasBorder ? 'rounded border border-zinc-400 dark:border-zinc-600' : '' }} mx-auto"
    style="width: {{ $nativeSize ? $width . 'px' : '100%' }}; max-width: {{ $nativeSize ? 'none' : '100%' }};">
    <img src="{{ $src }}" alt="{{ $alt }}" width="{{ $width }}" height="{{ $height }}"
        class="block h-auto w-full" />
</div>
