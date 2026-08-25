<?php

it('ships valid JSON translation files', function () {
    foreach (glob(lang_path('*.json')) as $file) {
        $translations = json_decode(
            (string) file_get_contents($file),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );

        expect($translations)->toBeArray()
            ->and(array_filter($translations, fn ($value) => is_string($value)))->toBe($translations);
    }
});
