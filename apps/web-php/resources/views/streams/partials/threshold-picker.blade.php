@php
    $thresholdLevels = \App\Support\ModerationThresholdLevel::all();
    $thresholdLevelKeys = array_keys($thresholdLevels);
    $thresholdLevelIndex = array_search($selectedThresholdLevel, $thresholdLevelKeys, true);
    if ($thresholdLevelIndex === false) {
        $selectedThresholdLevel = 'medium';
        $thresholdLevelIndex = array_search($selectedThresholdLevel, $thresholdLevelKeys, true);
    }
    $selectedThreshold = $thresholdLevels[$selectedThresholdLevel];
@endphp

<div class="threshold-picker" data-threshold-picker>
    <div class="threshold-picker-value">
        <output class="threshold-value" data-threshold-value aria-label="Ngưỡng hiện tại">
            {{ number_format($selectedThreshold['threshold'], 2) }}
        </output>
    </div>
    <input
        class="threshold-slider"
        type="range"
        min="0"
        max="{{ count($thresholdLevels) - 1 }}"
        step="1"
        value="{{ $thresholdLevelIndex }}"
        data-threshold-slider
        aria-label="{{ $ariaLabel }}"
        aria-valuetext="{{ $selectedThreshold['short_label'] }} · {{ number_format($selectedThreshold['threshold'], 2) }}"
    >
    <div class="threshold-markers" role="group" aria-label="Chọn mức lọc">
        @foreach (array_values($thresholdLevels) as $index => $definition)
            <button
                class="threshold-marker"
                type="button"
                data-threshold-marker
                data-threshold-index="{{ $index }}"
                data-threshold-level="{{ $thresholdLevelKeys[$index] }}"
                data-threshold-value="{{ number_format($definition['threshold'], 2, '.', '') }}"
                data-threshold-label="{{ $definition['label'] }}"
                data-threshold-short-label="{{ $definition['short_label'] }}"
                title="{{ $definition['label'] }}: {{ $definition['description'] }}"
                aria-pressed="{{ $thresholdLevelKeys[$index] === $selectedThresholdLevel ? 'true' : 'false' }}"
            >{{ $definition['short_label'] }}</button>
        @endforeach
    </div>
    <input
        type="hidden"
        name="threshold_level"
        value="{{ $selectedThresholdLevel }}"
        data-threshold-level-input
    >
</div>
