<?php require_once __DIR__ . '/config.php'; ?>
<header class="site-header" data-header>
  <div class="container header-inner">
    <a href="<?= page_url() ?>" class="logo" aria-label="<?= e(SITE_NAME) ?> - αρχική σελίδα">
      <svg class="logo-mark" width="28" height="28" viewBox="0 0 28 28" fill="none" aria-hidden="true">
        <rect width="28" height="28" rx="8" fill="currentColor"/>
        <circle cx="14" cy="14" r="4.2" fill="#1a1408"/>
        <g stroke="#1a1408" stroke-width="1.7" stroke-linecap="round">
          <path d="M14 5.5v2.2M14 20.3v2.2M5.5 14h2.2M20.3 14h2.2"/>
          <path d="M8.05 8.05l1.55 1.55M18.4 18.4l1.55 1.55M8.05 19.95l1.55-1.55M18.4 9.6l1.55-1.55"/>
        </g>
      </svg>
      <span class="logo-text"><?= e(SITE_NAME) ?></span>
    </a>

    <nav class="nav-desktop" aria-label="Κύρια πλοήγηση">
      <a href="<?= page_url() ?>" class="<?= $active_page === 'home' ? 'is-active' : '' ?>">Αρχική</a>
      <a href="product.php" class="<?= $active_page === 'product' ? 'is-active' : '' ?>">Προϊόν</a>
      <a href="offer.php" class="<?= $active_page === 'offer' ? 'is-active' : '' ?>">Προσφορά</a>
      <a href="contacts.php" class="<?= $active_page === 'contacts' ? 'is-active' : '' ?>">Επικοινωνία</a>
      <a href="faq.php" class="<?= $active_page === 'faq' ? 'is-active' : '' ?>">FAQ</a>
    </nav>

    <div class="header-actions">
      <a href="sign.php" class="btn btn-primary btn-sm">Ξεκινήστε</a>
      <button class="menu-toggle" type="button" data-menu-toggle aria-label="Άνοιγμα μενού" aria-expanded="false">
        <span></span><span></span>
      </button>
    </div>
  </div>

  <nav class="nav-mobile" data-mobile-nav aria-label="Πλοήγηση για κινητά" hidden>
    <a href="<?= page_url() ?>">Αρχική</a>
    <a href="product.php">Προϊόν</a>
    <a href="offer.php">Προσφορά</a>
    <a href="contacts.php">Επικοινωνία</a>
    <a href="faq.php">FAQ</a>
    <a href="sign.php" class="btn btn-primary">Ξεκινήστε</a>
  </nav>
</header>
