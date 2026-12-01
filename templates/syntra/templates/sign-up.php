<?php
require __DIR__ . '/../includes/header.php';
$s = $langData['signup'];
?>
<section class="panel auth-card">
  <p class="eyebrow"><?= e($s['eyebrow']) ?></p>
  <h1><?= e($s['title']) ?></h1>
  <p><?= e($s['lead']) ?></p>
  <?php
    $formId = 'lead-form';
    $wrapId = 'lead-form-wrap';
    $formHeading = '';
    require __DIR__ . '/../includes/lead-form.php';
  ?>
</section>
<?php require __DIR__ . '/../includes/footer.php'; ?>
