<?php
require __DIR__ . '/../includes/header.php';
$c = $langData['contact'];
$email = defined('SITE_EMAIL') && SITE_EMAIL !== '' ? (string) SITE_EMAIL : 'support@example.com';
?>
<section class="page-hero wrap">
  <p class="eyebrow"><?= e($c['eyebrow']) ?></p>
  <h1><?= e($c['title']) ?></h1>
  <p class="lede"><?= str_replace(e($email), '<a href="mailto:'.e($email).'">'.e($email).'</a>', e($c['lead'])) ?></p>
</section>
<section class="section">
  <div class="wrap grid-2">
    <ul class="notes contact-topics" style="grid-template-columns:1fr 1fr">
      <?php foreach ($c['topics'] as $topic): ?>
      <li class="panel note">
        <h3><?= e($topic['title']) ?></h3>
        <p><?= e($topic['text']) ?></p>
      </li>
      <?php endforeach; ?>
    </ul>
    <aside class="panel">
      <h2><?= e($c['include_title']) ?></h2>
      <ul>
        <?php foreach ($c['include'] as $line): ?>
        <li><?= e($line) ?></li>
        <?php endforeach; ?>
      </ul>
      <h2><?= e($c['omit_title']) ?></h2>
      <ul>
        <?php foreach ($c['omit'] as $line): ?>
        <li><?= e($line) ?></li>
        <?php endforeach; ?>
      </ul>
      <p><a class="btn btn-primary" href="<?= e(lang_path($lang, 'sign-up')) ?>"><?= e($c['cta']) ?></a></p>
    </aside>
  </div>
</section>
<?php require __DIR__ . '/../includes/footer.php'; ?>
