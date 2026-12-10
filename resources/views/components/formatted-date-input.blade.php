{{--
    Date input that DISPLAYS as "Dec 10, 2026" but still stores Y-m-d.

    Usage:
        <x-formatted-date-input model="create_franchise_expiry_date" :disabled="! $flag" />

    - `model` is the Livewire property path (dot notation works for arrays).
    - The visible field is a read-only text input showing the formatted date.
    - A transparent native <input type="date"> sits on top of it, so clicking
      opens the browser's date picker and Livewire still receives "YYYY-MM-DD".
--}}
@props([
    'model',
    'disabled' => false,
    'placeholder' => 'Select date',
    'live' => false,          // true = behave like wire:model.live
    'inputClass' => '',       // extra classes for the visible text field
])

<div
    x-data="{
        value: $wire.$entangle('{{ $model }}'{{ $live ? ', true' : '' }}),
        get display() {
            if (! this.value) return '';
            const [y, m, d] = String(this.value).split('-').map(Number);
            if (! y || ! m || ! d) return '';
            return new Date(y, m - 1, d).toLocaleDateString('en-US', {
                month: 'short', day: 'numeric', year: 'numeric',
            });
        },
        openPicker() {
            try { this.$refs.picker.showPicker(); } catch (e) {}
        },
    }"
    {{ $attributes->class(['relative']) }}
>
    <flux:input
        readonly
        size="sm"
        icon-trailing="calendar"
        placeholder="{{ $placeholder }}"
        class="{{ $inputClass }}"
        :disabled="$disabled"
        x-bind:value="display"
    />

    @unless ($disabled)
        <input
            type="date"
            x-ref="picker"
            x-model="value"
            x-on:click="openPicker()"
            class="absolute inset-0 h-full w-full cursor-pointer opacity-0"
            aria-label="{{ $placeholder }}"
        />
    @endunless
</div>