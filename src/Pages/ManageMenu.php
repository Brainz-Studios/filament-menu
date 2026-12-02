<?php

namespace BrainzStudios\FilamentMenu\Pages;

use BrainzStudios\FilamentMenu\Forms\Components\TranslatableTabs;
use BrainzStudios\FilamentMenu\Models\MenuItem;
use BrainzStudios\FilamentMenu\Services\GlobalSlugGuard;
use BrainzStudios\FilamentMenu\Services\LinkableRegistry;
use BrainzStudios\FilamentMenu\Services\MenuPathBuilder;
use BrainzStudios\FilamentMenu\Support\AutoSlug;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use UnitEnum;

class ManageMenu extends Page
{
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-bars-3';

    protected static ?int $navigationSort = 10;

    protected string $view = 'filament-menu::pages.manage-menu';

    public static function getNavigationIcon(): string|\BackedEnum|null
    {
        return config('filament-menu.navigation.icon', parent::getNavigationIcon());
    }

    public static function getNavigationSort(): ?int
    {
        return config('filament-menu.navigation.sort', parent::getNavigationSort());
    }

    public static function getNavigationLabel(): string
    {
        return __('filament-menu::menu.navigation_label');
    }

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return config('filament-menu.navigation.group');
    }

    public function getTitle(): string|Htmlable
    {
        return __('filament-menu::menu.title');
    }

    public array $menuTree = [];

    public ?array $data = [];

    public bool $editing = false;

    public ?int $editItemId = null;

    public function mount(): void
    {
        $this->form->fill([
            'type' => 'internal',
            'linkable_type' => null,
            'target' => '_self',
            'is_published' => true,
            'external_link' => [],
            'ctas' => [],
        ]);
        $this->loadTree();
    }

    public function loadTree(): void
    {
        $items = MenuItem::query()
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        $this->menuTree = MenuItem::nestCollection($items);

        $this->dispatch('menu-tree-updated');
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->partiallyRender()
            ->schema([
                Select::make('parent_id')
                    ->label(__('filament-menu::menu.fields.parent'))
                    ->options(fn (): array => $this->parentOptions())
                    ->searchable()
                    ->live()
                    ->nullable(),
                Select::make('type')
                    ->label(__('filament-menu::menu.fields.link_type'))
                    ->options([
                        MenuItem::TYPE_INTERNAL => __('filament-menu::menu.fields.link_type_options.internal'),
                        MenuItem::TYPE_EXTERNAL => __('filament-menu::menu.fields.link_type_options.external'),
                        MenuItem::TYPE_NODE => __('filament-menu::menu.fields.link_type_options.node'),
                    ])
                    ->default(MenuItem::TYPE_INTERNAL)
                    ->required()
                    ->live()
                    ->afterStateUpdated(function (Set $set): void {
                        $set('linkable_type', null);
                        $set('link', null);
                        $set('external_link', []);
                        $set('ctas', []);
                    }),
                TranslatableTabs::make($this->labelSlugTabs()),
                Select::make('linkable_type')
                    ->label(__('filament-menu::menu.fields.linkable_type'))
                    ->options(fn (): array => $this->linkableTypeOptions())
                    ->required()
                    ->live()
                    ->visible(fn (Get $get): bool => $get('type') === MenuItem::TYPE_INTERNAL)
                    ->afterStateUpdated(function (Set $set): void {
                        $set('link', null);
                    }),
                Select::make('link')
                    ->label(__('filament-menu::menu.fields.link_target'))
                    ->options(fn (): array => $this->internalLinkOptions($this->currentLinkableType()))
                    ->searchable()
                    ->native(false)
                    ->getOptionLabelUsing(fn ($value): ?string => $this->resolveLinkOptionLabel(
                        is_string($value) ? $value : null,
                    ))
                    ->helperText(function (): ?string {
                        $type = $this->currentLinkableType();

                        if (! filled($type) || $this->internalLinkOptions($type) !== []) {
                            return null;
                        }

                        return __('filament-menu::menu.fields.link_target_empty');
                    })
                    ->required()
                    ->visible(fn (): bool => ($this->data['type'] ?? null) === MenuItem::TYPE_INTERNAL && filled($this->currentLinkableType()))
                    ->dehydrated(fn (): bool => ($this->data['type'] ?? null) === MenuItem::TYPE_INTERNAL)
                    ->key(fn (): string => 'menu-link-target-'.($this->currentLinkableType() ?? 'none')),
                Select::make('target')
                    ->label(__('filament-menu::menu.fields.target_window'))
                    ->options([
                        '_self' => __('filament-menu::menu.fields.target_options._self'),
                        '_blank' => __('filament-menu::menu.fields.target_options._blank'),
                    ])
                    ->default('_self')
                    ->visible(fn (Get $get): bool => in_array($get('type'), [MenuItem::TYPE_INTERNAL, MenuItem::TYPE_EXTERNAL], true)),
                $this->nodeCtaRepeater(),
                Toggle::make('is_published')
                    ->label(__('filament-menu::menu.fields.is_published'))
                    ->default(true),
            ])
            ->statePath('data');
    }

    public function save(): void
    {
        if ($this->editing) {
            $this->update();
        } else {
            $this->create();
        }
    }

    public function create(): void
    {
        $data = $this->normalizeMenuItemData($this->form->getState());
        $this->assertParentAllowsChild($data['parent_id'] ?? null);
        $this->assertInternalLinkIsAllowed($data);
        $this->assertNodeSlugIsGloballyUnique($data);

        $data['sort_order'] = MenuItem::query()
            ->where('parent_id', $data['parent_id'] ?? null)
            ->max('sort_order') + 1;

        MenuItem::create($data);

        Notification::make()
            ->title(__('filament-menu::menu.notifications.created'))
            ->success()
            ->send();

        $this->resetForm();
        $this->loadTree();
    }

    public function startEdit(int $id): void
    {
        $item = MenuItem::findOrFail($id);
        $this->editItemId = $id;
        $this->editing = true;

        $isExternal = $item->type === MenuItem::TYPE_EXTERNAL;
        $linkTranslations = $item->getTranslations('link');
        $locales = config('filament-menu.locales', ['cs', 'en']);
        $primaryLocale = $locales[0] ?? 'cs';
        $internalLink = ! $isExternal
            ? (string) ($linkTranslations[$primaryLocale] ?? collect($linkTranslations)->first() ?? '')
            : null;

        $this->form->fill([
            'parent_id' => $item->parent_id,
            'label' => $item->getTranslations('label'),
            'slug' => $item->getTranslations('slug'),
            'type' => $item->type,
            'linkable_type' => MenuItem::parseInternalLink($internalLink)['type'] ?? null,
            'link' => $internalLink,
            'external_link' => $isExternal ? $linkTranslations : [],
            'target' => $item->target,
            'is_published' => $item->is_published,
            ...$this->ctaFormState($item),
        ]);
    }

    public function update(): void
    {
        $data = $this->normalizeMenuItemData($this->form->getState());
        $item = MenuItem::findOrFail($this->editItemId);

        $parentId = $data['parent_id'] ?? null;

        if ($parentId === $item->id) {
            throw ValidationException::withMessages([
                'data.parent_id' => __('filament-menu::menu.errors.cannot_be_own_parent'),
            ]);
        }

        if ($parentId !== null && in_array($parentId, $item->descendantIds(), true)) {
            throw ValidationException::withMessages([
                'data.parent_id' => __('filament-menu::menu.errors.cannot_nest_under_descendant'),
            ]);
        }

        $this->assertCanBecomeNonNode($item, $data['type'] ?? null);
        $this->assertParentAllowsChild($parentId, $item);
        $this->assertInternalLinkIsAllowed($data, $item->id);
        $this->assertNodeSlugIsGloballyUnique($data, $item->id);

        $item->update($data);

        Notification::make()
            ->title(__('filament-menu::menu.notifications.updated'))
            ->success()
            ->send();

        $this->resetForm();
        $this->loadTree();
    }

    public function deleteItem(int $id): void
    {
        $item = MenuItem::findOrFail($id);
        $item->delete();

        Notification::make()
            ->title(__('filament-menu::menu.notifications.deleted'))
            ->success()
            ->send();

        $this->resetForm();
        $this->loadTree();
    }

    public function addChild(int $parentId): void
    {
        $parent = MenuItem::findOrFail($parentId);

        if (! $parent->canAcceptChild()) {
            Notification::make()
                ->title(__('filament-menu::menu.errors.parent_must_be_node'))
                ->danger()
                ->send();

            return;
        }

        $this->editing = false;
        $this->editItemId = null;

        $this->form->fill([
            'parent_id' => $parentId,
            'type' => 'internal',
            'linkable_type' => null,
            'target' => '_self',
            'is_published' => true,
            'ctas' => [],
        ]);
    }

    public function cancelEdit(): void
    {
        $this->resetForm();
    }

    public function indentItem(int $id): void
    {
        $item = MenuItem::query()->find($id);

        if ($item === null) {
            return;
        }

        $previousSibling = $this->previousSibling($item);

        if ($previousSibling === null || ! $previousSibling->isNode()) {
            Notification::make()
                ->title(__('filament-menu::menu.errors.cannot_indent'))
                ->warning()
                ->send();

            return;
        }

        if ($previousSibling->depth() + 1 + $item->subtreeDepth() > MenuItem::MAX_DEPTH) {
            Notification::make()
                ->title(__('filament-menu::menu.errors.cannot_indent'))
                ->warning()
                ->send();

            return;
        }

        $oldParentId = $item->parent_id;

        DB::transaction(function () use ($item, $previousSibling, $oldParentId): void {
            $nextSort = (int) $this->siblingsQuery($previousSibling->id)->max('sort_order');

            $item->update([
                'parent_id' => $previousSibling->id,
                'sort_order' => $nextSort + 1,
            ]);

            $this->resequenceChildren($oldParentId);
            $this->resequenceChildren($previousSibling->id);
        });

        $this->loadTree();
    }

    public function outdentItem(int $id): void
    {
        $item = MenuItem::query()->find($id);

        if ($item === null || $item->parent_id === null) {
            return;
        }

        $parent = MenuItem::query()->find($item->parent_id);

        if ($parent === null) {
            return;
        }

        $grandparentId = $parent->parent_id;
        $isFirstChild = $this->previousSibling($item) === null;

        DB::transaction(function () use ($item, $parent, $grandparentId, $isFirstChild): void {
            // First child: place before former parent so following siblings keep their place.
            // Otherwise: place immediately after former parent among its siblings.
            $targetSort = $isFirstChild
                ? (int) $parent->sort_order
                : (int) $parent->sort_order + 1;

            $this->siblingsQuery($grandparentId)
                ->where('sort_order', '>=', $targetSort)
                ->increment('sort_order');

            $item->update([
                'parent_id' => $grandparentId,
                'sort_order' => $targetSort,
            ]);

            $this->resequenceChildren($parent->id);
            $this->resequenceChildren($grandparentId);
        });

        $this->loadTree();
    }

    protected function previousSibling(MenuItem $item): ?MenuItem
    {
        return $this->siblingsQuery($item->parent_id)
            ->where(function ($query) use ($item): void {
                $query->where('sort_order', '<', $item->sort_order)
                    ->orWhere(function ($query) use ($item): void {
                        $query->where('sort_order', $item->sort_order)
                            ->where('id', '<', $item->id);
                    });
            })
            ->orderByDesc('sort_order')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * @return Builder<MenuItem>
     */
    protected function siblingsQuery(?int $parentId)
    {
        $query = MenuItem::query();

        if ($parentId === null) {
            $query->whereNull('parent_id');
        } else {
            $query->where('parent_id', $parentId);
        }

        return $query;
    }

    protected function resequenceChildren(?int $parentId): void
    {
        $siblings = $this->siblingsQuery($parentId)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        foreach ($siblings as $index => $sibling) {
            if ((int) $sibling->sort_order !== $index) {
                $sibling->update(['sort_order' => $index]);
            }
        }
    }

    public function saveOrder(array $order): void
    {
        if ($this->orderExceedsMaxDepth($order)) {
            Notification::make()
                ->title(__('filament-menu::menu.errors.max_depth', ['max' => MenuItem::MAX_DEPTH]))
                ->danger()
                ->send();

            $this->loadTree();

            return;
        }

        $order = $this->sanitizeOrderParents($order);

        if ($this->orderExceedsMaxDepth($order)) {
            Notification::make()
                ->title(__('filament-menu::menu.errors.max_depth', ['max' => MenuItem::MAX_DEPTH]))
                ->danger()
                ->send();

            $this->loadTree();

            return;
        }

        DB::transaction(function () use ($order): void {
            foreach ($order as $index => $itemData) {
                $this->updateOrderRecursive($itemData, $index, null, 1);
            }
        });

        $this->loadTree();
    }

    /**
     * @param  array<int, array{id: int, children?: array<int, array<string, mixed>>}>  $order
     */
    protected function orderExceedsMaxDepth(array $order, int $depth = 1): bool
    {
        foreach ($order as $itemData) {
            if ($depth > MenuItem::MAX_DEPTH) {
                return true;
            }

            if ($this->orderExceedsMaxDepth($itemData['children'] ?? [], $depth + 1)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array{id: int, children?: array<int, array<string, mixed>>}  $itemData
     */
    protected function updateOrderRecursive(array $itemData, int $index, ?int $parentId, int $depth): void
    {
        MenuItem::whereKey($itemData['id'])->update([
            'sort_order' => $index,
            'parent_id' => $parentId,
        ]);

        foreach ($itemData['children'] ?? [] as $childIndex => $childData) {
            $this->updateOrderRecursive($childData, $childIndex, $itemData['id'], $depth + 1);
        }
    }

    protected function resetForm(): void
    {
        $this->editItemId = null;
        $this->editing = false;

        $this->form->fill([
            'type' => 'internal',
            'target' => '_self',
            'is_published' => true,
            'parent_id' => null,
            'label' => ['cs' => '', 'en' => ''],
            'linkable_type' => null,
            'link' => null,
            'external_link' => [],
            'ctas' => [],
        ]);
    }

    /**
     * @return array<int|string, string>
     */
    protected function parentOptions(): array
    {
        $items = MenuItem::query()
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        $tree = MenuItem::nestCollection($items);
        $excludeIds = [];

        if ($this->editItemId !== null) {
            $editing = $items->firstWhere('id', $this->editItemId);

            if ($editing instanceof MenuItem) {
                $excludeIds = [$editing->id, ...$editing->descendantIds()];
            }
        }

        return $this->flattenParentOptions($tree, $excludeIds);
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     * @param  list<int>  $excludeIds
     * @return array<int, string>
     */
    protected function flattenParentOptions(array $items, array $excludeIds, int $depth = 1, string $prefix = ''): array
    {
        $options = [];

        foreach ($items as $item) {
            if (in_array($item['id'], $excludeIds, true)) {
                continue;
            }

            if ($depth >= MenuItem::MAX_DEPTH) {
                continue;
            }

            if (($item['type'] ?? null) !== MenuItem::TYPE_NODE) {
                $options += $this->flattenParentOptions(
                    $item['children'] ?? [],
                    $excludeIds,
                    $depth + 1,
                    $prefix.'— ',
                );

                continue;
            }

            $label = is_array($item['label'] ?? null)
                ? ($item['label']['cs'] ?? $item['label']['en'] ?? '')
                : (string) ($item['label'] ?? '');

            $options[$item['id']] = $prefix.$label;

            $options += $this->flattenParentOptions(
                $item['children'] ?? [],
                $excludeIds,
                $depth + 1,
                $prefix.'— ',
            );
        }

        return $options;
    }

    /**
     * @return array<string, string>
     */
    protected function linkableTypeOptions(): array
    {
        $registry = app(LinkableRegistry::class);
        $options = [];

        foreach ($registry->types() as $type) {
            $options[$type] = $registry->labelFor($type);
        }

        return $options;
    }

    protected function currentLinkableType(): ?string
    {
        $type = $this->data['linkable_type'] ?? null;

        return is_string($type) && $type !== '' ? $type : null;
    }

    /**
     * @return array<string, string>
     */
    protected function internalLinkOptions(?string $type = null): array
    {
        if (! filled($type)) {
            return [];
        }

        return app(MenuPathBuilder::class)->internalLinkOptions(onlyType: $type);
    }

    protected function resolveLinkOptionLabel(?string $value): ?string
    {
        if (! filled($value)) {
            return null;
        }

        return app(MenuPathBuilder::class)->internalLinkOptionLabel($value);
    }

    /**
     * @return array<string, list<mixed>>
     */
    protected function labelSlugTabs(): array
    {
        $tabs = [];

        foreach (config('filament-menu.locales', ['cs', 'en']) as $locale) {
            $tabs[$locale] = [
                TextInput::make("label.{$locale}")
                    ->label(__('filament-menu::menu.fields.label'))
                    ->required()
                    ->live(onBlur: true)
                    ->afterStateUpdated(function (Set $set, Get $get, ?string $state, ?string $old) use ($locale): void {
                        if ($get('type') !== MenuItem::TYPE_NODE) {
                            return;
                        }

                        AutoSlug::fromLocalizedField($locale)($set, $get, $state, $old);
                    }),
                TextInput::make("slug.{$locale}")
                    ->label(__('filament-menu::menu.fields.slug'))
                    ->allowHtmlValidationMessages()
                    ->visible(fn (Get $get): bool => $get('type') === MenuItem::TYPE_NODE)
                    ->dehydrated(fn (Get $get): bool => $get('type') === MenuItem::TYPE_NODE)
                    ->required(fn (Get $get): bool => $get('type') === MenuItem::TYPE_NODE),
                TextInput::make("external_link.{$locale}")
                    ->label(__('filament-menu::menu.fields.url'))
                    ->url()
                    ->placeholder('https://example.com')
                    ->visible(fn (Get $get): bool => $get('type') === MenuItem::TYPE_EXTERNAL)
                    ->dehydrated(fn (Get $get): bool => $get('type') === MenuItem::TYPE_EXTERNAL)
                    ->required(fn (Get $get): bool => $get('type') === MenuItem::TYPE_EXTERNAL),
            ];
        }

        return $tabs;
    }

    protected function assertNodeSlugIsGloballyUnique(array $data, ?int $ignoreId = null): void
    {
        if (($data['type'] ?? null) !== MenuItem::TYPE_NODE) {
            return;
        }

        $slug = $data['slug'] ?? [];
        $guard = app(GlobalSlugGuard::class);
        $messages = [];

        foreach (config('filament-menu.locales', ['cs', 'en']) as $locale) {
            $value = is_array($slug) ? trim((string) ($slug[$locale] ?? '')) : '';

            if ($value === '') {
                continue;
            }

            if ($guard->isTaken($value, GlobalSlugGuard::MENU_NODE_TYPE, $ignoreId)) {
                $messages["data.slug.{$locale}"] = $this->duplicateSlugMessage($value, $ignoreId);
            }
        }

        if ($messages !== []) {
            throw ValidationException::withMessages($messages);
        }
    }

    protected function duplicateSlugMessage(string $slug, ?int $ignoreId): string
    {
        return __('filament-menu::menu.validation.unique_content_slug');
    }

    /**
     * Hook for host apps (e.g. published-only checks). Links may be reused.
     *
     * @param  array<string, mixed>  $data
     */
    protected function assertInternalLinkIsAllowed(array $data, ?int $ignoreId = null): void
    {
        //
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function normalizeMenuItemData(array $data): array
    {
        unset($data['linkable_type']);

        /** @var list<string> $locales */
        $locales = config('filament-menu.locales', ['cs', 'en']);

        if (($data['type'] ?? null) === MenuItem::TYPE_EXTERNAL) {
            $external = is_array($data['external_link'] ?? null) ? $data['external_link'] : [];
            $translations = [];

            foreach ($locales as $locale) {
                $translations[$locale] = is_string($external[$locale] ?? null)
                    ? $external[$locale]
                    : '';
            }

            $data['link'] = $translations;
        } elseif (($data['type'] ?? null) === MenuItem::TYPE_INTERNAL) {
            $link = is_string($data['link'] ?? null) ? $data['link'] : '';
            $translations = [];

            foreach ($locales as $locale) {
                $translations[$locale] = $link;
            }

            $data['link'] = $translations;
        } else {
            $translations = [];

            foreach ($locales as $locale) {
                $translations[$locale] = '';
            }

            $data['link'] = $translations;
        }

        unset($data['external_link']);

        $data = $this->normalizeNodeCta($data, $locales);

        if (($data['type'] ?? null) === MenuItem::TYPE_NODE) {
            $data['target'] = '_self';

            $label = $data['label'] ?? [];
            $slug = $data['slug'] ?? [];

            foreach ($locales as $locale) {
                $labelValue = is_array($label) ? (string) ($label[$locale] ?? '') : '';
                $slugValue = is_array($slug) ? (string) ($slug[$locale] ?? '') : '';

                if ($slugValue === '' && $labelValue !== '') {
                    $slug[$locale] = AutoSlug::make($labelValue);
                }
            }

            $data['slug'] = $slug;
        } else {
            $data['slug'] = [];
        }

        return $data;
    }

    protected function nodeCtaRepeater(): Repeater
    {
        return Repeater::make('ctas')
            ->label(__('filament-menu::menu.fields.cta'))
            ->schema($this->nodeCtaItemSchema())
            ->maxItems(MenuItem::nodeCtaMax())
            ->defaultItems(0)
            ->reorderable()
            ->addActionLabel(__('filament-menu::menu.fields.cta_add'))
            ->itemLabel(fn (): string => __('filament-menu::menu.fields.cta_item'))
            ->visible(fn (Get $get): bool => $this->nodeCtaIsVisible($get))
            ->columnSpanFull();
    }

    /**
     * @return list<Select|TextInput>
     */
    protected function nodeCtaItemSchema(): array
    {
        $schema = [
            Select::make('type')
                ->label(__('filament-menu::menu.fields.cta_type'))
                ->placeholder(__('filament-menu::menu.fields.cta_type_options.none'))
                ->options([
                    MenuItem::TYPE_INTERNAL => __('filament-menu::menu.fields.link_type_options.internal'),
                    MenuItem::TYPE_EXTERNAL => __('filament-menu::menu.fields.link_type_options.external'),
                ])
                ->nullable()
                ->live()
                ->afterStateUpdated(function (Set $set): void {
                    $set('linkable_type', null);
                    $set('link', null);
                    $set('label', []);
                    $set('external_link', []);
                }),
            Select::make('linkable_type')
                ->label(__('filament-menu::menu.fields.linkable_type'))
                ->options(fn (): array => $this->linkableTypeOptions())
                ->required()
                ->live()
                ->visible(fn (Get $get): bool => $get('type') === MenuItem::TYPE_INTERNAL)
                ->afterStateUpdated(function (Set $set): void {
                    $set('link', null);
                }),
            Select::make('link')
                ->label(__('filament-menu::menu.fields.link_target'))
                ->options(fn (Get $get): array => $this->internalLinkOptions($this->stringState($get('linkable_type'))))
                ->searchable()
                ->native(false)
                ->getOptionLabelUsing(fn ($value): ?string => $this->resolveLinkOptionLabel(
                    is_string($value) ? $value : null,
                ))
                ->helperText(function (Get $get): ?string {
                    $type = $this->stringState($get('linkable_type'));

                    if ($type === null || $this->internalLinkOptions($type) !== []) {
                        return null;
                    }

                    return __('filament-menu::menu.fields.link_target_empty');
                })
                ->required()
                ->visible(fn (Get $get): bool => $get('type') === MenuItem::TYPE_INTERNAL && $this->stringState($get('linkable_type')) !== null)
                ->dehydrated(fn (Get $get): bool => $get('type') === MenuItem::TYPE_INTERNAL)
                ->key(fn (Get $get): string => 'menu-cta-link-target-'.($this->stringState($get('linkable_type')) ?? 'none')),
            Select::make('target')
                ->label(__('filament-menu::menu.fields.target_window'))
                ->options([
                    '_self' => __('filament-menu::menu.fields.target_options._self'),
                    '_blank' => __('filament-menu::menu.fields.target_options._blank'),
                ])
                ->default('_self')
                ->visible(fn (Get $get): bool => in_array($get('type'), [MenuItem::TYPE_INTERNAL, MenuItem::TYPE_EXTERNAL], true)),
        ];

        foreach (config('filament-menu.locales', ['cs', 'en']) as $locale) {
            $localeLabel = TranslatableTabs::localeLabel($locale);

            $schema[] = TextInput::make("label.{$locale}")
                ->label(__('filament-menu::menu.fields.cta_label').' ('.$localeLabel.')')
                ->visible(fn (Get $get): bool => $get('type') === MenuItem::TYPE_EXTERNAL)
                ->dehydrated(fn (Get $get): bool => $get('type') === MenuItem::TYPE_EXTERNAL)
                ->required(fn (Get $get): bool => $get('type') === MenuItem::TYPE_EXTERNAL);
            $schema[] = TextInput::make("external_link.{$locale}")
                ->label(__('filament-menu::menu.fields.cta_url').' ('.$localeLabel.')')
                ->url()
                ->placeholder('https://example.com')
                ->visible(fn (Get $get): bool => $get('type') === MenuItem::TYPE_EXTERNAL)
                ->dehydrated(fn (Get $get): bool => $get('type') === MenuItem::TYPE_EXTERNAL)
                ->required(fn (Get $get): bool => $get('type') === MenuItem::TYPE_EXTERNAL);
        }

        return $schema;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<string>  $locales
     * @return array<string, mixed>
     */
    protected function normalizeNodeCta(array $data, array $locales): array
    {
        $parentId = $data['parent_id'] ?? null;
        $allowed = ($data['type'] ?? null) === MenuItem::TYPE_NODE
            && MenuItem::allowsNodeCta($this->depthForParentId($parentId));
        $items = is_array($data['ctas'] ?? null) ? $data['ctas'] : [];

        if (! $allowed) {
            $data['ctas'] = [];

            return $data;
        }

        $normalized = [];

        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }

            $cta = $this->normalizeNodeCtaItem($item, $locales);

            if ($cta === null) {
                continue;
            }

            $normalized[] = $cta;

            if (count($normalized) >= MenuItem::nodeCtaMax()) {
                break;
            }
        }

        $data['ctas'] = $normalized;

        return $data;
    }

    /**
     * @param  array<string, mixed>  $item
     * @param  list<string>  $locales
     * @return array{type: string, target: string, link: array<string, string>, label: array<string, string>|null}|null
     */
    protected function normalizeNodeCtaItem(array $item, array $locales): ?array
    {
        $ctaType = $item['type'] ?? null;

        if (! in_array($ctaType, [MenuItem::TYPE_INTERNAL, MenuItem::TYPE_EXTERNAL], true)) {
            return null;
        }

        $target = ($item['target'] ?? '_self') === '_blank' ? '_blank' : '_self';

        if ($ctaType === MenuItem::TYPE_EXTERNAL) {
            $external = is_array($item['external_link'] ?? null) ? $item['external_link'] : [];
            $label = is_array($item['label'] ?? null) ? $item['label'] : [];
            $linkTranslations = [];
            $labelTranslations = [];

            foreach ($locales as $locale) {
                $linkTranslations[$locale] = is_string($external[$locale] ?? null)
                    ? $external[$locale]
                    : '';
                $labelTranslations[$locale] = is_string($label[$locale] ?? null)
                    ? $label[$locale]
                    : '';
            }

            return [
                'type' => $ctaType,
                'target' => $target,
                'link' => $linkTranslations,
                'label' => $labelTranslations,
            ];
        }

        $link = is_string($item['link'] ?? null) ? $item['link'] : '';
        $translations = [];

        foreach ($locales as $locale) {
            $translations[$locale] = $link;
        }

        return [
            'type' => $ctaType,
            'target' => $target,
            'link' => $translations,
            'label' => null,
        ];
    }

    protected function nodeCtaIsVisible(Get $get): bool
    {
        return $get('type') === MenuItem::TYPE_NODE
            && MenuItem::allowsNodeCta($this->depthForParentId($get('parent_id')));
    }

    protected function depthForParentId(mixed $parentId): int
    {
        if ($parentId === null || $parentId === '') {
            return 1;
        }

        $parent = MenuItem::query()->find((int) $parentId);

        return $parent instanceof MenuItem ? $parent->depth() + 1 : 1;
    }

    protected function stringState(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * @return array{ctas: list<array<string, mixed>>}
     */
    protected function ctaFormState(MenuItem $item): array
    {
        /** @var list<string> $locales */
        $locales = config('filament-menu.locales', ['cs', 'en']);
        $primaryLocale = $locales[0] ?? 'cs';
        $ctas = is_array($item->ctas) ? $item->ctas : [];
        $state = [];

        foreach ($ctas as $cta) {
            if (! is_array($cta)) {
                continue;
            }

            $type = $cta['type'] ?? null;
            $link = is_array($cta['link'] ?? null) ? $cta['link'] : [];
            $label = is_array($cta['label'] ?? null) ? $cta['label'] : [];
            $isExternal = $type === MenuItem::TYPE_EXTERNAL;
            $internalLink = $type === MenuItem::TYPE_INTERNAL
                ? (string) ($link[$primaryLocale] ?? collect($link)->first(fn ($value): bool => is_string($value) && $value !== '') ?? '')
                : null;

            $state[] = [
                'type' => $type,
                'linkable_type' => MenuItem::parseInternalLink($internalLink)['type'] ?? null,
                'link' => $internalLink,
                'label' => $isExternal ? $label : [],
                'external_link' => $isExternal ? $link : [],
                'target' => ($cta['target'] ?? '_self') === '_blank' ? '_blank' : '_self',
            ];
        }

        return [
            'ctas' => $state,
        ];
    }

    /**
     * Promote children of non-node parents so drag/reorder is never blocked by legacy nesting.
     *
     * @param  array<int, array{id: int, children?: array<int, array<string, mixed>>}>  $order
     * @return array<int, array{id: int, children: array<int, array<string, mixed>>}>
     */
    protected function sanitizeOrderParents(array $order): array
    {
        $result = [];

        foreach ($order as $itemData) {
            $id = (int) $itemData['id'];
            $children = $this->sanitizeOrderParents($itemData['children'] ?? []);
            $parent = MenuItem::query()->find($id);

            if ($parent?->isNode()) {
                $result[] = [
                    'id' => $id,
                    'children' => $children,
                ];

                continue;
            }

            $result[] = [
                'id' => $id,
                'children' => [],
            ];

            foreach ($children as $child) {
                $result[] = $child;
            }
        }

        return $result;
    }

    protected function assertCanBecomeNonNode(MenuItem $item, ?string $type): void
    {
        if ($type === MenuItem::TYPE_NODE || $type === $item->type) {
            return;
        }

        if ($item->isNode() && $item->children()->exists()) {
            throw ValidationException::withMessages([
                'data.type' => __('filament-menu::menu.errors.node_has_children'),
            ]);
        }
    }

    protected function assertParentAllowsChild(?int $parentId, ?MenuItem $item = null): void
    {
        if ($parentId === null) {
            if ($item !== null && 1 + $item->subtreeDepth() > MenuItem::MAX_DEPTH) {
                throw ValidationException::withMessages([
                    'data.parent_id' => __('filament-menu::menu.errors.max_depth', ['max' => MenuItem::MAX_DEPTH]),
                ]);
            }

            return;
        }

        $parent = MenuItem::findOrFail($parentId);

        if (! $parent->isNode()) {
            throw ValidationException::withMessages([
                'data.parent_id' => __('filament-menu::menu.errors.parent_must_be_node'),
            ]);
        }

        $parentDepth = $parent->depth();
        $subtreeDepth = $item?->subtreeDepth() ?? 0;

        if ($parentDepth + 1 + $subtreeDepth > MenuItem::MAX_DEPTH) {
            throw ValidationException::withMessages([
                'data.parent_id' => __('filament-menu::menu.errors.max_depth', ['max' => MenuItem::MAX_DEPTH]),
            ]);
        }
    }
}
