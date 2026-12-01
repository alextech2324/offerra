<?php
require __DIR__ . '/../includes/header.php';
$p = $langData['product'];
$person = '<svg viewBox="0 0 32 32" fill="none" stroke="currentColor" stroke-width="1.6"><circle cx="16" cy="11" r="4.5"/><path d="M7.5 26c1.4-4.6 4.4-6.8 8.5-6.8s7.1 2.2 8.5 6.8" stroke-linecap="round"/></svg>';
?>
<section class="page-hero wrap">
  <p class="eyebrow"><?= e($p['eyebrow']) ?></p>
  <h1><?= e($p['title']) ?></h1>
  <p class="lede"><?= e($p['lead']) ?></p>
</section>
<section class="section">
  <div class="wrap">
    <article class="panel block grid-2">
      <div>
        <h2><?= e($p['parts_title']) ?></h2>
        <ul class="part-list">
          <?php foreach ($p['parts'] as $part): ?>
          <li>
            <strong><?= e($part['title']) ?></strong>
            <p><?= e($part['text']) ?></p>
          </li>
          <?php endforeach; ?>
        </ul>
        <p>
          <a class="btn btn-primary" href="<?= e(lang_path($lang, 'sign-up')) ?>"><?= e($p['cta']) ?></a>
          <a class="btn btn-ghost" href="<?= e(lang_path($lang, 'offer')) ?>"><?= e($langData['nav']['offer']) ?></a>
        </p>
      </div>
      <div class="synergy" aria-hidden="true">
        <div class="synergy-people">
          <span class="avatar"><?= $person ?></span>
          <span class="avatar"><?= $person ?></span>
          <span class="avatar"><?= $person ?></span>
        </div>
        <svg class="synergy-lines" viewBox="0 0 260 64" fill="none">
          <path d="M21 2 C21 28 130 28 130 62" stroke="#8d7bff" stroke-opacity="0.75"/>
          <path d="M130 2 V62" stroke="#8d7bff" stroke-opacity="0.75"/>
          <path d="M239 2 C239 28 130 28 130 62" stroke="#8d7bff" stroke-opacity="0.75"/>
        </svg>
        <div class="trader">
          <span class="avatar avatar-lg"><?= $person ?></span>
          <span class="trader-label"><?= e($p['chart_cap']) ?></span>
        </div>
      </div>
    </article>
  </div>
</section>
<?php require __DIR__ . '/../includes/footer.php'; ?>
