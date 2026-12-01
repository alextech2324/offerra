<?php
require __DIR__ . '/../includes/header.php';
$o = $langData['offer'];
$rows = $langData['book'] ?? [];
?>
<section class="page-hero wrap">
  <p class="eyebrow"><?= e($o['eyebrow']) ?></p>
  <h1><?= e($o['title']) ?></h1>
  <p class="lede"><?= e($o['lead']) ?></p>
</section>
<section class="section">
  <div class="wrap">
    <div class="section-head">
      <p class="eyebrow"><?= e($o['access']) ?></p>
      <h2><?= e($o['form_heading']) ?></h2>
      <p><?= e($o['unlock']) ?></p>
    </div>
    <div class="panel table-wrap">
      <table class="sheet">
        <thead>
          <tr>
            <th><?= e($o['col_asset']) ?></th>
            <th><?= e($o['col_size']) ?></th>
            <th><?= e($o['col_value']) ?></th>
            <th><?= e($o['col_move']) ?></th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($rows as $row): ?>
          <tr>
            <td><span class="asset"><i><?= e($row['code']) ?></i> <?= e($row['name']) ?></span></td>
            <td><?= e($row['size']) ?></td>
            <td><?= e($row['value']) ?></td>
            <td class="<?= e(($row['dir'] ?? 'up') === 'down' ? 'down' : 'up') ?>"><?= e($row['move']) ?></td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <p class="book-note"><?= e($o['min_label']) ?>: <?= e($o['min_value']) ?></p>
    <div class="panel cta">
      <p class="eyebrow"><?= e($langData['join']['eyebrow'] ?? '') ?></p>
      <h2><?= e($langData['join']['title'] ?? '') ?></h2>
      <p><?= e($langData['join']['lead'] ?? '') ?></p>
      <?php
        $formId = 'lead-form';
        $wrapId = 'lead-form-wrap';
        $formHeading = '';
        require __DIR__ . '/../includes/lead-form.php';
      ?>
    </div>
  </div>
</section>
<?php require __DIR__ . '/../includes/footer.php'; ?>
