<?php

namespace BrainzStudios\FilamentMenu;

use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;

class FilamentMenuServiceProvider extends PackageServiceProvider
{
    public function configurePackage(Package $package): void
    {
        $package
            ->name('filament-menu')
            ->hasConfigFile('filament-menu')
            ->hasViews()
            ->hasTranslations()
            ->hasMigrations(
                'create_menu_items_table',
                'drop_seo_columns_from_menu_items_table',
                'make_menu_item_link_translatable',
                'add_cta_to_menu_items_table',
                'add_cta_label_to_menu_items_table',
                'move_menu_item_cta_to_ctas',
            );
    }

    public function packageBooted(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations/move_menu_item_cta_to_ctas.php');

        $this->publishes([
            __DIR__.'/../resources/js/Sortable.min.js' => public_path('vendor/filament-menu/Sortable.min.js'),
        ], 'filament-menu-assets');
    }
}
