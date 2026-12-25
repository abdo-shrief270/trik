<?php

declare(strict_types=1);

use Modules\Workspaces\Domain\FeatureNames;

/** A feature added to config/trik.php needs its words everywhere people read it: emails, the seller's Features page, HQ. */
it('has a name for every feature in the emails, the seller app and HQ, in both languages', function (): void {
    /** @var array<string, mixed> $features */
    $features = config('trik.features');
    $sellers = array_values(array_diff(array_keys($features), ['outbox', 'go_dispatcher'])); // internal plumbing: only staff see it
    $texts = fn (string $app, string $locale): array => (array) json_decode((string) file_get_contents(base_path("../{$app}/i18n/locales/{$locale}.json")), true, flags: JSON_THROW_ON_ERROR);

    expect($sellers)->toContain('order_exports', 'customer_pages')->and(array_values(array_diff($sellers, array_keys(FeatureNames::NAMES))))->toBe([]);
    foreach (['en', 'ar'] as $locale) {
        $web = $texts('web', $locale)['featuresPage'];
        expect(array_values(array_diff($sellers, array_keys($web['names']))))->toBe([])
            ->and(array_values(array_diff($sellers, array_keys($web['about']))))->toBe([])
            ->and(array_values(array_diff(array_keys($features), array_keys($texts('admin', $locale)['ff']['names']))))->toBe([]);
    }
});
