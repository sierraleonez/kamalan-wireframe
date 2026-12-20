<?php

namespace App\Filament\Resources\Vendors\Pages;

use App\Catalog\VendorText;
use App\Filament\Resources\Vendors\VendorResource;
use App\Support\VendorPackages;
use App\Support\VendorPhotos;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CreateVendor extends CreateRecord
{
    protected static string $resource = VendorResource::class;

    /** Teks halaman yang masih null (belum pernah disentuh) diisi template; teks yang sengaja dikosongkan admin
     *  disimpan kosong ('' / []) supaya tidak diisi template. 'included' tidak diisi template di admin. */
    private const TEXT_FIELDS = ['writeup', 'price_note', 'included', 'faqs'];

    private array $packageUploads = [];

    private string $packageUrls = '';

    private array $uploads = [];

    private string $urls = '';

    /**
     * Slug kosong diisi dari Nama di server (cadangan kalau pengisian di browser tidak jalan) sebelum
     * validasi, supaya aturan wajib, unik, dan format tetap berlaku pada slug akhir.
     */
    protected function beforeValidate(): void
    {
        $slug = $this->form->getRawState()['slug'] ?? null;
        $name = $this->form->getRawState()['name'] ?? null;

        if (blank($slug) && filled($name)) {
            // Hanya isian slug; jangan pakai fill() supaya foto yang sudah diunggah tidak tersentuh.
            $this->data['slug'] = Str::slug((string) $name);
        }
    }

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $this->uploads = array_values(array_filter((array) ($data['new_photos'] ?? [])));
        $this->urls = (string) ($data['new_photo_urls'] ?? '');
        $this->packageUploads = array_values(array_filter((array) ($data['new_package_photos'] ?? [])));
        $this->packageUrls = (string) ($data['new_package_urls'] ?? '');
        unset($data['new_photos'], $data['new_photo_urls'], $data['vendorPhotos']);
        unset($data['new_package_photos'], $data['new_package_urls'], $data['vendorPackages']);

        if (! isset($data['halal']) || blank($data['halal'])) {
            $data['halal'] = 'unknown';
        }

        // Kolom teks yang kosong disimpan sebagai '' atau [] (bukan null), supaya VendorText::fill tidak
        // mengisinya dari template. null hanya untuk vendor lama (belum pernah disimpan lewat form).
        foreach (self::TEXT_FIELDS as $field) {
            if (! blank($data[$field] ?? null)) {
                continue;
            }
            $data[$field] = $field === 'faqs' ? [] : ($field === 'included' ? null : '');
        }

        return $data;
    }

    /** Vendor dan foto pertamanya dibuat bersama: kalau tidak satu pun foto bisa disimpan, vendor tidak dibuat. */
    protected function handleRecordCreation(array $data): Model
    {
        return DB::transaction(function () use ($data) {
            $record = parent::handleRecordCreation($data);
            // Unggahan sementara dibuang (di VendorPhotos) dan pemberitahuan dikirim hanya setelah commit;
            // kalau transaksi di-rollback, unggahan tetap ada untuk dicoba lagi.
            [$added, $errors] = VendorPhotos::addFromForm($record, $this->uploads, $this->urls);
            if (! $added) {
                throw ValidationException::withMessages([
                    'data.new_photos' => $errors ? implode(' ', $errors) : 'Tambahkan minimal satu foto.',
                ]);
            }
            if ($errors) {
                DB::afterCommit(fn () => Notification::make()->title('Sebagian foto tidak tersimpan')->body(implode("\n", $errors))->danger()->persistent()->send());
            }

            return $record;
        });
    }

    /** Teks yang masih null (dulu) diisi dari template; teks yang dikosongkan admin ('' / []) tidak disentuh.
     *  Lalu simpan gambar paket dan dibuka di halaman edit. */
    protected function afterCreate(): void
    {
        VendorText::fill($this->record);
        if ($this->packageUploads || trim($this->packageUrls) !== '') {
            [$added, $errors] = VendorPackages::addFromForm($this->record, $this->packageUploads, $this->packageUrls);
            if ($errors) {
                Notification::make()->title('Sebagian gambar paket tidak tersimpan')
                    ->body(implode("\n", $errors))->danger()->persistent()->send();
            }
            $this->packageUploads = [];
            $this->packageUrls = '';
        }
    }

    protected function getRedirectUrl(): string
    {
        return VendorResource::getUrl('edit', ['record' => $this->record]);
    }
}
