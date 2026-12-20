<?php

namespace App\Support;

use RuntimeException;

/**
 * Video ditolak karena isinya (bukan galat sistem): tidak ada video yang bisa dibaca, durasi
 * melebihi batas, format tidak didukung, dsb. Pesannya pesan Indonesia yang aman ditampilkan
 * ke admin (kolom vendor_videos.error).
 *
 * Job ProcessVendorVideo membuat baris 'failed' + menghapus objek tanpa mengulang job.
 */
final class VideoProcessingException extends RuntimeException
{
}
