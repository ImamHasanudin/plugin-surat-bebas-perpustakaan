<?php
/**
 * Plugin Bebas Pustaka untuk SLiMS 9 (Bulian)
 * Halaman utama: daftar anggota, antrian cetak, pengaturan, riwayat.
 */

// key to authenticate
defined('INDEX_AUTH') OR die('Direct access not allowed!');

// IP based access limitation
require_once LIB . 'ip_based_access.inc.php';
do_checkIP('smc');
do_checkIP('smc-circulation');

// start the session
require_once SB . 'admin/default/session.inc.php';
require_once SB . 'admin/default/session_check.inc.php';

// dependency
require_once SIMBIO . 'simbio_GUI/table/simbio_table.inc.php';
require_once SIMBIO . 'simbio_GUI/paging/simbio_paging.inc.php';
require_once SIMBIO . 'simbio_DB/datagrid/simbio_dbgrid.inc.php';
require_once __DIR__ . '/helper.php';

// privileges checking
$can_read  = utility::havePrivilege('circulation', 'r');
$can_write = utility::havePrivilege('circulation', 'w');
if (!$can_read) {
    die('<div class="errorBox">' . __('You are not authorized to view this section') . '</div>');
}

bp_install_table($dbs);

// URL dasar plugin (plugin_container.php?mod=...&id=...)
$php_self = $_SERVER['PHP_SELF'] . '?' . http_build_query([
    'mod' => $_GET['mod'] ?? 'circulation',
    'id'  => $_GET['id'] ?? '',
]);

$bp = bp_get_settings($dbs);
$max_print = max(1, (int)$bp['max_print']);
if (!isset($_SESSION[BP_SESSION_KEY]) || !is_array($_SESSION[BP_SESSION_KEY])) {
    $_SESSION[BP_SESSION_KEY] = [];
}
$action  = $_GET['action'] ?? '';
$section = $_GET['section'] ?? '';

/* ==================================================================
 * AKSI: kosongkan antrian
 * ================================================================== */
if ($action === 'clear') {
    $_SESSION[BP_SESSION_KEY] = [];
    echo '<script>parent.$("#bpQueueCount").html("0");</script>';
    bp_notify('Antrian cetak telah dikosongkan', 'info');
    exit();
}

/* ==================================================================
 * AKSI: tambahkan ke antrian (dari checkbox datagrid)
 * ================================================================== */
if (isset($_POST['itemID']) && !empty($_POST['itemID']) && isset($_POST['itemAction'])) {
    $ids = is_array($_POST['itemID']) ? $_POST['itemID'] : [$_POST['itemID']];
    $added = 0;
    $rejected = [];
    $limit_reach = false;

    foreach ($ids as $member_id) {
        $member_id = trim((string)$member_id);
        if ($member_id === '' || isset($_SESSION[BP_SESSION_KEY][$member_id])) continue;
        if (count($_SESSION[BP_SESSION_KEY]) >= $max_print) { $limit_reach = true; break; }

        $mid = $dbs->escape_string($member_id);
        $q = $dbs->query("SELECT member_name FROM member WHERE member_id='$mid' LIMIT 1");
        if (!$q || $q->num_rows < 1) continue;
        $name = $q->fetch_row()[0];

        // validasi kewajiban anggota
        $o = bp_member_obligation($dbs, $member_id);
        $alasan = [];
        if (!empty($bp['cek_pinjaman']) && $o['loan'] > 0) $alasan[] = $o['loan'] . ' pinjaman aktif';
        if (!empty($bp['cek_denda']) && $o['fines'] > 0)   $alasan[] = 'denda Rp ' . number_format($o['fines'], 0, ',', '.');
        if ($alasan) {
            $rejected[] = $name . ' (' . implode(', ', $alasan) . ')';
            continue;
        }

        $_SESSION[BP_SESSION_KEY][$member_id] = $member_id;
        $added++;
    }

    echo '<script>parent.$("#bpQueueCount").html("' . count($_SESSION[BP_SESSION_KEY]) . '");</script>';
    if ($added > 0) {
        bp_notify($added . ' anggota ditambahkan ke antrian cetak', 'success');
    }
    if ($rejected) {
        bp_notify('Tidak dapat ditambahkan karena belum bebas pustaka: ' . implode('; ', $rejected), 'error');
    }
    if ($limit_reach) {
        bp_notify('Antrian sudah mencapai batas maksimum ' . $max_print . ' anggota', 'warning');
    }
    if ($added === 0 && !$rejected && !$limit_reach) {
        bp_notify('Anggota yang dipilih sudah ada di antrian', 'info');
    }
    exit();
}

/* ==================================================================
 * AKSI: cetak surat
 * ================================================================== */
if ($action === 'print') {
    if (!$can_write) {
        bp_notify('Anda tidak memiliki hak akses untuk mencetak surat', 'error');
        exit();
    }
    if (empty($_SESSION[BP_SESSION_KEY])) {
        bp_notify('Antrian cetak masih kosong. Pilih anggota lalu klik "Tambahkan Dalam Antrian".', 'warning');
        exit();
    }

    $in = implode(',', array_map(function ($id) use ($dbs) {
        return "'" . $dbs->escape_string($id) . "'";
    }, array_keys($_SESSION[BP_SESSION_KEY])));

    $q = $dbs->query("SELECT m.member_id, m.member_name, m.inst_name, m.member_address, mt.member_type_name
        FROM member AS m LEFT JOIN mst_member_type AS mt ON m.member_type_id = mt.member_type_id
        WHERE m.member_id IN ($in) ORDER BY m.member_name");

    $members = [];
    while ($q && ($row = $q->fetch_assoc())) {
        // cek ulang, siapa tahu ada transaksi baru sejak masuk antrian
        $o = bp_member_obligation($dbs, $row['member_id']);
        if ((!empty($bp['cek_pinjaman']) && $o['loan'] > 0) || (!empty($bp['cek_denda']) && $o['fines'] > 0)) continue;
        $members[] = $row;
    }
    if (!$members) {
        bp_notify('Tidak ada anggota yang memenuhi syarat bebas pustaka di antrian', 'warning');
        exit();
    }

    // penomoran surat
    if (!empty($bp['reset_tahunan']) && (string)$bp['tahun_nomor'] !== date('Y')) {
        $bp['nomor_terakhir'] = 0;
        $bp['tahun_nomor'] = date('Y');
    }
    $numbers = [];
    $uid = (int)($_SESSION['uid'] ?? 0);
    $petugas = $dbs->escape_string($_SESSION['realname'] ?? ($_SESSION['uname'] ?? ''));
    foreach ($members as $m) {
        $bp['nomor_terakhir'] = (int)$bp['nomor_terakhir'] + 1;
        $no = bp_nomor_surat($bp['format_nomor'], $bp['nomor_terakhir']);
        $numbers[$m['member_id']] = $no;
        $dbs->query(sprintf(
            "INSERT INTO bebas_pustaka_log (nomor_surat, member_id, member_name, tanggal, uid, petugas, created_at)
             VALUES ('%s', '%s', '%s', CURDATE(), %d, '%s', NOW())",
            $dbs->escape_string($no), $dbs->escape_string($m['member_id']),
            $dbs->escape_string($m['member_name']), $uid, $petugas
        ));
    }
    bp_save_settings($dbs, $bp);

    // tulis file hasil cetak
    $dir = bp_upload_dir();
    if (!is_dir($dir)) @mkdir($dir, 0755, true);
    $file = 'surat_bebas_pustaka_' . substr(sha1(($_SESSION['uname'] ?? 'x') . session_id()), 0, 16) . '.html';
    $ok = @file_put_contents($dir . $file, bp_render_letters($members, $bp, $numbers));
    if (!$ok) {
        bp_notify('Gagal menulis file ke ' . $dir . '. Pastikan folder files/ dapat ditulis (writable).', 'error');
        exit();
    }

    if (method_exists('utility', 'writeLogs')) {
        @utility::writeLogs($dbs, 'staff', $uid, 'circulation',
            ($_SESSION['realname'] ?? '') . ' mencetak ' . count($members) . ' surat bebas pustaka');
    }

    $_SESSION[BP_SESSION_KEY] = [];
    $url = bp_upload_url() . $file . '?t=' . time();
    echo '<script>
        parent.$("#bpQueueCount").html("0");
        var w = top;
        if (w.$ && w.$.colorbox) {
            w.$.colorbox({href: ' . json_encode($url) . ', iframe: true, width: "90%", height: "90%", title: "Surat Bebas Pustaka"});
        } else {
            w.open(' . json_encode($url) . ', "_blank");
        }
    </script>';
    bp_notify(count($members) . ' surat bebas pustaka siap dicetak', 'success');
    exit();
}

/* ==================================================================
 * AKSI: simpan pengaturan
 * ================================================================== */
if (isset($_POST['bpSaveSettings'])) {
    if (!$can_write) {
        bp_notify('Anda tidak memiliki hak akses untuk mengubah pengaturan', 'error');
        exit();
    }
    $text_fields = ['instansi', 'perpustakaan', 'alamat', 'kontak', 'judul', 'format_nomor', 'pembuka',
                    'penutup', 'label_institusi', 'kota', 'jabatan', 'penandatangan', 'label_nip', 'nip'];
    foreach ($text_fields as $f) {
        if (isset($_POST[$f])) $bp[$f] = trim((string)$_POST[$f]);
    }
    if (strpos($bp['format_nomor'], '{nomor}') === false) {
        bp_notify('Format nomor surat wajib memuat {nomor}', 'error');
        exit();
    }
    $bp['nomor_terakhir'] = max(0, (int)($_POST['nomor_terakhir'] ?? 0));
    $bp['max_print']      = min(200, max(1, (int)($_POST['max_print'] ?? 50)));
    $bp['reset_tahunan']  = isset($_POST['reset_tahunan']) ? 1 : 0;
    $bp['cek_pinjaman']   = isset($_POST['cek_pinjaman']) ? 1 : 0;
    $bp['cek_denda']      = isset($_POST['cek_denda']) ? 1 : 0;

    $bp['ttd_tinggi']     = min(200, max(30, (int)($_POST['ttd_tinggi'] ?? 80)));

    // upload / hapus gambar: logo, kop surat, tanda tangan (maks. 500 KB)
    $uploads = ['logo' => 'Logo', 'kop_gambar' => 'Header/kop surat', 'ttd' => 'Tanda tangan'];
    $dir = bp_upload_dir();
    foreach ($uploads as $key => $label) {
        if (isset($_POST['hapus_' . $key]) && !empty($bp[$key])) {
            @unlink($dir . $bp[$key]);
            $bp[$key] = '';
        }
        if (empty($_FILES[$key]['name'])) continue;
        if ($_FILES[$key]['error'] !== UPLOAD_ERR_OK) {
            bp_notify($label . ' gagal diunggah (kode error ' . (int)$_FILES[$key]['error'] . ')', 'error');
            exit();
        }
        $ext = strtolower(pathinfo($_FILES[$key]['name'], PATHINFO_EXTENSION));
        if (!in_array($ext, ['png', 'jpg', 'jpeg', 'gif', 'webp']) || !@getimagesize($_FILES[$key]['tmp_name'])) {
            bp_notify($label . ' harus berupa gambar PNG/JPG/GIF/WEBP', 'error');
            exit();
        }
        if ($_FILES[$key]['size'] > 500 * 1024) {
            bp_notify('Ukuran ' . strtolower($label) . ' maksimal 500 KB', 'error');
            exit();
        }
        if (!is_dir($dir)) @mkdir($dir, 0755, true);
        $name = $key . '_' . time() . '.' . $ext;
        if (!@move_uploaded_file($_FILES[$key]['tmp_name'], $dir . $name)) {
            bp_notify('Gagal menyimpan ' . strtolower($label) . '. Pastikan folder files/ dapat ditulis.', 'error');
            exit();
        }
        if (!empty($bp[$key])) @unlink($dir . $bp[$key]);
        $bp[$key] = $name;
    }

    if (bp_save_settings($dbs, $bp)) {
        bp_notify('Pengaturan Bebas Pustaka berhasil disimpan', 'success');
        echo '<script>parent.$("#mainContent").simbioAJAX(' . json_encode($php_self . '&section=settings') . ');</script>';
    } else {
        bp_notify('Gagal menyimpan pengaturan: ' . $dbs->error, 'error');
    }
    exit();
}

/* ==================================================================
 * TAMPILAN: header & tombol
 * ================================================================== */
?>
<div class="menuBox">
  <div class="menuBoxInner printIcon">
    <div class="per_title">
      <h2>Bebas Pustaka</h2>
    </div>
    <div class="sub_section">
      <div class="btn-group">
        <a href="<?php echo bp_e($php_self); ?>" class="btn btn-default">Daftar Anggota</a>
        <a target="blindSubmit" href="<?php echo bp_e($php_self . '&action=clear'); ?>" class="btn btn-danger notAJAX">Batalkan Antrian Cetak</a>
        <a target="blindSubmit" href="<?php echo bp_e($php_self . '&action=print'); ?>" class="btn btn-primary notAJAX">Cetak Surat Bebas Pustaka</a>
        <a href="<?php echo bp_e($php_self . '&section=settings'); ?>" class="btn btn-default">Ubah Pengaturan Bebas Pustaka</a>
        <a href="<?php echo bp_e($php_self . '&section=history'); ?>" class="btn btn-default">Riwayat Surat</a>
      </div>
      <?php if ($section === ''): ?>
      <form name="search" action="<?php echo bp_e($_SERVER['PHP_SELF']); ?>" id="search" method="get" class="form-inline mt-2">
        <input type="hidden" name="mod" value="<?php echo bp_e($_GET['mod'] ?? 'circulation'); ?>">
        <input type="hidden" name="id" value="<?php echo bp_e($_GET['id'] ?? ''); ?>">
        Cari&nbsp;
        <input type="text" name="keywords" class="form-control col-md-3" placeholder="ID / nama anggota / institusi" value="<?php echo bp_e($_GET['keywords'] ?? ''); ?>">
        <input type="submit" id="doSearch" value="Cari" class="s-btn btn btn-default">
      </form>
      <?php endif; ?>
    </div>
    <div class="infoBox">
      Maksimum <span style="color:#f00"><?php echo $max_print; ?></span> cantuman bisa dicetak pada saat bersamaan.
      Saat ini terdapat <span id="bpQueueCount" style="color:#f00"><?php echo count($_SESSION[BP_SESSION_KEY]); ?></span>
      dalam antrian menunggu untuk dicetak.
      <?php if (!empty($bp['cek_pinjaman']) || !empty($bp['cek_denda'])): ?>
        <br><small>Hanya anggota tanpa
        <?php echo implode(' dan ', array_filter([!empty($bp['cek_pinjaman']) ? 'pinjaman aktif' : '', !empty($bp['cek_denda']) ? 'tunggakan denda' : ''])); ?>
        yang dapat dimasukkan ke antrian.</small>
      <?php endif; ?>
    </div>
  </div>
</div>
<?php

/* ==================================================================
 * TAMPILAN: pengaturan
 * ================================================================== */
if ($section === 'settings') {
    if (!$can_write) {
        echo '<div class="errorBox">Anda tidak memiliki hak akses untuk mengubah pengaturan.</div>';
        return;
    }
    $chk = function ($k) use ($bp) { return !empty($bp[$k]) ? 'checked' : ''; };
    $contoh = bp_nomor_surat($bp['format_nomor'], (int)$bp['nomor_terakhir'] + 1);
    ?>
<form method="post" action="<?php echo bp_e($php_self); ?>" target="blindSubmit" enctype="multipart/form-data" class="notAJAX p-3">
  <input type="hidden" name="bpSaveSettings" value="1">

  <h5 class="mt-2">Kop Surat</h5>
  <div class="form-group row"><label class="col-md-3 col-form-label">Header / Kop Surat (gambar)</label>
    <div class="col-md-8">
      <?php if ($bp['kop_gambar']): ?>
        <img src="<?php echo bp_e(bp_upload_url() . $bp['kop_gambar']); ?>" style="max-width:100%;max-height:140px" class="mb-2 d-block border">
        <label><input type="checkbox" name="hapus_kop_gambar" value="1"> Hapus gambar kop</label><br>
      <?php endif; ?>
      <input type="file" name="kop_gambar" accept="image/*" class="form-control-file">
      <small class="text-muted d-block">Maksimum 500 KB. Bila diisi, gambar ini dipakai sebagai kop surat
        (menggantikan logo &amp; teks kop di bawah). Disarankan gambar lebar, mis. 2000&times;300 px.</small>
    </div></div>
  <p class="text-muted small mb-2">Kop teks di bawah hanya dipakai bila gambar kop tidak diunggah.</p>
  <div class="form-group row"><label class="col-md-3 col-form-label">Nama Instansi</label>
    <div class="col-md-8"><input type="text" class="form-control" name="instansi" value="<?php echo bp_e($bp['instansi']); ?>"></div></div>
  <div class="form-group row"><label class="col-md-3 col-form-label">Nama Perpustakaan</label>
    <div class="col-md-8"><input type="text" class="form-control" name="perpustakaan" value="<?php echo bp_e($bp['perpustakaan']); ?>"></div></div>
  <div class="form-group row"><label class="col-md-3 col-form-label">Alamat</label>
    <div class="col-md-8"><input type="text" class="form-control" name="alamat" value="<?php echo bp_e($bp['alamat']); ?>"></div></div>
  <div class="form-group row"><label class="col-md-3 col-form-label">Kontak (telp/email/web)</label>
    <div class="col-md-8"><input type="text" class="form-control" name="kontak" value="<?php echo bp_e($bp['kontak']); ?>"></div></div>
  <div class="form-group row"><label class="col-md-3 col-form-label">Logo</label>
    <div class="col-md-8">
      <?php if ($bp['logo']): ?>
        <img src="<?php echo bp_e(bp_upload_url() . $bp['logo']); ?>" style="height:70px" class="mb-2 d-block">
        <label><input type="checkbox" name="hapus_logo" value="1"> Hapus logo</label><br>
      <?php endif; ?>
      <input type="file" name="logo" accept="image/*" class="form-control-file">
      <small class="text-muted">PNG/JPG/GIF/WEBP, maksimum 500 KB</small>
    </div></div>

  <h5 class="mt-4">Isi Surat</h5>
  <div class="form-group row"><label class="col-md-3 col-form-label">Judul Surat</label>
    <div class="col-md-8"><input type="text" class="form-control" name="judul" value="<?php echo bp_e($bp['judul']); ?>"></div></div>
  <div class="form-group row"><label class="col-md-3 col-form-label">Format Nomor Surat</label>
    <div class="col-md-8"><input type="text" class="form-control" name="format_nomor" value="<?php echo bp_e($bp['format_nomor']); ?>">
      <small class="text-muted">Kode: {nomor} {bulan} {bulan_romawi} {tahun} &mdash; contoh nomor berikutnya: <b><?php echo bp_e($contoh); ?></b></small></div></div>
  <div class="form-group row"><label class="col-md-3 col-form-label">Nomor Terakhir</label>
    <div class="col-md-3"><input type="number" min="0" class="form-control" name="nomor_terakhir" value="<?php echo (int)$bp['nomor_terakhir']; ?>"></div>
    <div class="col-md-5 pt-2"><label><input type="checkbox" name="reset_tahunan" value="1" <?php echo $chk('reset_tahunan'); ?>> Reset nomor setiap awal tahun</label></div></div>
  <div class="form-group row"><label class="col-md-3 col-form-label">Kalimat Pembuka</label>
    <div class="col-md-8"><textarea class="form-control" rows="3" name="pembuka"><?php echo bp_e($bp['pembuka']); ?></textarea></div></div>
  <div class="form-group row"><label class="col-md-3 col-form-label">Label Institusi</label>
    <div class="col-md-8"><input type="text" class="form-control" name="label_institusi" value="<?php echo bp_e($bp['label_institusi']); ?>">
      <small class="text-muted">Diambil dari kolom "Institusi" pada data anggota.</small></div></div>
  <div class="form-group row"><label class="col-md-3 col-form-label">Kalimat Penutup</label>
    <div class="col-md-8"><textarea class="form-control" rows="4" name="penutup"><?php echo bp_e($bp['penutup']); ?></textarea>
      <small class="text-muted">Kode yang bisa dipakai: {nama} {id} {tipe} {institusi} {perpustakaan} {instansi}</small></div></div>

  <h5 class="mt-4">Penandatangan</h5>
  <div class="form-group row"><label class="col-md-3 col-form-label">Kota</label>
    <div class="col-md-8"><input type="text" class="form-control" name="kota" value="<?php echo bp_e($bp['kota']); ?>"></div></div>
  <div class="form-group row"><label class="col-md-3 col-form-label">Jabatan</label>
    <div class="col-md-8"><input type="text" class="form-control" name="jabatan" value="<?php echo bp_e($bp['jabatan']); ?>"></div></div>
  <div class="form-group row"><label class="col-md-3 col-form-label">Nama Penandatangan</label>
    <div class="col-md-8"><input type="text" class="form-control" name="penandatangan" value="<?php echo bp_e($bp['penandatangan']); ?>"></div></div>
  <div class="form-group row"><label class="col-md-3 col-form-label">NIP / NIK</label>
    <div class="col-md-2"><input type="text" class="form-control" name="label_nip" value="<?php echo bp_e($bp['label_nip']); ?>"></div>
    <div class="col-md-6"><input type="text" class="form-control" name="nip" value="<?php echo bp_e($bp['nip']); ?>" placeholder="Kosongkan bila tidak perlu"></div></div>
  <div class="form-group row"><label class="col-md-3 col-form-label">Tanda Tangan (gambar)</label>
    <div class="col-md-8">
      <?php if ($bp['ttd']): ?>
        <img src="<?php echo bp_e(bp_upload_url() . $bp['ttd']); ?>" style="max-height:120px" class="mb-2 d-block border">
        <label><input type="checkbox" name="hapus_ttd" value="1"> Hapus tanda tangan</label><br>
      <?php endif; ?>
      <input type="file" name="ttd" accept="image/*" class="form-control-file">
      <small class="text-muted d-block">Maksimum 500 KB. Gunakan PNG berlatar transparan agar rapi.
        Bila kosong, tersedia ruang kosong untuk tanda tangan basah.</small>
    </div></div>
  <div class="form-group row"><label class="col-md-3 col-form-label">Tinggi Tanda Tangan</label>
    <div class="col-md-2"><input type="number" min="30" max="200" class="form-control" name="ttd_tinggi" value="<?php echo (int)$bp['ttd_tinggi']; ?>"></div>
    <div class="col-md-3 pt-2 text-muted">piksel</div></div>

  <h5 class="mt-4">Validasi &amp; Antrian</h5>
  <div class="form-group row"><label class="col-md-3 col-form-label">Syarat Bebas Pustaka</label>
    <div class="col-md-8 pt-2">
      <label class="d-block"><input type="checkbox" name="cek_pinjaman" value="1" <?php echo $chk('cek_pinjaman'); ?>> Tidak memiliki pinjaman aktif</label>
      <label class="d-block"><input type="checkbox" name="cek_denda" value="1" <?php echo $chk('cek_denda'); ?>> Tidak memiliki tunggakan denda</label>
    </div></div>
  <div class="form-group row"><label class="col-md-3 col-form-label">Maksimum Antrian</label>
    <div class="col-md-2"><input type="number" min="1" max="200" class="form-control" name="max_print" value="<?php echo (int)$bp['max_print']; ?>"></div></div>

  <div class="form-group row"><div class="col-md-8 offset-md-3">
    <button type="submit" class="btn btn-success">Simpan Pengaturan</button>
  </div></div>
</form>
    <?php
    return;
}

/* ==================================================================
 * TAMPILAN: riwayat surat
 * ================================================================== */
if ($section === 'history') {
    $datagrid = new simbio_datagrid();
    $datagrid->setSQLColumn(
        'id',
        "nomor_surat AS 'Nomor Surat'",
        "member_id AS 'ID Anggota'",
        "member_name AS 'Nama Anggota'",
        "tanggal AS 'Tanggal'",
        "petugas AS 'Petugas'"
    );
    $datagrid->setSQLorder('id DESC');
    if (!empty($_GET['keywords'])) {
        $kw = $dbs->escape_string(trim($_GET['keywords']));
        $datagrid->setSQLCriteria("member_id LIKE '%$kw%' OR member_name LIKE '%$kw%' OR nomor_surat LIKE '%$kw%'");
    }
    $datagrid->table_attr = 'id="dataList" class="s-table table"';
    $datagrid->table_header_attr = 'class="dataListHeader" style="font-weight: bold;"';
    $datagrid->edit_property = false;
    $datagrid->chbox_property = false;
    echo '<div class="p-2"><h5>Riwayat Surat Bebas Pustaka</h5></div>';
    echo $datagrid->createDataGrid($dbs, 'bebas_pustaka_log', 20, false);
    return;
}

/* ==================================================================
 * TAMPILAN: daftar anggota (default)
 * ================================================================== */
$datagrid = new simbio_datagrid();
$table_spec = 'member AS m LEFT JOIN mst_member_type AS mt ON m.member_type_id = mt.member_type_id';
$datagrid->setSQLColumn(
    'm.member_id',
    "m.member_id AS 'ID Anggota'",
    "m.member_name AS 'Nama Anggota'",
    "mt.member_type_name AS 'Tipe Keanggotaan'",
    "m.inst_name AS 'Institusi'",
    "m.member_id AS 'Status'"
);
$datagrid->modifyColumnContent(5, 'callback:bp_status_callback');
$datagrid->setSQLorder('m.member_name ASC');

if (!empty($_GET['keywords'])) {
    $words = preg_split('/\s+/', trim($_GET['keywords']));
    $crit = [];
    foreach ($words as $w) {
        $w = $dbs->escape_string($w);
        $crit[] = "(m.member_id LIKE '%$w%' OR m.member_name LIKE '%$w%' OR m.inst_name LIKE '%$w%')";
    }
    $datagrid->setSQLCriteria(implode(' AND ', $crit));
}

$datagrid->table_attr = 'id="dataList" class="s-table table"';
$datagrid->table_header_attr = 'class="dataListHeader" style="font-weight: bold;"';
$datagrid->edit_property = false;
$datagrid->chbox_property = ['itemID', 'Tambah'];
$datagrid->chbox_action_button = 'Tambahkan Dalam Antrian';
$datagrid->chbox_confirm_msg = 'Tambahkan anggota terpilih ke antrian cetak?';
$datagrid->column_width = ['12%', '30%', '15%', '20%', '18%'];
$datagrid->chbox_form_URL = $php_self;

$datagrid_result = $datagrid->createDataGrid($dbs, $table_spec, 20, $can_read);
if (!empty($_GET['keywords'])) {
    echo '<div class="infoBox">Ditemukan ' . $datagrid->num_rows . ' data dengan kata kunci: "' . bp_e($_GET['keywords']) . '"</div>';
}
echo $datagrid_result;
