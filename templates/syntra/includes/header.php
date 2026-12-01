<?php
/** @var string $lang */
/** @var array $langData */
/** @var string $page */
/** @var array $meta */
/** @var string $phoneCountry */
$nav = $langData['nav'];
$homeUrl = lang_path($lang, 'home');
$logoMark = public_url('assets/icons/mark.svg');
?>
<!DOCTYPE html>
<html lang="<?= e($lang) ?>">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
  <title><?= e($meta['title']) ?></title>
  <meta name="description" content="<?= e($meta['description']) ?>">
  <link rel="canonical" href="<?= e(abs_lang_url($lang, $page)) ?>">
  <?php foreach (SUPPORTED_LANGS as $hl): ?>
  <link rel="alternate" hreflang="<?= e($hl) ?>" href="<?= e(abs_lang_url($hl, $page)) ?>">
  <?php endforeach; ?>
  <link rel="alternate" hreflang="x-default" href="<?= e(abs_lang_url(DEFAULT_LANG, $page)) ?>">
  <link rel="icon" href="<?= e($logoMark) ?>" type="image/svg+xml">
  <meta name="theme-color" content="#07071a">
  <meta property="og:site_name" content="<?= e(SITE_NAME) ?>">
  <meta property="og:title" content="<?= e($meta['title']) ?>">
  <meta property="og:description" content="<?= e($meta['description']) ?>">
  <meta property="og:image" content="<?= e(rtrim(base_url(), '/').$logoMark) ?>">
  <meta name="twitter:card" content="summary">
  <link rel="stylesheet" href="<?= e(public_url('assets/css/syntra.css')) ?>">
  <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/intl-tel-input@18.5.3/build/css/intlTelInput.css">
</head>
<body data-phone-country="<?= e($phoneCountry ?? 'us') ?>" data-lang="<?= e($lang) ?>" data-preview-base="<?= e(offer_preview_base() ?? '') ?>">
<a class="skip" href="#main"><?= e($nav['skip'] ?? 'Skip to content') ?></a>
<header class="site-header">
  <div class="nav-wrap">
    <a class="logo" href="<?= e($homeUrl) ?>" aria-label="<?= e($nav['home_aria']) ?>">
      <img class="logo-mark" src="<?= e($logoMark) ?>" width="36" height="36" alt="" aria-hidden="true">
      <span><?= e(SITE_NAME) ?></span>
    </a>
    <button class="nav-toggle" type="button" aria-expanded="false" aria-controls="site-nav">
      <span class="sr-only"><?= e($nav['menu'] ?? 'Menu') ?></span>
      <svg class="icon-menu" viewBox="0 0 24 24" aria-hidden="true"><path d="M4 7h16M4 12h16M4 17h16" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round"/></svg>
      <svg class="icon-close" viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round"/></svg>
    </button>
    <div class="cluster" id="site-nav">
      <nav class="nav" aria-label="<?= e($nav['home_aria']) ?>">
        <a href="<?= e(lang_path($lang, 'offer')) ?>"<?= $page === 'offer' ? ' aria-current="page"' : '' ?>><?= e($nav['offer']) ?></a>
        <a href="<?= e(lang_path($lang, 'product')) ?>"<?= $page === 'product' ? ' aria-current="page"' : '' ?>><?= e($nav['product']) ?></a>
        <a href="<?= e(lang_path($lang, 'about')) ?>"<?= $page === 'about' ? ' aria-current="page"' : '' ?>><?= e($nav['about']) ?></a>
        <a href="<?= e(lang_path($lang, 'faq')) ?>"<?= $page === 'faq' ? ' aria-current="page"' : '' ?>><?= e($nav['faq']) ?></a>
      </nav>
      <div class="nav-auth">
        <label class="sr-only" for="lang-switch"><?= e($nav['language']) ?></label>
        <select id="lang-switch" class="lang-switch" data-page="<?= e($page) ?>" aria-label="<?= e($nav['language']) ?>">
          <?php foreach (SUPPORTED_LANGS as $code): ?>
          <option value="<?= e($code) ?>" <?= $code === $lang ? 'selected' : '' ?>><?= e(strtoupper($code)) ?></option>
          <?php endforeach; ?>
        </select>
        <a class="btn btn-primary" href="<?= e(lang_path($lang, 'sign-up')) ?>"><?= e($nav['cta']) ?></a>
      </div>
    </div>
  </div>
</header>
<main id="main">
