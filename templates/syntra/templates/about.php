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
  <div class="wrap notes">
    <?php foreach (array_slice($voices['items'], 0, 6) as $voice): ?>
    <article class="panel note">
      <h3><?= e($voice['place']) ?></h3>
      <p><?= e($voice['quote']) ?></p>
      <p class="note-meta"><?= e($voice['name']) ?></p>
    </article>
    <?php endforeach; ?>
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
