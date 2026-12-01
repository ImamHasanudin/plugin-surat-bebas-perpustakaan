<?php
/**
 * Plugin Name: Bebas Pustaka
 * Plugin URI: -
 * Description: Cetak Surat Keterangan Bebas Pustaka untuk anggota yang tidak memiliki pinjaman aktif maupun tunggakan denda. Menu berada di modul Sirkulasi.
 * Version: 1.1.0
 * Author: Pustakawan
 * Author URI: -
 */

use SLiMS\Plugins;

// daftarkan menu di modul Sirkulasi (tampil pada grup "PLUGINS" di sidebar)
Plugins::getInstance()->registerMenu('circulation', 'Bebas Pustaka', __DIR__ . '/index.php');
