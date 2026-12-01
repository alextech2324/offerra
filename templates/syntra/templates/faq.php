<?php
require __DIR__ . '/../includes/header.php';
$faq = $langData['faq'];
$groups = $faq['groups'] ?? [];
?>
<section class="page-hero wrap">
  <p class="eyebrow"><?= e($faq['eyebrow']) ?></p>
  <h1><?= e($faq['page_title']) ?></h1>
  <p class="lede"><?= e($faq['page_lead']) ?></p>
</section>
<section class="section flush">
  <div class="narrow">
    <?php if ($groups): ?>
      <?php foreach ($groups as $group): ?>
      <div class="section-head" id="<?= e($group['id'] ?? '') ?>">
        <h2><?= e($group['title']) ?></h2>
      </div>
      <?php foreach ($group['items'] as $item): ?>
      <details class="panel faq">
        <summary><?= e($item['q']) ?></summary>
        <p><?= e($item['a']) ?></p>
      </details>
      <?php endforeach; ?>
      <?php endforeach; ?>
    <?php else: ?>
      <?php foreach ($faq['items'] as $item): ?>
      <details class="panel faq">
        <summary><?= e($item['q']) ?></summary>
        <p><?= e($item['a']) ?></p>
      </details>
      <?php endforeach; ?>
    <?php endif; ?>
  </div>
</section>
<section class="section flush">
  <div class="wrap">
    <div class="panel cta">
      <p class="eyebrow"><?= e($langData['join']['eyebrow'] ?? '') ?></p>
      <h2><?= e($langData['join']['title'] ?? '') ?></h2>
      <p><?= e($langData['join']['lead'] ?? '') ?></p>
      <a class="btn btn-primary btn-lg" href="<?= e(lang_path($lang, 'sign-up')) ?>"><?= e($langData['nav']['cta']) ?></a>
    </div>
  </div>
</section>
<?php require __DIR__ . '/../includes/footer.php'; ?>
