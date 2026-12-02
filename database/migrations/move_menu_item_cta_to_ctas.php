<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('menu_items')) {
            return;
        }

        if (! Schema::hasColumn('menu_items', 'ctas')) {
            Schema::table('menu_items', function (Blueprint $table): void {
                $table->json('ctas')->nullable()->after('target');
            });
        }

        if (! Schema::hasColumn('menu_items', 'cta_type')) {
            return;
        }

        $columns = ['id', 'cta_type'];

        foreach (['cta_link', 'cta_label', 'cta_target'] as $column) {
            if (Schema::hasColumn('menu_items', $column)) {
                $columns[] = $column;
            }
        }

        $rows = DB::table('menu_items')->select($columns)->get();

        foreach ($rows as $row) {
            $cta = $this->ctaFromLegacyRow($row);

            DB::table('menu_items')->where('id', $row->id)->update([
                'ctas' => json_encode($cta === null ? [] : [$cta]),
            ]);
        }

        $columns = array_values(array_filter(
            ['cta_label', 'cta_target', 'cta_link', 'cta_type'],
            fn (string $column): bool => Schema::hasColumn('menu_items', $column),
        ));

        if ($columns === []) {
            return;
        }

        Schema::table('menu_items', function (Blueprint $table) use ($columns): void {
            $table->dropColumn($columns);
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('menu_items')) {
            return;
        }

        if (! Schema::hasColumn('menu_items', 'cta_type')) {
            Schema::table('menu_items', function (Blueprint $table): void {
                $table->string('cta_type')->nullable()->after('target');
            });
        }

        if (! Schema::hasColumn('menu_items', 'cta_link')) {
            Schema::table('menu_items', function (Blueprint $table): void {
                $table->json('cta_link')->nullable()->after('cta_type');
            });
        }

        if (! Schema::hasColumn('menu_items', 'cta_label')) {
            Schema::table('menu_items', function (Blueprint $table): void {
                $table->json('cta_label')->nullable()->after('cta_link');
            });
        }

        if (! Schema::hasColumn('menu_items', 'cta_target')) {
            Schema::table('menu_items', function (Blueprint $table): void {
                $table->string('cta_target')->default('_self')->after('cta_label');
            });
        }

        if (! Schema::hasColumn('menu_items', 'ctas')) {
            return;
        }

        $rows = DB::table('menu_items')->select(['id', 'ctas'])->get();

        foreach ($rows as $row) {
            $decoded = $this->decodeJson($row->ctas);
            $first = is_array($decoded) ? ($decoded[0] ?? null) : null;
            $type = is_array($first) ? ($first['type'] ?? null) : null;
            $valid = in_array($type, ['internal', 'external'], true);

            DB::table('menu_items')->where('id', $row->id)->update([
                'cta_type' => $valid ? $type : null,
                'cta_link' => $valid && is_array($first['link'] ?? null) ? json_encode($first['link']) : null,
                'cta_label' => $valid && $type === 'external' && is_array($first['label'] ?? null)
                    ? json_encode($first['label'])
                    : null,
                'cta_target' => $valid && ($first['target'] ?? '_self') === '_blank' ? '_blank' : '_self',
            ]);
        }

        Schema::table('menu_items', function (Blueprint $table): void {
            $table->dropColumn('ctas');
        });
    }

    /**
     * @return array{type: string, target: string, link: array<string, string>, label: array<string, string>|null}|null
     */
    private function ctaFromLegacyRow(object $row): ?array
    {
        $type = property_exists($row, 'cta_type') ? $row->cta_type : null;

        if (! in_array($type, ['internal', 'external'], true)) {
            return null;
        }

        $link = property_exists($row, 'cta_link') ? $this->decodeJson($row->cta_link) : null;
        $label = $type === 'external' && property_exists($row, 'cta_label')
            ? $this->decodeJson($row->cta_label)
            : null;
        $target = property_exists($row, 'cta_target') ? $row->cta_target : '_self';

        return [
            'type' => $type,
            'target' => $target === '_blank' ? '_blank' : '_self',
            'link' => is_array($link) ? $link : [],
            'label' => is_array($label) ? $label : null,
        ];
    }

    private function decodeJson(mixed $value): mixed
    {
        if (is_array($value)) {
            return $value;
        }

        if (! is_string($value) || $value === '') {
            return null;
        }

        $decoded = json_decode($value, true);

        return json_last_error() === JSON_ERROR_NONE ? $decoded : null;
    }
};
