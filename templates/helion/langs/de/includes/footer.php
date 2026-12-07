<?php require_once __DIR__ . '/config.php'; ?>
<footer class="site-footer">
  <div class="container">
    <div class="footer-top">
      <a href="<?= page_url() ?>" class="logo logo-footer">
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

      <nav class="footer-nav" aria-label="Footer-Navigation">
        <a href="<?= page_url() ?>">Startseite</a>
        <a href="product.php">Produkt</a>
        <a href="offer.php">Angebot</a>
        <a href="contacts.php">Kontakt</a>
        <a href="faq.php">FAQ</a>
        <a href="privacy.php">Datenschutz</a>
        <a href="conditions.php">Bedingungen</a>
      </nav>
    </div>

    <div class="footer-risk">
      <p>
        <?= e(SITE_NAME) ?> übernimmt keine Haftung für Verluste oder Schäden, die aus der Nutzung der Informationen auf dieser Website entstehen.
        Der Handel an den Finanzmärkten ist mit Risiken verbunden. Investieren Sie nur Kapital, dessen Verlust Sie sich leisten können. Forex, CFDs und Kryptowährungen
        sind möglicherweise nicht für alle Anleger geeignet. Ziehen Sie vor dem Handel bei Bedarf einen qualifizierten Fachberater hinzu.
      </p>
    </div>

    <div class="footer-bottom">
      <p>&copy; <?= date('Y') ?> <?= e(SITE_NAME) ?>. Alle Rechte vorbehalten.</p>
      <a href="mailto:<?= e(SUPPORT_EMAIL) ?>"><?= e(SUPPORT_EMAIL) ?></a>
    </div>
  </div>
</footer>
<?php if (function_exists('offer_vitals_pixel')) { offer_vitals_pixel(); } ?>


<script src="https://cdn.jsdelivr.net/npm/intl-tel-input@23.0.12/build/js/intlTelInput.min.js"></script>
<script src="<?= asset_version('integration/validation.js') ?>"></script>
<script src="<?= asset('static/js/main.js') ?>"></script>
<?php if (function_exists('offer_vitals_script')) { offer_vitals_script(); } ?>
</body>
</html>
