<?php
// Sidebar bersama untuk seluruh halaman aplikasi.
$currentPage = basename($_SERVER['PHP_SELF'] ?? 'dashboard.php');
$sidebarShortcuts = [];
try { $sidebarShortcuts = $pdo->query('SELECT * FROM shortcuts ORDER BY sort_order,id')->fetchAll(); } catch (Throwable $e) { $sidebarShortcuts = []; }
$brandRows = [];
try { $brandRows = $pdo->query("SELECT setting_key,setting_value FROM app_settings WHERE setting_key IN ('app_name','app_logo')")->fetchAll(PDO::FETCH_KEY_PAIR); } catch (Throwable $e) {}
$brandName = $brandRows['app_name'] ?? 'MikroTik NOC';
$brandLogo = $brandRows['app_logo'] ?? '';
$navActive = static function(string $file) use ($currentPage): string { return $currentPage === $file ? ' active' : ''; };
$shortcutIconClass = static function(?string $icon): string {
  $icon = strtolower(trim((string)$icon));
  if (preg_match('/^bi\s+bi-[a-z0-9-]+$/', $icon)) return $icon;
  if (preg_match('/^bi-[a-z0-9-]+$/', $icon)) return 'bi '.$icon;
  $icon = preg_replace('/^bi-/', '', $icon);
  if ($icon === '' || $icon === 'link') $icon = 'link-45deg';
  if (!preg_match('/^[a-z0-9-]+$/', $icon)) $icon = 'link-45deg';
  return 'bi bi-'.$icon;
};
?>
<aside class="sidebar" id="sidebar">
  <div class="brand"><?php if($brandLogo): ?><img src="<?=e($brandLogo)?>" alt="Logo" style="width:42px;height:42px;object-fit:contain;border-radius:10px"><?php else: ?><span class="brand-mark small">N</span><?php endif ?><span><b><?=e($brandName)?></b><small>Network monitoring</small></span></div>
  <div class="nav-caption">MONITORING</div>
  <a class="nav-link<?=$navActive('dashboard.php')?>" href="dashboard.php"><i class="bi bi-grid-1x2"></i> Dashboard</a>
  <a class="nav-link<?=$navActive('traffic.php')?>" href="traffic.php"><i class="bi bi-activity"></i> Traffic Monitor</a>
  <a class="nav-link<?=$navActive('hotspot.php')?>" href="hotspot.php"><i class="bi bi-wifi"></i> Hotspot Aktif</a>
  <a class="nav-link<?=$navActive('pppoe-online.php')?>" href="pppoe-online.php"><i class="bi bi-person-check"></i> PPPoE Online</a>
  <a class="nav-link<?=$navActive('pppoe-offline.php')?>" href="pppoe-offline.php"><i class="bi bi-person-x"></i> PPPoE Offline</a>
  <div class="nav-caption mt-4">SHORTCUT</div>
  <a class="nav-link<?=$navActive('shortcuts.php')?>" href="shortcuts.php"><i class="bi bi-plus-circle"></i> Kelola Shortcut</a>
  <?php foreach($sidebarShortcuts as $s): ?>
    <a class="nav-link" href="<?=e($s['target_url'])?>" target="_blank" rel="noopener" title="<?=e($s['label'])?>">
      <?php if(!empty($s['logo_path'])): ?>
        <img class="shortcut-logo-nav" src="<?=e($s['logo_path'])?>" alt="">
      <?php else: ?>
        <i class="<?=e($shortcutIconClass($s['icon']??'link'))?>"></i>
      <?php endif ?>
      <?=e($s['label'])?>
    </a>
  <?php endforeach ?>
  <div class="nav-caption mt-4">OPERASIONAL</div>
  <a class="nav-link<?=$navActive('technicians.php')?>" href="technicians.php"><i class="bi bi-people"></i> Teknisi</a>
  <a class="nav-link<?=$navActive('tickets.php')?>" href="tickets.php"><i class="bi bi-ticket-detailed"></i> Tiket Gangguan</a>
  <div class="nav-caption mt-4">PESAN &amp; NOTIFIKASI</div>
  <a class="nav-link<?=$navActive('whatsapp-templates.php')?>" href="whatsapp-templates.php"><i class="bi bi-chat-square-text"></i> Template Pesan WhatsApp</a>
  <div class="nav-caption mt-4">PENGATURAN</div>
  <a class="nav-link<?=$navActive('branding.php')?>" href="branding.php"><i class="bi bi-palette"></i> Identitas Aplikasi</a>
  <a class="nav-link<?=$navActive('routers.php')?>" href="routers.php"><i class="bi bi-router"></i> Router</a>
  <a class="nav-link<?=$navActive('acs.php')?>" href="acs.php"><i class="bi bi-hdd-network"></i> Server GenieACS</a>
  <?php if(($_SESSION['role'] ?? '') === 'superadmin'): ?>
    <a class="nav-link<?=$navActive('administrators.php')?>" href="administrators.php"><i class="bi bi-shield-lock"></i> Administrator</a>
  <?php endif ?>
  <a class="nav-link<?=$navActive('settings.php')?>" href="settings.php"><i class="bi bi-sliders"></i> Integrasi &amp; Pengaturan</a>
</aside>
