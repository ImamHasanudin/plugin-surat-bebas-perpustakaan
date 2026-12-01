<?php
/**
 * Plugin Name: Bebas Perpustakaan
 * Plugin URI: https://github.com/ImamHasanudin/plugin-surat-bebas-perpustakaan.git
 * Description: Cetak Surat Keterangan Bebas Pustaka untuk anggota yang tidak memiliki pinjaman aktif maupun tunggakan denda. Menu berada di modul Sirkulasi.
 * Version: 1.1.0
 * Author: Imam Hasanudin
 * Author URI: https://github.com/ImamHasanudin/
 */

use SLiMS\Plugins;

// daftarkan menu di modul Sirkulasi (tampil pada grup "PLUGINS" di sidebar)
Plugins::getInstance()->registerMenu('circulation', 'Bebas Pustaka', __DIR__ . '/index.php');
