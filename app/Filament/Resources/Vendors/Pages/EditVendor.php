<?php

namespace App\Filament\Resources\Vendors\Pages;

use App\Catalog\VendorText;
use App\Filament\Resources\Vendors\VendorResource;
use App\Models\VendorVideo;
use App\Support\VendorPackages;
use App\Support\VendorPhotos;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Forms\Components\Repeater;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Icons\Heroicon;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use RuntimeException;

class EditVendor extends EditRecord
{
    protected static string $resource = VendorResource::class;

    /** Teks halaman yang di-refresh di form setelah "Tulis ulang dari rincian" (dan disimpan kosong oleh simpan). */
    private const TEXT_FIELDS = ['writeup', 'price_note', 'faqs'];

    protected function getHeaderActions(): array
    {
        return [
            Action::make('site')->label('Lihat di situs')->icon(Heroicon::OutlinedArrowTopRightOnSquare)->color('gray')
                ->url(fn () => VendorResource::publicUrl($this->record))->openUrlInNewTab(),
            Action::make('regenerate')->label('Tulis ulang dari rincian')->icon(Heroicon::OutlinedArrowPath)->color('gray')
                ->requiresConfirmation()
                ->modalHeading('Tulis ulang teks halaman?')
                ->modalDescription('Deskripsi, catatan harga, dan tanya jawab ditulis ulang dari rincian yang tersimpan. Editan teks sebelumnya hilang. Simpan perubahan rincian dulu.')
                ->action(function () {
                    VendorText::regenerate($this->record);
                    $this->refreshFormData(self::TEXT_FIELDS);
                    Notification::make()->title('Teks ditulis ulang')->success()->send();
                }),
            DeleteAction::make()->modalDescription('Vendor juga dikeluarkan dari bundle dan koleksi yang memuatnya.'),
        ];
    }

    /**
     * Video vendor ini untuk bagian "Video" di form (status tampil apa adanya; diperbarui oleh poll).
     *
     * @return list<array<string, mixed>>
     */
    public function videos(): array
    {
        return $this->record->videos()->get()->map(fn (VendorVideo $v) => [
            'id' => $v->id, 'status' => $v->status, 'status_label' => $v->statusLabel(), 'error' => $v->error,
            'caption' => $v->caption, 'bytes' => $v->bytes, 'poster_url' => $v->posterUrl(),
        ])->all();
    }

    /** Segarkan daftar video tanpa menyentuh isian lain di form. */
    public function refreshVideos(): void
    {
        // Poll Livewire mengisi ulang state publik lewat render(); tidak ada yang perlu ditulis di sini,
        // cukup render ulang supaya videos() terbaca lagi oleh komponen video.
    }

    /** Unggahan atau link yang belum sempat diproses (mis. Simpan ditekan sebelum unggahan selesai). */
    private array $pendingUploads = [];

    private string $pendingUrls = '';

    private array $pendingPackageUploads = [];

    private string $pendingPackageUrls = '';

    protected function mutateFormDataBeforeSave(array $data): array
    {
        $this->pendingUploads = array_values(array_filter((array) ($data['new_photos'] ?? [])));
        $this->pendingUrls = (string) ($data['new_photo_urls'] ?? '');
        $this->pendingPackageUploads = array_values(array_filter((array) ($data['new_package_photos'] ?? [])));
        $this->pendingPackageUrls = (string) ($data['new_package_urls'] ?? '');
        unset($data['new_photos'], $data['new_photo_urls']);
        unset($data['new_package_photos'], $data['new_package_urls']);
        // Form hanya memuat sebagian kunci specs (mis. takeout_max tidak lagi tampil); rincian lama yang
        // tidak ada di form dipertahankan, rincian yang diedit menimpa.
        $data['specs'] = array_replace($this->record->specs ?? [], $data['specs'] ?? []);
        // Teks halaman yang dikosongkan admin disimpan '' / [] (bukan null), supaya VendorText::fill tidak
        // mengisinya lagi dari template.
        foreach (self::TEXT_FIELDS as $field) {
            if (blank($data[$field] ?? null)) {
                $data[$field] = $field === 'faqs' ? [] : '';
            }
        }

        return $data;
    }

    /** Teks yang masih null (vendor lama) diisi template; teks yang dikosongkan admin ('' / []) tidak disentuh.
     *  Lalu sisa foto baru dan gambar paket. */
    protected function afterSave(): void
    {
        VendorText::fill($this->record);
        if ($this->pendingUploads) {
            $this->addPhotoFiles($this->pendingUploads, refresh: false);
        }
        if (trim($this->pendingUrls) !== '') {
            $this->addPhotoLinks($this->pendingUrls, refresh: false);
        }
        if ($this->pendingPackageUploads) {
            $this->addPackageFiles($this->pendingPackageUploads, refresh: false);
        }
        if (trim($this->pendingPackageUrls) !== '') {
            $this->addPackageLinks($this->pendingPackageUrls, refresh: false);
        }
        $this->pendingUploads = [];
        $this->pendingUrls = '';
        $this->pendingPackageUploads = [];
        $this->pendingPackageUrls = '';
        // Isi ulang seluruh form dari database: teks yang baru diisi dan daftar foto ikut tampil.
        $this->record->refresh();
        $this->fillForm();
    }

    /** Dipanggil begitu unggahan selesai: setiap file langsung jadi foto vendor. File sementara yang sudah
     *  diproses (dan dihapus) dilewati, kalau pembaruan yang sama datang dua kali. */
    public function addPhotoFiles(array $files, bool $refresh = true): void
    {
        $submitted = array_keys($files);
        $files = array_filter($files, fn ($f) => is_string($f) || ($f instanceof TemporaryUploadedFile && $f->exists()));
        $this->addPhotos(array_map(fn ($file) => [
            is_string($file) ? basename($file) : $file->getClientOriginalName(),
            function () use ($file) {
                if (is_string($file)) {   // path di disk public (unggahan lama)
                    return VendorPhotos::addUpload($this->record, $file);
                }
                try {
                    return VendorPhotos::addBytes($this->record, $file->get());
                } finally {
                    $file->delete();
                }
            },
        ], $files), $refresh);
        if ($files) {
            // Kunci state = serverId di FilePond: kotak unggah membuang file yang sudah diproses.
            $this->dispatch('vendor-photos-processed', keys: array_map('strval', array_keys($files)));
        }
        if ($refresh && $submitted) {
            // File sementara sudah dihapus di atas; buang juga dari state kotak unggah. Kalau tidak, Simpan
            // memvalidasi ukuran file yang sudah tidak ada -> UnableToRetrieveMetadata (notifikasi galat).
            $this->data['new_photos'] = array_diff_key((array) ($this->data['new_photos'] ?? []), array_flip($submitted));
        }
    }

    /** Dipanggil dari `afterStateUpdated` FileUpload gambar paket: langsung simpan. */
    public function addPackageFiles(array $files, bool $refresh = true): void
    {
        $files = array_filter($files, fn ($f) => is_string($f) || ($f instanceof TemporaryUploadedFile && $f->exists()));
        $this->addPackages(array_map(fn ($file) => [
            is_string($file) ? basename($file) : $file->getClientOriginalName(),
            function () use ($file) {
                if (is_string($file)) {
                    return VendorPackages::addUpload($this->record, $file);
                }
                try {
                    return VendorPackages::addBytes($this->record, $file->get());
                } finally {
                    $file->delete();
                }
            },
        ], $files), $refresh);
        if ($files) {
            $this->dispatch('vendor-packages-processed', keys: array_map('strval', array_keys($files)));
        }
    }

    /** Tombol "Tambah dari link" untuk gambar paket. */
    public function addPackageLinks(string $text, bool $refresh = true): void
    {
        $urls = array_values(array_filter(array_map('trim', preg_split('/\\R/', $text))));
        $this->addPackages(array_map(fn ($url) => [$url, fn () => VendorPackages::addUrl($this->record, $url)], $urls), $refresh);
    }

    /** @param  list<array{0:string, 1:callable}>  $jobs  [label, tambah] */
    private function addPackages(array $jobs, bool $refresh): void
    {
        $added = 0;
        $errors = [];
        foreach ($jobs as [$label, $add]) {
            try {
                $add();
                $added++;
            } catch (RuntimeException $e) {
                $errors[] = $label.': '.$e->getMessage();
            }
        }
        if ($added) {
            Notification::make()->title($added.' gambar paket ditambahkan')->success()->send();
            if ($refresh) {
                $this->appendNewPackagesToList();
            }
        }
        if ($errors) {
            Notification::make()->title('Sebagian gambar paket tidak tersimpan')->body(implode("\n", $errors))->danger()->persistent()->send();
        }
    }

    /** Tambahkan gambar paket baru ke daftar tanpa membuang urutan/keterangan yang belum disimpan. */
    private function appendNewPackagesToList(): void
    {
        $list = $this->form->getComponent(fn ($c) => $c instanceof Repeater && $c->getName() === 'vendorPackages', withHidden: true);
        if (! $list) {
            return;
        }
        $current = (array) $list->getRawState();
        $list->clearCachedExistingRecords();
        $list->fillFromRelationship();
        $fresh = (array) $list->getRawState();
        $list->state($current + array_diff_key($fresh, $current));
    }

    /** Tombol "Tambah dari link": satu link per baris. */
    public function addPhotoLinks(string $text, bool $refresh = true): void
    {
        $urls = array_values(array_filter(array_map('trim', preg_split('/\R/', $text))));
        $this->addPhotos(array_map(fn ($url) => [$url, fn () => VendorPhotos::addUrl($this->record, $url)], $urls), $refresh);
    }

    /** @param  list<array{0:string, 1:callable}>  $jobs  [label, tambah] */
    private function addPhotos(array $jobs, bool $refresh): void
    {
        $added = 0;
        $errors = [];
        foreach ($jobs as [$label, $add]) {
            try {
                $add();
                $added++;
            } catch (RuntimeException $e) {
                $errors[] = $label.': '.$e->getMessage();
            }
        }

        if ($added) {
            Notification::make()->title($added.' foto ditambahkan')->success()->send();
            if ($refresh) {
                $this->appendNewPhotosToList();
            }
        }
        if ($errors) {
            Notification::make()->title('Sebagian foto tidak tersimpan')->body(implode("\n", $errors))->danger()->persistent()->send();
        }
    }

    /** Tambahkan foto baru ke daftar tanpa membuang urutan/keterangan yang belum disimpan. */
    private function appendNewPhotosToList(): void
    {
        $list = $this->form->getComponent(fn ($c) => $c instanceof Repeater && $c->getName() === 'vendorPhotos', withHidden: true);
        if (! $list) {
            return;
        }
        $current = (array) $list->getRawState();
        $list->clearCachedExistingRecords();
        $list->fillFromRelationship();
        $fresh = (array) $list->getRawState();
        $list->state($current + array_diff_key($fresh, $current));
    }
}
