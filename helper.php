<?php
/**
 * Fungsi bantu plugin Bebas Pustaka
 */
defined('INDEX_AUTH') OR die('Direct access not allowed!');

const BP_SETTING_NAME = 'bebas_pustaka_config';
const BP_SESSION_KEY  = 'bebas_pustaka_queue';

if (!function_exists('bp_e')) {

function bp_e($str)
{
    return htmlspecialchars((string)$str, ENT_QUOTES, 'UTF-8');
}

function bp_default_settings()
{
    global $sysconf;
    return [
        'instansi'        => 'NAMA INSTANSI / UNIVERSITAS',
        'perpustakaan'    => !empty($sysconf['library_name']) ? strtoupper($sysconf['library_name']) : 'UPT PERPUSTAKAAN',
        'alamat'          => 'Alamat lengkap perpustakaan',
        'kontak'          => 'Telp. (000) 000000 | Email: perpustakaan@domain.ac.id',
        'logo'            => '',
        'kop_gambar'      => '',   // gambar header/kop surat penuh (menggantikan kop teks)
        'ttd'             => '',   // gambar tanda tangan
        'ttd_tinggi'      => 80,   // tinggi tanda tangan (px)
        'judul'           => 'SURAT KETERANGAN BEBAS PUSTAKA',
        'format_nomor'    => '{nomor}/BP/PERPUS/{bulan_romawi}/{tahun}',
        'nomor_terakhir'  => 0,
        'reset_tahunan'   => 1,
        'tahun_nomor'     => date('Y'),
        'pembuka'         => 'Yang bertanda tangan di bawah ini, Kepala {perpustakaan}, dengan ini menerangkan bahwa:',
        'penutup'         => "Adalah benar anggota perpustakaan yang telah menyelesaikan seluruh kewajiban administrasi perpustakaan, yaitu tidak memiliki pinjaman koleksi maupun tunggakan denda.\nDemikian surat keterangan ini dibuat untuk dipergunakan sebagaimana mestinya.",
        'label_institusi' => 'Program Studi / Institusi',
        'kota'            => 'Nama Kota',
        'jabatan'         => 'Kepala Perpustakaan',
        'penandatangan'   => 'Nama Kepala Perpustakaan',
        'label_nip'       => 'NIP.',
        'nip'             => '',
        'cek_pinjaman'    => 1,
        'cek_denda'       => 1,
        'max_print'       => 50,
    ];
}

function bp_get_settings($dbs)
{
    $settings = bp_default_settings();
    $q = $dbs->query("SELECT setting_value FROM setting WHERE setting_name='" . BP_SETTING_NAME . "' LIMIT 1");
    if ($q && $q->num_rows > 0) {
        $d = $q->fetch_row();
        $saved = @unserialize($d[0]);
        if (is_array($saved)) {
            $settings = array_merge($settings, $saved);
        }
    }
    return $settings;
}

function bp_save_settings($dbs, array $settings)
{
    $val = $dbs->escape_string(serialize($settings));
    $q = $dbs->query("SELECT setting_id FROM setting WHERE setting_name='" . BP_SETTING_NAME . "' LIMIT 1");
    if ($q && $q->num_rows > 0) {
        return $dbs->query("UPDATE setting SET setting_value='$val' WHERE setting_name='" . BP_SETTING_NAME . "'");
    }
    return $dbs->query("INSERT INTO setting (setting_name, setting_value) VALUES ('" . BP_SETTING_NAME . "', '$val')");
}

/** Tabel riwayat surat yang sudah diterbitkan */
function bp_install_table($dbs)
{
    $dbs->query("CREATE TABLE IF NOT EXISTS `bebas_pustaka_log` (
        `id` INT(11) NOT NULL AUTO_INCREMENT,
        `nomor_surat` VARCHAR(100) NOT NULL,
        `member_id` VARCHAR(20) NOT NULL,
        `member_name` VARCHAR(100) NOT NULL,
        `tanggal` DATE NOT NULL,
        `uid` INT(11) DEFAULT NULL,
        `petugas` VARCHAR(100) DEFAULT NULL,
        `created_at` DATETIME NOT NULL,
        PRIMARY KEY (`id`),
        KEY `member_id` (`member_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

/** Cek kewajiban anggota: jumlah pinjaman aktif & sisa denda */
function bp_member_obligation($dbs, $member_id)
{
    $mid = $dbs->escape_string($member_id);
    $loan = 0;
    $fines = 0;
    $q = $dbs->query("SELECT COUNT(*) FROM loan WHERE member_id='$mid' AND is_lent=1 AND is_return=0");
    if ($q) { $loan = (int)$q->fetch_row()[0]; }
    $q = $dbs->query("SELECT COALESCE(SUM(debet),0) - COALESCE(SUM(credit),0) FROM fines WHERE member_id='$mid'");
    if ($q) { $fines = (float)$q->fetch_row()[0]; }
    return ['loan' => $loan, 'fines' => $fines];
}

/** Callback datagrid kolom status */
function bp_status_callback($obj_db, $array_data)
{
    $o = bp_member_obligation($obj_db, $array_data[0]);
    $html = [];
    if ($o['loan'] > 0) {
        $html[] = '<span class="badge badge-warning">Masih meminjam ' . $o['loan'] . ' eksemplar</span>';
    }
    if ($o['fines'] > 0) {
        $html[] = '<span class="badge badge-danger">Denda Rp ' . number_format($o['fines'], 0, ',', '.') . '</span>';
    }
    if (!$html) {
        return '<span class="badge badge-success">Bebas</span>';
    }
    return implode(' ', $html);
}

function bp_romawi($n)
{
    $r = ['', 'I', 'II', 'III', 'IV', 'V', 'VI', 'VII', 'VIII', 'IX', 'X', 'XI', 'XII'];
    return $r[(int)$n] ?? '';
}

function bp_tanggal_indo($timestamp = null)
{
    $timestamp = $timestamp ?: time();
    $bulan = ['', 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli',
              'Agustus', 'September', 'Oktober', 'November', 'Desember'];
    return date('j', $timestamp) . ' ' . $bulan[(int)date('n', $timestamp)] . ' ' . date('Y', $timestamp);
}

function bp_nomor_surat($format, $nomor)
{
    return strtr($format, [
        '{nomor}'        => str_pad((string)$nomor, 3, '0', STR_PAD_LEFT),
        '{bulan}'        => date('m'),
        '{bulan_romawi}' => bp_romawi(date('n')),
        '{tahun}'        => date('Y'),
    ]);
}

/** Ganti placeholder pada teks pembuka/penutup (hasil sudah di-escape) */
function bp_fill_text($text, array $member, array $s)
{
    $out = strtr($text, [
        '{nama}'         => $member['member_name'] ?? '',
        '{id}'           => $member['member_id'] ?? '',
        '{tipe}'         => $member['member_type_name'] ?? '',
        '{institusi}'    => $member['inst_name'] ?? '',
        '{perpustakaan}' => $s['perpustakaan'],
        '{instansi}'     => $s['instansi'],
    ]);
    return nl2br(bp_e($out));
}

/** Folder & URL penyimpanan file plugin (logo dan hasil cetak) */
function bp_upload_dir()
{
    $base = defined('UPLOAD') ? UPLOAD : SB . 'files' . DIRECTORY_SEPARATOR;
    return rtrim($base, '/\\') . DIRECTORY_SEPARATOR . 'bebas_pustaka' . DIRECTORY_SEPARATOR;
}

function bp_upload_url()
{
    $fls = defined('FLS') ? FLS : 'files';
    return SWB . $fls . '/bebas_pustaka/';
}

function bp_notify($msg, $type = 'success')
{
    if (class_exists('utility') && method_exists('utility', 'jsToastr')) {
        utility::jsToastr('Bebas Pustaka', $msg, $type);
    } else {
        echo '<script>alert(' . json_encode($msg) . ');</script>';
    }
}

/** Bangun HTML surat untuk seluruh anggota dalam antrian */
function bp_render_letters(array $members, array $s, array $numbers)
{
    $img = function ($key) use ($s) {
        return (!empty($s[$key]) && is_file(bp_upload_dir() . $s[$key])) ? bp_upload_url() . $s[$key] : '';
    };
    $logo = $img('logo') ? '<img class="logo" src="' . bp_e($img('logo')) . '" alt="logo">' : '';
    $kop_url = $img('kop_gambar');
    $ttd_url = $img('ttd');
    $ttd_h = max(30, min(200, (int)($s['ttd_tinggi'] ?? 80)));
    $tanggal = bp_tanggal_indo();

    ob_start(); ?>
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="utf-8">
<title><?php echo bp_e($s['judul']); ?></title>
<style>
  @page { size: A4; margin: 2cm 2.5cm; }
  * { box-sizing: border-box; }
  body { font-family: "Times New Roman", Times, serif; font-size: 12pt; color: #000; margin: 0; background: #eee; }
  .toolbar { position: sticky; top: 0; background: #1f4e9c; padding: 10px; text-align: center; z-index: 9; }
  .toolbar button { font-size: 14px; padding: 8px 18px; cursor: pointer; border: 0; border-radius: 4px; background: #fff; color: #1f4e9c; font-weight: bold; }
  .page { width: 21cm; min-height: 29.7cm; padding: 2cm 2.5cm; margin: 20px auto; background: #fff; box-shadow: 0 0 6px rgba(0,0,0,.25); }
  .kop { display: flex; align-items: center; border-bottom: 3px double #000; padding-bottom: 10px; }
  .kop .logo { width: 85px; height: 85px; object-fit: contain; margin-right: 15px; }
  .kop .teks { flex: 1; text-align: center; line-height: 1.25; }
  .kop .instansi { font-size: 14pt; font-weight: bold; }
  .kop .perpus { font-size: 16pt; font-weight: bold; }
  .kop .alamat { font-size: 10pt; }
  .judul { text-align: center; margin: 28px 0 0; }
  .judul h3 { margin: 0; font-size: 13pt; text-decoration: underline; letter-spacing: .5px; }
  .judul .nomor { margin-top: 3px; }
  .isi { margin-top: 28px; text-align: justify; line-height: 1.6; }
  table.data { margin: 14px 0 14px 30px; border-collapse: collapse; }
  table.data td { padding: 2px 6px; vertical-align: top; }
  table.data td.lbl { width: 190px; }
  .ttd { margin-top: 45px; margin-left: 55%; line-height: 1.5; }
  .ttd .nama { margin-top: 70px; font-weight: bold; text-decoration: underline; }
  .ttd .ttd-img { display: block; height: <?php echo $ttd_h; ?>px; margin: 4px 0; }
  .ttd .ttd-img + .nama { margin-top: 0; }
  .kop-img { border-bottom: 3px double #000; padding-bottom: 6px; }
  .kop-img img { display: block; width: 100%; height: auto; }
  @media print {
    body { background: #fff; }
    .toolbar { display: none; }
    .page { margin: 0; box-shadow: none; width: auto; min-height: auto; padding: 0; page-break-after: always; }
    .page:last-child { page-break-after: auto; }
  }
</style>
</head>
<body>
<div class="toolbar"><button onclick="window.print()">&#128424; Cetak Surat (<?php echo count($members); ?>)</button></div>
<?php foreach ($members as $i => $m): ?>
<div class="page">
  <?php if ($kop_url): ?>
  <div class="kop-img"><img src="<?php echo bp_e($kop_url); ?>" alt="kop surat"></div>
  <?php else: ?>
  <div class="kop">
    <?php echo $logo; ?>
    <div class="teks">
      <div class="instansi"><?php echo bp_e($s['instansi']); ?></div>
      <div class="perpus"><?php echo bp_e($s['perpustakaan']); ?></div>
      <div class="alamat"><?php echo bp_e($s['alamat']); ?></div>
      <div class="alamat"><?php echo bp_e($s['kontak']); ?></div>
    </div>
  </div>
  <?php endif; ?>
  <div class="judul">
    <h3><?php echo bp_e($s['judul']); ?></h3>
    <div class="nomor">Nomor: <?php echo bp_e($numbers[$m['member_id']]); ?></div>
  </div>
  <div class="isi">
    <div><?php echo bp_fill_text($s['pembuka'], $m, $s); ?></div>
    <table class="data">
      <tr><td class="lbl">Nama</td><td>:</td><td><strong><?php echo bp_e($m['member_name']); ?></strong></td></tr>
      <tr><td class="lbl">No. Anggota / NIM</td><td>:</td><td><?php echo bp_e($m['member_id']); ?></td></tr>
      <tr><td class="lbl">Jenis Keanggotaan</td><td>:</td><td><?php echo bp_e($m['member_type_name'] ?: '-'); ?></td></tr>
      <tr><td class="lbl"><?php echo bp_e($s['label_institusi']); ?></td><td>:</td><td><?php echo bp_e($m['inst_name'] ?: '-'); ?></td></tr>
    </table>
    <div><?php echo bp_fill_text($s['penutup'], $m, $s); ?></div>
  </div>
  <div class="ttd">
    <?php echo bp_e($s['kota']); ?>, <?php echo $tanggal; ?><br>
    <?php echo bp_e($s['jabatan']); ?>,
    <?php if ($ttd_url): ?><img class="ttd-img" src="<?php echo bp_e($ttd_url); ?>" alt="tanda tangan"><?php endif; ?>
    <div class="nama"><?php echo bp_e($s['penandatangan']); ?></div>
    <?php if (trim($s['nip']) !== ''): ?><div><?php echo bp_e($s['label_nip'] . ' ' . $s['nip']); ?></div><?php endif; ?>
  </div>
</div>
<?php endforeach; ?>
</body>
</html>
<?php
    return ob_get_clean();
}

} // end function_exists
