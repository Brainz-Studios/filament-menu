<?php

namespace BrainzStudios\FilamentMenu\GraphQL\Resolvers;

use BrainzStudios\FilamentMenu\Models\MenuItem;
use Illuminate\Database\Eloquent\Model;

final class ResolveMenuItemCtas
{
    public function __construct(
        private ResolveMenuItemCta $resolveMenuItemCta,
    ) {}

    /**
     * @return list<array{type: string, label: ?string, link: string, url: ?string, target: string, linkable: ?Model}>
     */
    public function __invoke(MenuItem $menuItem): array
    {
        return $this->resolveMenuItemCta->all($menuItem);
    }
}
