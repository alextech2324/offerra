<?php
require __DIR__ . '/../includes/header.php';
$err = $langData['404'];
?>
<section class="page-hero wrap">
  <h1><?= e($err['title']) ?></h1>
  <p class="lede"><?= e($err['text']) ?></p>
  <p><a class="btn btn-primary" href="<?= e(lang_path($lang, 'home')) ?>"><?= e($err['cta']) ?></a></p>
</section>
<?php require __DIR__ . '/../includes/footer.php'; ?>
