<?php

namespace BrainzStudios\FilamentMenu\GraphQL\Resolvers;

use BrainzStudios\FilamentMenu\Models\MenuItem;
use BrainzStudios\FilamentMenu\Services\MenuPathBuilder;
use Illuminate\Database\Eloquent\Model;

final class ResolveMenuItemCta
{
    public function __construct(
        private MenuPathBuilder $menuPathBuilder,
    ) {}

    /**
     * @return array{type: string, label: ?string, link: string, url: ?string, target: string, linkable: ?Model}|null
     */
    public function __invoke(MenuItem $menuItem): ?array
    {
        return $this->all($menuItem)[0] ?? null;
    }

    /**
     * @return list<array{type: string, label: ?string, link: string, url: ?string, target: string, linkable: ?Model}>
     */
    public function all(MenuItem $menuItem): array
    {
        if ($menuItem->type !== MenuItem::TYPE_NODE) {
            return [];
        }

        $stored = is_array($menuItem->ctas) ? $menuItem->ctas : [];
        $stored = array_slice(array_values($stored), 0, MenuItem::nodeCtaMax());
        $resolved = [];

        foreach ($stored as $cta) {
            if (! is_array($cta)) {
                continue;
            }

            $payload = $this->resolveOne($cta);

            if ($payload !== null) {
                $resolved[] = $payload;
            }
        }

        return $resolved;
    }

    /**
     * @param  array<string, mixed>  $cta
     * @return array{type: string, label: ?string, link: string, url: ?string, target: string, linkable: ?Model}|null
     */
    private function resolveOne(array $cta): ?array
    {
        $type = $cta['type'] ?? null;

        if (! in_array($type, [MenuItem::TYPE_INTERNAL, MenuItem::TYPE_EXTERNAL], true)) {
            return null;
        }

        $link = $this->localized($cta['link'] ?? null);

        if ($link === null) {
            return null;
        }

        $target = ($cta['target'] ?? '_self') === '_blank' ? '_blank' : '_self';

        if ($type === MenuItem::TYPE_EXTERNAL) {
            return [
                'type' => MenuItem::TYPE_EXTERNAL,
                'label' => $this->localized($cta['label'] ?? null),
                'link' => $link,
                'url' => $link,
                'target' => $target,
                'linkable' => null,
            ];
        }

        $parsed = MenuItem::parseInternalLink($link);

        if ($parsed === null) {
            return null;
        }

        $entity = $this->menuPathBuilder->resolveEntity($parsed['type'], $parsed['id'], publishedOnly: true);

        if ($entity === null) {
            return null;
        }

        return [
            'type' => MenuItem::TYPE_INTERNAL,
            'label' => null,
            'link' => $link,
            'url' => $this->menuPathBuilder->pathForEntity($entity),
            'target' => $target,
            'linkable' => $entity,
        ];
    }

    private function localized(mixed $translations): ?string
    {
        if (is_string($translations)) {
            return $translations !== '' ? $translations : null;
        }

        if (! is_array($translations)) {
            return null;
        }

        $locale = app()->getLocale();

        /** @var list<string> $locales */
        $locales = config('filament-menu.locales', ['cs', 'en']);
        $candidates = array_values(array_unique([$locale, ...$locales]));

        foreach ($candidates as $candidateLocale) {
            $value = $translations[$candidateLocale] ?? null;

            if (is_string($value) && $value !== '') {
                return $value;
            }
        }

        return null;
    }
}
