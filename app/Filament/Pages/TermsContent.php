<?php

namespace App\Filament\Pages;

use App\Models\Setting;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\MarkdownEditor;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Exceptions\Halt;
use Filament\Support\Icons\Heroicon;

/**
 * Isi halaman publik /syarat-ketentuan (card #45): Markdown di setting `terms_body` dan
 * tanggal pembaruan `terms_updated_at` (diisi ulang setiap kali disimpan).
 */
class TermsContent extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentText;

    protected static string|\UnitEnum|null $navigationGroup = 'Konten';

    protected static ?string $navigationLabel = 'Syarat & ketentuan';

    protected static ?string $title = 'Syarat & ketentuan';

    protected static ?string $slug = 'syarat-ketentuan';

    public ?array $data = [];

    public function mount(): void
    {
        $this->form->fill(['terms_body' => Setting::value('terms_body') ?? '']);
    }

    public function form(Schema $schema): Schema
    {
        return $schema->statePath('data')->components([
            Section::make('Isi halaman')
                ->description('Tampil di halaman publik /syarat-ketentuan. Tulis dengan Markdown: ## untuk subjudul, - untuk daftar, **tebal** untuk penekanan. Judul halaman dan tanggal "Terakhir diperbarui" ditampilkan otomatis; tanggalnya diperbarui setiap kali disimpan.')
                ->components([
                    MarkdownEditor::make('terms_body')->hiddenLabel()->required()->columnSpanFull()
                        ->fileAttachments(false)
                        ->toolbarButtons([
                            ['bold', 'italic', 'strike', 'link'],
                            ['heading'],
                            ['blockquote', 'bulletList', 'orderedList'],
                            ['undo', 'redo'],
                        ]),
                ]),
        ]);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Form::make([EmbeddedSchema::make('form')])
                ->id('form')
                ->livewireSubmitHandler('save')
                ->footer([
                    Actions::make([
                        Action::make('save')->label('Simpan')->submit('save')->keyBindings(['mod+s']),
                        Action::make('view')->label('Lihat halaman')->color('gray')->url('/syarat-ketentuan')->openUrlInNewTab(),
                    ]),
                ]),
        ]);
    }

    public function save(): void
    {
        try {
            $state = $this->form->getState();
        } catch (Halt) {
            return; // pesan sudah ditampilkan
        }

        Setting::put('terms_body', (string) $state['terms_body']);
        Setting::put('terms_updated_at', now()->toDateString());

        $this->form->fill(['terms_body' => Setting::value('terms_body') ?? '']);
        Notification::make()->title('Syarat & ketentuan disimpan')->success()->send();
    }
}
