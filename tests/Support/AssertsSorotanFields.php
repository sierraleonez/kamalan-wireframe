<?php

namespace Tests\Support;

use App\Filament\Resources\Vendors\Pages\CreateVendor;
use App\Models\Category;
use Filament\Schemas\Components\Section;
use Livewire\Livewire;

/**
 * Field bagian Sorotan sebuah kategori harus persis daftar yang disepakati, tidak lebih dan tidak
 * kurang: dibaca dari schema form setelah filter visible() diterapkan, sama seperti yang dilihat admin.
 */
trait AssertsSorotanFields
{
    /** Semua field yang pernah ada di bagian Sorotan; label per kategori dicek terhadap daftar ini. */
    private const SOROTAN_FIELDS = ['halal', 'specs.takeout_max', 'cap_min', 'service_style_text', 'catering_type',
        'entertainment_type', 'specs.duration_min', 'service_area',
        'setting', 'decor_installation', 'decor_customization', 'styling_type', 'home_service',
        'doc_type', 'av_scope', 'cap_max', 'av_operator',
        'souvenir_type', 'specs.min_order', 'souvenir_customization'];

    /** @param list<string> $expected */
    private function assertSorotanFields(string $slug, array $expected): void
    {
        $lw = Livewire::test(CreateVendor::class)->fillForm(['category_id' => Category::where('slug', $slug)->sole()->id]);
        $section = collect($lw->instance()->form->getComponents(withHidden: true))
            ->first(fn ($s) => $s instanceof Section && $s->getHeading() === 'Sorotan');
        $names = [];
        foreach ($section->getChildSchemas() as $child) {
            foreach ($child->getFlatFields() as $field) {
                $names[] = $field->getName();
            }
        }
        $this->assertEqualsCanonicalizing($expected, array_values(array_intersect(self::SOROTAN_FIELDS, $names)), "Field Sorotan {$slug}");
    }
}
