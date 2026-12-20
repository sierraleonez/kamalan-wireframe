<?php

namespace Tests\Support;

use App\Filament\Resources\Vendors\Pages\CreateVendor;
use App\Models\Category;
use Filament\Schemas\Components\Section;
use Livewire\Livewire;

/**
 * Field bagian Sorotan sebuah kategori harus persis daftar yang disepakati, tidak lebih dan tidak
 * kurang: dibaca dari schema form setelah filter visible() diterapkan, sama seperti yang dilihat admin.
 * Semua field yang tampil dibandingkan apa adanya; tidak ada daftar nama yang menyaringnya.
 */
trait AssertsSorotanFields
{
    /**
     * Nama semua field yang tampil (setelah visible()) di bagian Sorotan untuk kategori $slug.
     *
     * @return list<string>
     */
    private function sorotanFieldNames(string $slug): array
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

        return $names;
    }

    /** @param list<string> $expected */
    private function assertSorotanFields(string $slug, array $expected): void
    {
        $this->assertEqualsCanonicalizing($expected, $this->sorotanFieldNames($slug), "Field Sorotan {$slug}");
    }
}
