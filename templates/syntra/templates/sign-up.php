<?php
require __DIR__ . '/../includes/header.php';
$s = $langData['signup'];
?>
<section class="page-hero wrap">
  <p class="eyebrow"><?= e($s['eyebrow']) ?></p>
  <h1><?= e($s['title']) ?></h1>
  <p class="lede"><?= e($s['lead']) ?></p>
</section>
<section class="section flush">
  <div class="signup-page">
    <?php
      $formId = 'lead-form';
      $wrapId = 'lead-form-wrap';
      $formHeading = $s['form_title'] ?? '';
      require __DIR__ . '/../includes/lead-form.php';
    ?>
  </div>
</section>
<?php require __DIR__ . '/../includes/footer.php'; ?>
