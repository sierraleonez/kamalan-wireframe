<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Isi awal halaman Syarat & ketentuan (card #45): Markdown pemilik di settings `terms_body`,
 * tanggal `terms_updated_at` = tanggal migrasi ini. Hanya diisi kalau `terms_body` masih kosong
 * atau belum ada — isi yang sudah disunting di admin tidak ditimpa. down() sengaja tidak menghapus.
 */
return new class extends Migration
{
    public function up(): void
    {
        $existing = DB::table('settings')->where('key', 'terms_body')->value('value');
        if (filled($existing)) {
            return;
        }

        $now = now();
        $rows = [
            'terms_body' => ['value' => self::MARKDOWN, 'created_at' => $now, 'updated_at' => $now],
            'terms_updated_at' => ['value' => '2026-12-23', 'created_at' => $now, 'updated_at' => $now],
        ];
        foreach ($rows as $key => $row) {
            DB::table('settings')->updateOrInsert(['key' => $key], $row);
        }
    }

    public function down(): void
    {
        // Isi halaman milik admin setelah migrasi; tidak dihapus.
    }

    private const MARKDOWN = <<<'MARKDOWN'
Selamat datang di Kamalan Event Hub.

Syarat & Ketentuan ini mengatur penggunaan website oleh pengguna dan vendor. Dengan mengakses atau menggunakan website kami, Anda dianggap telah membaca, memahami, dan menyetujui ketentuan berikut.

## 1. Ketentuan Umum

Kamalan Event Hub adalah platform yang membantu pengguna menemukan venue dan vendor untuk berbagai kebutuhan acara.

Melalui website ini, pengguna dapat melihat informasi vendor dan menghubungi mereka secara langsung.

Kami bukan pihak yang mengatur transaksi, pemesanan, atau pembayaran antara pengguna dan vendor.

## 2. Ketentuan untuk Pengguna

Dengan menggunakan website kami, pengguna setuju untuk:

- Menggunakan website untuk mencari informasi venue dan vendor sesuai kebutuhan acara.
- Tidak menggunakan website untuk tujuan yang melanggar hukum atau merugikan pihak lain.
- Menghubungi vendor secara langsung untuk menanyakan layanan, harga, ketersediaan, dan detail lainnya.
- Memastikan kembali informasi dan kesepakatan dengan vendor sebelum melakukan pemesanan.

**Pemesanan dan Pembayaran**

Semua proses negosiasi, pemesanan, pembayaran, uang muka, pembatalan, dan pengembalian dana dilakukan langsung antara pengguna dan vendor.

Kami tidak bertanggung jawab atas kesepakatan atau transaksi yang terjadi di luar website kami.

## 3. Ketentuan untuk Vendor

### A. Layanan yang Vendor Dapatkan

Dengan bergabung di Kamalan Event Hub, vendor berkesempatan mendapatkan:

- Profil bisnis yang ditampilkan di website.
- Tempat untuk memperkenalkan dan menampilkan layanan atau produk.
- Eksposur kepada pengguna yang sedang mencari kebutuhan acara.
- Profil yang dapat ditemukan berdasarkan kategori dan jenis layanan.
- Kesempatan menerima pertanyaan dan calon pelanggan dari pengguna website.

Kami menyediakan platform untuk membantu vendor lebih mudah ditemukan. Namun, kami tidak menjamin jumlah pengunjung, pertanyaan, calon pelanggan, atau transaksi yang akan diterima vendor.

### B. Kewajiban Kami kepada Vendor

Kami berkomitmen untuk:

- Menampilkan profil vendor yang telah disetujui berdasarkan informasi yang diberikan.
- Menampilkan informasi vendor dengan jelas dan sesuai data yang diterima.
- Memberikan informasi yang jelas mengenai proses pendaftaran dan penayangan profil.
- Memberitahukan vendor jika terdapat perubahan yang berdampak pada profil atau layanan mereka.
- Menanggapi pertanyaan atau keluhan vendor dalam waktu yang wajar.
- Mengupayakan agar website dapat diakses dengan baik, kecuali saat ada pemeliharaan atau gangguan teknis.

### C. Kewajiban Vendor

Vendor yang bergabung wajib:

- Memberikan informasi bisnis, layanan, harga, dan kontak yang benar.
- Memperbarui informasi jika terdapat perubahan harga, kapasitas, fasilitas, atau paket layanan.
- Menjelaskan biaya tambahan dan hal-hal yang tidak termasuk dalam paket.
- Memastikan memiliki hak untuk menggunakan foto, logo, dan materi yang diberikan kepada kami.
- Menanggapi pertanyaan dari calon pelanggan secara profesional.
- Memberikan layanan sesuai kesepakatan langsung dengan pelanggan.

### D. Hak Vendor

Vendor berhak untuk:

- Mendapatkan penayangan profil sesuai layanan yang disepakati.
- Meminta perubahan atau pembaruan informasi profil.
- Mendapatkan bantuan jika mengalami kendala terkait profil atau penayangan di website.
- Mendapatkan pemberitahuan jika profil akan ditangguhkan atau dihapus, jika memungkinkan.
- Mengajukan pertanyaan, masukan, atau keluhan kepada tim kami.
- Meminta penonaktifan atau penghapusan profil dari website.

### E. Jika Kami Tidak Memenuhi Kewajiban

Jika vendor merasa kami tidak memenuhi kewajiban yang telah disampaikan, vendor berhak untuk:

- Menghubungi tim kami untuk melaporkan masalah.
- Meminta perbaikan informasi atau profil.
- Meminta penjelasan terkait layanan yang tidak terpenuhi.
- Mengajukan keluhan secara resmi.
- Meminta penonaktifan atau penghapusan profil jika masalah tidak dapat diselesaikan.

Kami akan meninjau setiap laporan dan berupaya memberikan tanggapan serta penyelesaian dalam waktu yang wajar.

Jika terdapat layanan berbayar, penyelesaian atau pengembalian dana atas layanan yang tidak diberikan akan mengikuti kesepakatan dan kebijakan yang berlaku.

### F. Penangguhan atau Penghapusan Profil Vendor

Kami berhak menangguhkan atau menghapus profil vendor apabila:

- Informasi yang diberikan terbukti palsu atau menyesatkan.
- Vendor tidak memperbarui informasi penting meskipun telah diminta.
- Vendor melakukan tindakan yang merugikan pengguna atau pihak lain.
- Vendor melanggar Syarat & Ketentuan ini.
- Layanan yang ditawarkan melanggar hukum.

Jika memungkinkan, kami akan menghubungi vendor terlebih dahulu sebelum melakukan penangguhan atau penghapusan profil.

## 4. Peran dan Tanggung Jawab Platform

Kami berusaha menyediakan informasi vendor yang jelas dan akurat. Namun, informasi seperti harga, ketersediaan, fasilitas, dan paket layanan dapat berubah sewaktu-waktu.

Kami tidak bertanggung jawab atas:

- Kualitas layanan atau produk yang diberikan vendor.
- Perbedaan informasi yang disampaikan vendor kepada pengguna.
- Kesepakatan, pemesanan, atau pembayaran antara pengguna dan vendor.
- Pembatalan, keterlambatan, atau masalah yang terjadi dalam transaksi langsung antara pengguna dan vendor.

Pengguna disarankan untuk mengkonfirmasi seluruh informasi dan kesepakatan langsung kepada vendor sebelum melakukan pemesanan.

## 5. Privasi dan Informasi Pengguna

Kami menghargai privasi setiap pengguna dan vendor.

Informasi yang diberikan melalui website akan digunakan untuk keperluan operasional platform, pengelolaan profil vendor, komunikasi, dan peningkatan layanan.

Kami tidak akan menggunakan informasi pribadi di luar tujuan tersebut tanpa dasar atau persetujuan yang sesuai.

## 6. Perubahan Syarat & Ketentuan

Kami dapat memperbarui Syarat & Ketentuan ini sewaktu-waktu untuk menyesuaikan dengan perkembangan layanan dan kebutuhan platform.

Perubahan akan ditampilkan melalui website. Pengguna dan vendor disarankan untuk memeriksa halaman ini secara berkala.

## 7. Hukum yang Berlaku

Syarat & Ketentuan ini mengikuti hukum yang berlaku di Republik Indonesia.

Jika terjadi perselisihan, kami mengutamakan penyelesaian melalui komunikasi dan musyawarah terlebih dahulu.

Terima kasih telah menggunakan Kamalan Event Hub.

MARKDOWN;
};
