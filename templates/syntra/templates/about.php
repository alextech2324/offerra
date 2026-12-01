<?php
require __DIR__ . '/../includes/header.php';
$a = $langData['about'];
$voices = $langData['voices'];
?>
<section class="page-hero wrap">
  <p class="eyebrow"><?= e($a['eyebrow']) ?></p>
  <h1><?= e($a['title']) ?></h1>
  <p class="lede"><?= e($a['lead']) ?></p>
</section>
<section class="section">
  <div class="wrap">
    <div class="section-head">
      <p class="eyebrow"><?= e($a['eyebrow']) ?></p>
      <h2><?= e($a['facts_title']) ?></h2>
    </div>
    <div class="facts">
      <?php foreach ($a['facts'] as $i => $fact): ?>
      <article class="panel fact">
        <span><?= e(str_pad((string) ($i + 1), 2, '0', STR_PAD_LEFT)) ?></span>
        <h3><?= e($fact['title']) ?></h3>
        <p><?= e($fact['text']) ?></p>
      </article>
      <?php endforeach; ?>
    </div>
    <div class="notes">
      <?php foreach (array_slice($voices['items'], 0, 6) as $voice): ?>
      <article class="panel note">
        <h3><?= e($voice['place']) ?></h3>
        <p><?= e($voice['quote']) ?></p>
        <p class="note-meta"><?= e($voice['name']) ?></p>
      </article>
      <?php endforeach; ?>
    </div>
  </div>
</section>
<section class="section flush">
  <div class="wrap">
    <div class="panel cta">
      <h2><?= e($a['cta']) ?></h2>
      <p><?= e($a['caption']) ?></p>
      <a class="btn btn-primary btn-lg" href="<?= e(lang_path($lang, 'sign-up')) ?>"><?= e($langData['nav']['cta']) ?></a>
    </div>
  </div>
</section>
<?php require __DIR__ . '/../includes/footer.php'; ?>
