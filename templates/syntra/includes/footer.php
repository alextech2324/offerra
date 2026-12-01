<?php
/** @var string $lang */
/** @var array $langData */
$nav = $langData['nav'];
$footer = $langData['footer'];
$year = (string) date('Y');
$email = defined('SITE_EMAIL') && SITE_EMAIL !== '' ? (string) SITE_EMAIL : 'support@example.com';
$logoMark = public_url('assets/icons/mark.svg');
?>
</main>
<footer class="site-footer">
  <div class="wrap footer-grid">
    <div>
      <a class="logo" href="<?= e(lang_path($lang, 'home')) ?>" aria-label="<?= e($nav['home_aria']) ?>">
        <img class="logo-mark" src="<?= e($logoMark) ?>" width="36" height="36" alt="" aria-hidden="true">
        <span><?= e(SITE_NAME) ?></span>
      </a>
      <p class="footer-brand"><?= e($footer['blurb'] ?? '') ?></p>
      <a class="footer-mail" href="mailto:<?= e($email) ?>"><?= e($email) ?></a>
    </div>
    <div>
      <p class="footer-label"><?= e($nav['product']) ?></p>
      <ul>
        <li><a href="<?= e(lang_path($lang, 'product')) ?>"><?= e($nav['product']) ?></a></li>
        <li><a href="<?= e(lang_path($lang, 'offer')) ?>"><?= e($nav['offer']) ?></a></li>
        <li><a href="<?= e(lang_path($lang, 'about')) ?>"><?= e($nav['about']) ?></a></li>
        <li><a href="<?= e(lang_path($lang, 'faq')) ?>"><?= e($nav['faq']) ?></a></li>
      </ul>
    </div>
    <div>
      <p class="footer-label"><?= e($nav['signup']) ?></p>
      <ul>
        <li><a href="<?= e(lang_path($lang, 'sign-up')) ?>"><?= e($nav['signup']) ?></a></li>
        <li><a href="<?= e(lang_path($lang, 'contact')) ?>"><?= e($nav['contact']) ?></a></li>
      </ul>
    </div>
    <div>
      <p class="footer-label"><?= e($nav['privacy']) ?></p>
      <ul>
        <li><a href="<?= e(lang_path($lang, 'privacy')) ?>"><?= e($nav['privacy']) ?></a></li>
        <li><a href="<?= e(lang_path($lang, 'terms')) ?>"><?= e($nav['terms']) ?></a></li>
        <li><a href="<?= e(lang_path($lang, 'cookie-policy')) ?>"><?= e($nav['cookies']) ?></a></li>
        <li><a href="<?= e(lang_path($lang, 'abuse')) ?>"><?= e($nav['abuse']) ?></a></li>
      </ul>
    </div>
  </div>
  <p class="legal"><?= e($footer['risk']) ?></p>
  <p class="legal"><?= e(str_replace('{year}', $year, $footer['copy'])) ?></p>
</footer>
<script>
  window.APP_LANG = <?= json_encode([
      'valPhoneInvalid' => $langData['form']['val_phone_invalid'] ?? 'Enter a valid phone number',
      'valPhoneCountry' => $langData['form']['val_phone_country'] ?? 'Invalid country code',
      'valPhoneShort' => $langData['form']['val_phone_short'] ?? 'The phone number is too short',
      'valPhoneLong' => $langData['form']['val_phone_long'] ?? 'The phone number is too long',
      'valPhoneRequired' => $langData['form']['val_phone_required'] ?? 'Enter your phone number',
      'valSessionExpired' => $langData['form']['val_session'] ?? 'Session expired. Please reload the page and try again.',
      'valGenericError' => $langData['form']['val_generic'] ?? ($langData['hero']['form_err'] ?? 'Something went wrong. Please try again later.'),
      'valConnectionError' => $langData['form']['val_connection'] ?? 'Connection error. Check your internet connection and try again.',
  ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
</script>
<script src="https://cdn.jsdelivr.net/npm/intl-tel-input@18.5.3/build/js/intlTelInput.min.js"></script>
<script src="<?= e(public_url('assets/js/syntra.js')) ?>"></script>
<script src="<?= e(public_url('integration/validation.js')) ?>"></script>
</body>
</html>
