<?php

namespace App\Support;

use RuntimeException;

/** Permintaan unggahan video ditolak: batas jumlah/ukuran/durasi, format, atau gagal di R2. Pesan siap tampil. */
class VideoLimitException extends RuntimeException {}
