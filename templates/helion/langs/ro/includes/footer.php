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

      <nav class="footer-nav" aria-label="Navigazione footer">
        <a href="<?= page_url() ?>">Acasă</a>
        <a href="product.php">Produs</a>
        <a href="offer.php">Ofertă</a>
        <a href="contacts.php">Contact</a>
        <a href="faq.php">Întrebări frecvente</a>
        <a href="privacy.php">Confidențialitate</a>
        <a href="conditions.php">Termini</a>
      </nav>
    </div>

    <div class="footer-risk">
      <p>
        <?= e(SITE_NAME) ?> nu este responsabil pentru pierderi sau daune rezultate din utilizarea informațiilor de pe acest site.
        Tranzacționarea pe piețele financiare implică riscuri. Investește doar fonduri pe care ți le permiți să le pierzi. Forex, CFD și criptomonede
        s-ar putea să nu fie potrivite pentru toți investitorii. Înainte de a opera, ia în considerare consultarea unui profesionist calificat.
      </p>
    </div>

    <div class="footer-bottom">
      <p>&copy; <?= date('Y') ?> <?= e(SITE_NAME) ?>. Tutti i diritti riservati.</p>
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
