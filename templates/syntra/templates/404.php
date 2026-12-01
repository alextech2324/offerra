<?php
require __DIR__ . '/../includes/header.php';
$err = $langData['404'];
?>
<section class="page-hero wrap">
  <div class="panel thank-card">
    <p class="eyebrow">404</p>
    <h1><?= e($err['title']) ?></h1>
    <p class="lede"><?= e($err['text']) ?></p>
    <p><a class="btn btn-primary btn-lg" href="<?= e(lang_path($lang, 'home')) ?>"><?= e($err['cta']) ?></a></p>
  </div>
</section>
<?php require __DIR__ . '/../includes/footer.php'; ?>
